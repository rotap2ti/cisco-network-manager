/**
 * Cisco Network Manager — terminal web (xterm.js apenas para exibir).
 *
 * Como funciona:
 *  - A sessão SSH vive num processo PHP no servidor; aqui só há um token de sessão e requisições HTTP.
 *  - A saída chega por long-poll (GET .../output?from=N) e é escrita no xterm byte a byte, como veio.
 *  - A linha é editada localmente (LineEditor) e enviada no Enter; o servidor valida a linha no momento
 *    do envio. "?" e Tab são perguntas reais ao equipamento (nada é simulado).
 *  - O estado do equipamento (prompt | busy | more | dialog | secret) vem do servidor; a edição só
 *    começa quando a tela já recebeu toda a saída anterior (invariante "tela alcançou o servidor").
 *
 * Nenhuma credencial passa por aqui. Dados do servidor entram no DOM só como texto.
 */
(function () {
    'use strict';

    var CNM = window.CNM;
    if (!CNM || !window.Terminal || !CNM.LineEditor) { return; }

    var el = CNM.el, T = CNM.i18n, cfg = CNM.cfg, LineEditor = CNM.LineEditor;
    var STORAGE_KEY = 'cnm_terminal_session';

    var THEME = {
        background: '#000000', foreground: '#d8ffd8', cursor: '#39ff7a', cursorAccent: '#000000',
        selectionBackground: 'rgba(57,255,122,0.28)',
        black: '#000000', red: '#ff5f5f', green: '#39ff7a', yellow: '#ffd75f', blue: '#6aa9ff',
        magenta: '#d68cff', cyan: '#5fe1e1', white: '#e6e6e6',
        brightBlack: '#6b6b6b', brightRed: '#ff8080', brightGreen: '#7dffa8', brightYellow: '#ffe58a',
        brightBlue: '#8fc0ff', brightMagenta: '#e3aaff', brightCyan: '#8cf0f0', brightWhite: '#ffffff'
    };

    // ------------------------------------------------------------------ utilidades

    function b64ToBytes(b64) {
        var bin = atob(b64), n = bin.length, out = new Uint8Array(n);
        for (var i = 0; i < n; i++) { out[i] = bin.charCodeAt(i); }
        return out;
    }

    /** Texto nosso (mensagens) -> sem caracteres de controle que alterariam o terminal. */
    function clean(text) {
        return String(text === undefined || text === null ? '' : text).replace(/[\x00-\x1f\x7f]/g, ' ');
    }

    function storeGet() {
        try {
            var raw = window.sessionStorage.getItem(STORAGE_KEY);
            var data = raw ? JSON.parse(raw) : null;
            return data && /^[a-f0-9]{64}$/.test(data.token || '') ? data : null;
        } catch (e) { return null; }
    }

    function storeSet(data) {
        try {
            if (data) { window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(data)); }
            else { window.sessionStorage.removeItem(STORAGE_KEY); }
        } catch (e) { /* armazenamento indisponível: a retomada é só uma conveniência */ }
    }

    // ------------------------------------------------------------------ aplicação

    function App() {
        var self = this;
        var $ = function (id) { return document.getElementById(id); };
        this.ui = {
            select: $('cnm-device'), connect: $('cnm-connect'), reconnect: $('cnm-reconnect'), disconnect: $('cnm-disconnect'),
            clear: $('cnm-clear'), ctrlc: $('cnm-ctrlc'), status: $('cnm-status'), deviceId: $('cnm-device-id'),
            host: $('cnm-term'), favorites: $('cnm-favorites')
        };

        this.term = new window.Terminal({
            cursorBlink: true, cursorStyle: 'block', scrollback: 5000, convertEol: false,
            fontFamily: '"Cascadia Mono", Consolas, "DejaVu Sans Mono", Menlo, "Liberation Mono", monospace',
            fontSize: 14, lineHeight: 1.15, theme: THEME, allowProposedApi: false
        });
        this.fit = null;
        if (window.FitAddon && window.FitAddon.FitAddon) {
            this.fit = new window.FitAddon.FitAddon();
            this.term.loadAddon(this.fit);
        }
        this.term.open(this.ui.host);

        this.editor = new LineEditor({ cols: this.term.cols });
        this.session = null;
        this.gen = 0;
        this.connecting = false;
        this.lastDevice = 0;
        this.resetSession();
        this.bind();
        if (this.ui.select) { this.ui.select.addEventListener('change', function () { self.loadFavorites(); }); }
        this.setStatus('off', T.disconnected);
        this.updateUi();
        this.loadFavorites();
        this.banner();
        this.tryResume();
    }

    App.prototype.banner = function () {
        this.term.writeln('\x1b[2m' + clean(T.helpHint) + '\x1b[0m');
    };

    /** Zera o estado de uma sessão (e cancela o laço de long-poll anterior). */
    App.prototype.resetSession = function () {
        this.gen++;
        this.next = 0;
        this.stv = 0;
        this.mode = 'none';       // none | busy | prompt | more | dialog | secret | closed
        this.editing = false;     // true: o editor está ligado à tela
        this.pendingState = null;
        this.inflight = 0;
        this.queue = [];
        this.pending = '';
        this.reentry = null;      // null | 'keep' (Tab) | 'help' (?)
        this.prompt = '';
        this.failures = 0;
        this.degraded = false;
        this.editor.reset();
    };

    App.prototype.w = function (data) {
        var term = this.term;
        return new Promise(function (resolve) { term.write(data, resolve); });
    };

    App.prototype.say = function (text, kind) {
        var color = kind === 'error' ? '31' : (kind === 'warn' ? '33' : '2');
        return this.w('\r\n\x1b[' + color + 'm[CNM] ' + clean(text) + '\x1b[0m\r\n');
    };

    // ------------------------------------------------------------------ eventos da página

    App.prototype.bind = function () {
        var self = this, ui = this.ui;

        ui.connect.addEventListener('click', function () { self.connect(); });
        ui.reconnect.addEventListener('click', function () { self.connect(); });
        ui.disconnect.addEventListener('click', function () { self.disconnect(); });
        ui.clear.addEventListener('click', function () { self.clearScreen(); self.term.focus(); });
        ui.ctrlc.addEventListener('click', function () { self.ctrlC(); self.term.focus(); });
        ui.select.addEventListener('change', function () { self.updateUi(); });

        this.term.onData(function (data) { self.onData(data); });

        // Ctrl+C com texto selecionado copia (não interrompe); sem seleção, é o Ctrl+C do terminal.
        this.term.attachCustomKeyEventHandler(function (e) {
            if (e.type === 'keydown' && (e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'c' || e.key === 'C') && self.term.hasSelection()) {
                try { navigator.clipboard.writeText(self.term.getSelection()); } catch (err) { /* contexto não seguro */ }
                return false;
            }
            return true;
        });
    };

    // ------------------------------------------------------------------ abrir / fechar

    App.prototype.dimensions = function () {
        var cols = 120, rows = 40;
        try {
            if (this.fit) { this.fit.fit(); }
            cols = this.term.cols || cols;
            rows = this.term.rows || rows;
        } catch (e) { /* contêiner oculto */ }
        cols = Math.max(80, Math.min(250, cols));
        rows = Math.max(24, Math.min(80, rows));
        if (cols !== this.term.cols || rows !== this.term.rows) { this.term.resize(cols, rows); }
        this.editor.cols = cols;
        return { cols: cols, rows: rows };
    };

    App.prototype.connect = function () {
        var self = this;
        var id = parseInt(this.ui.select.value, 10);
        if (!id) {
            this.setStatus('error', T.selectDevice);
            return;
        }
        var opt = this.ui.select.options[this.ui.select.selectedIndex];
        var label = opt ? opt.textContent.replace(/\s+/g, ' ').trim() : '';
        var go = function () { self.open(id, label); };
        if (this.session) { this.dropRemote().then(go); } else { go(); }
    };

    App.prototype.open = function (id, label) {
        var self = this;
        this.resetSession();
        this.term.reset();
        this.connecting = true;
        this.lastDevice = id;
        this.ui.deviceId.textContent = label;
        this.setStatus('connecting', T.connecting);
        this.updateUi();
        var dim = this.dimensions();

        CNM.post('sessions', { router_id: id, cols: dim.cols, rows: dim.rows }).then(function (r) {
            self.connecting = false;
            self.session = { token: r.token, routerId: id, label: label };
            storeSet({ token: r.token, routerId: id, label: label });
            self.updateUi();
            self.term.focus();
            self.startPolling();
        }).catch(function (err) {
            self.connecting = false;
            self.setStatus('error', err.message);
            self.say(err.message, 'error');
            self.updateUi();
        });
    };

    /** Encerra a sessão no servidor (best effort) e solta o estado local. */
    App.prototype.dropRemote = function () {
        var token = this.session ? this.session.token : null;
        this.gen++;
        this.session = null;
        this.mode = 'closed';
        this.editing = false;
        storeSet(null);
        this.updateUi();
        if (!token) { return Promise.resolve(); }
        return CNM.del('sessions/' + token).then(function () {}, function () {});
    };

    App.prototype.disconnect = function () {
        var self = this;
        if (!this.session) { return; }
        this.dropRemote().then(function () {
            self.setStatus('off', T.disconnected);
            self.say(T.sessionClosed, 'warn');
            self.updateUi();
        });
    };

    /** O servidor encerrou (ou perdemos) a sessão. */
    App.prototype.reasonText = function (reason) {
        var map = T.reasons || {};
        var label = map[reason] || reason || '';
        return T.sessionClosed + (label ? ' (' + label + ')' : '');
    };

    App.prototype.onClosed = function (reason, message, kind) {
        if (this.mode === 'closed' && !this.session) { return; }
        this.gen++;
        this.mode = 'closed';
        this.editing = false;
        this.queue = [];
        this.pending = '';
        this.session = null;
        storeSet(null);
        if (message) { this.say(message, kind || 'error'); }
        this.setStatus('off', T.sessionClosed);
        this.updateUi();
    };

    /** Ao recarregar a página, volta a se ligar à sessão desta aba (o token fica só no sessionStorage). */
    App.prototype.tryResume = function () {
        var self = this, saved = storeGet();
        if (!saved) { return; }
        this.setStatus('connecting', T.reconnecting);
        CNM.get('sessions/' + saved.token + '/output', { from: 0, wait: 0 }).then(function (r) {
            if (!r || !r.st || r.st.state === 'closed') { throw new Error('closed'); }
            self.resetSession();
            self.term.reset();
            self.session = { token: saved.token, routerId: saved.routerId, label: saved.label };
            self.lastDevice = saved.routerId;
            if (saved.routerId && self.ui.select.querySelector('option[value="' + parseInt(saved.routerId, 10) + '"]')) {
                self.ui.select.value = String(parseInt(saved.routerId, 10));
            }
            self.ui.deviceId.textContent = saved.label || '';
            self.updateUi();
            self.startPolling();
        }).catch(function () {
            storeSet(null);
            self.setStatus('off', T.disconnected);
        });
    };

    // ------------------------------------------------------------------ long-poll

    App.prototype.startPolling = function () {
        this.gen++;
        this.poll(this.gen);
    };

    App.prototype.poll = function (gen) {
        var self = this;
        if (gen !== this.gen || !this.session) { return; }
        CNM.get('sessions/' + this.session.token + '/output', { from: this.next, wait: cfg.pollWait, stv: this.stv })
            .then(function (r) {
                if (gen !== self.gen) { return; }
                self.failures = 0;
                if (self.degraded) { self.degraded = false; if (self.mode !== 'none') { self.setStatus('on', T.connected); } }
                return self.consume(r).then(function () {
                    if (gen === self.gen && self.session && self.mode !== 'closed') { self.poll(gen); }
                });
            })
            .catch(function (err) {
                if (gen !== self.gen) { return; }
                self.pollFailed(gen, err);
            });
    };

    App.prototype.pollFailed = function (gen, err) {
        var self = this;
        if (err.status === 404 || err.status === 410 || err.status === 403 || err.status === 401) {
            this.onClosed('lost', err.message);
            return;
        }
        this.failures++;
        if (this.failures > 40) {
            this.onClosed('network', T.networkError);
            return;
        }
        this.degraded = true;
        this.setStatus('connecting', T.reconnecting);
        setTimeout(function () { self.poll(gen); }, Math.min(10000, Math.round(500 * Math.pow(1.6, this.failures))));
    };

    App.prototype.consume = function (r) {
        var self = this, chunks = [];
        if (r.dropped) { chunks.push(new TextEncoder().encode('\r\n\x1b[2m[CNM] …\x1b[0m\r\n')); }
        if (r.data) { chunks.push(b64ToBytes(r.data)); }
        if (typeof r.next === 'number') { this.next = r.next; }
        var done = chunks.length ? this.writeIncoming(chunks) : Promise.resolve();
        return done.then(function () { self.offerState(r.st, false); });
    };

    /** Escreve saída do equipamento. Saída assíncrona (syslog) durante a digitação preserva a linha do usuário. */
    App.prototype.writeIncoming = function (chunks) {
        var self = this, ed = this.editor;
        var inEdit = this.editing && this.mode === 'prompt' && this.inflight === 0;
        var seq = Promise.resolve();
        if (inEdit) {
            var prev = ed.screen();
            seq = this.w(ed.erase(prev.cur));
        }
        chunks.forEach(function (c) { seq = seq.then(function () { return self.w(c); }); });
        if (inEdit) { seq = seq.then(function () { return self.restoreLine(); }); }
        return seq;
    };

    App.prototype.restoreLine = function () {
        var self = this, ed = this.editor;
        var b = this.term.buffer.active;
        var row = b.getLine(b.baseY + b.cursorY);
        var text = row ? row.translateToString(true).replace(/\s+$/, '') : '';
        var atPrompt = this.prompt !== '' && b.cursorX === this.prompt.length && text === this.prompt;
        var seq = Promise.resolve();
        if (!atPrompt) {
            if (b.cursorX !== 0) { seq = this.w('\r\n'); }
            seq = seq.then(function () { return self.w(self.prompt); });
        }
        return seq.then(function () {
            ed.captureStart(self.term.buffer.active.cursorX, 0);
            return self.w(ed.render({ len: 0, cur: 0 }));
        });
    };

    // ------------------------------------------------------------------ estado do equipamento

    App.prototype.offerState = function (st, fromInput) {
        if (!st || typeof st.stv !== 'number') { return; }
        if (st.stv < this.stv) { return; }                                  // resposta velha
        if (!fromInput && this.inflight > 0 && st.stv === this.stv) { return; } // há comando em voo: ele manda no estado
        this.pendingState = st;
        this.tryApplyState();
    };

    /** O estado só vale quando a tela já recebeu toda a saída que o servidor tinha (st.seq). */
    App.prototype.tryApplyState = function () {
        var st = this.pendingState;
        if (!st) { return; }
        if (st.state !== 'closed' && this.next < st.seq) { return; }
        this.pendingState = null;
        this.stv = Math.max(this.stv, st.stv);
        this.prompt = st.prompt || this.prompt;
        if (st.state === 'closed') {
            // stv enorme = resposta sintética do servidor (a sessão já foi encerrada e limpa): o aviso do worker se perdeu
            var synthetic = st.stv > 1e15;
            this.onClosed(st.reason || 'closed', synthetic ? this.reasonText(st.reason) : null, 'warn');
            return;
        }
        this.setStatus('on', T.connected);
        this.setMode(st.input);
    };

    App.prototype.setMode = function (input) {
        if (input === this.mode && this.editing) { return; }
        this.mode = input;
        if (input === 'prompt' || input === 'dialog' || input === 'secret') {
            var reentry = this.reentry; // só é consumido ao voltar a editar (help/Tab passam por "busy")
            this.reentry = null;
            this.beginLine(input, reentry);
        } else {
            this.editing = false;
        }
        this.updateUi();
    };

    /** Liga o editor à tela quando ela se estabiliza (todas as escritas anteriores processadas). */
    App.prototype.beginLine = function (kind, reentry) {
        var self = this, gen = this.gen;
        this.editing = false;
        this.w('').then(function () {
            if (gen !== self.gen || self.mode !== kind) { return; }
            var ed = self.editor, b = self.term.buffer.active;
            ed.cols = self.term.cols;
            ed.echo = kind !== 'secret';
            if (reentry === 'keep') {
                // Tab: a tela não foi tocada; o buffer e o cursor continuam válidos.
                ed._prevText = ed.echo ? ed.buf : '';
            } else if (reentry === 'help') {
                // "?": o equipamento redesenhou "prompt + linha" e o cursor ficou no fim dela.
                ed.cur = ed.buf.length;
                ed.captureStart(b.cursorX, ed.buf.length);
            } else {
                ed.reset();
                ed.captureStart(b.cursorX, 0);
            }
            self.editing = true;
            self.flushTypeahead();
        });
    };

    /** Linhas coladas e texto digitado enquanto o equipamento estava ocupado. */
    App.prototype.flushTypeahead = function () {
        if (!this.editing) { return; }
        if (this.queue.length) {
            if (typeof this.queue[0] !== 'string' && this.queue[0].favoriteId && this.mode !== 'prompt') { return; }
            var queued = this.queue.shift();
            var line = typeof queued === 'string' ? queued : queued.line;
            this.updateQueueInfo();
            this.editing = false;
            if (this.mode === 'prompt') { this.sendLine(line, typeof queued === 'string' ? 0 : queued.favoriteId); } else { this.sendRaw(line + '\r'); }
            return;
        }
        if (this.pending) {
            var text = this.pending;
            this.pending = '';
            this.handleTokens(LineEditor.tokenize(text), true);
        }
    };

    // ------------------------------------------------------------------ teclado

    App.prototype.onData = function (data) {
        if (!this.session || this.mode === 'closed' || this.mode === 'none') { return; }
        var tokens = LineEditor.tokenize(data);
        var pasted = data.length > 1 && data.charAt(0) !== '\x1b';

        if (this.editing) { this.handleTokens(tokens, pasted); return; }
        if (this.mode === 'more') { this.handleMore(tokens); return; }
        this.handleBusy(tokens);
    };

    /** Equipamento ocupado: Ctrl+C interrompe; o resto vira "digitação antecipada" (sem eco). */
    App.prototype.handleBusy = function (tokens) {
        for (var i = 0; i < tokens.length; i++) {
            var tok = tokens[i];
            if (tok.t === 'char') {
                if (tok.ch !== '?' && this.pending.length < 500) { this.pending += tok.ch; }
            } else if (tok.k === 'backspace') {
                this.pending = this.pending.slice(0, -1);
            } else if (tok.k === 'enter') {
                if (this.pending.trim() !== '' && this.queue.length < 100) { this.queue.push(this.pending); }
                this.pending = '';
                this.updateQueueInfo();
            } else if (tok.k === 'ctrl-c') {
                this.ctrlC();
                return;
            }
        }
    };

    /** --More--: espaço (página), Enter (linha), q (sair), Ctrl+C. */
    App.prototype.handleMore = function (tokens) {
        for (var i = 0; i < tokens.length; i++) {
            var tok = tokens[i], key = null;
            if (tok.t === 'char') {
                if (tok.ch === ' ') { key = ' '; } else if (tok.ch === 'q' || tok.ch === 'Q') { key = 'q'; }
            } else if (tok.k === 'enter') { key = '\r'; }
            else if (tok.k === 'ctrl-c') { this.ctrlC(); return; }
            if (key !== null) { this.sendRaw(key); return; }
        }
    };

    /** Edição local da linha (prompt / pergunta / senha). */
    App.prototype.handleTokens = function (tokens, pasted) {
        var self = this, ed = this.editor;
        var prev = ed.screen();
        var before = { buf: ed.buf, cur: ed.cur };
        var submitted = [], action = null, help = false;

        for (var i = 0; i < tokens.length; i++) {
            var tok = tokens[i];
            if (tok.t === 'char' && tok.ch === '?' && this.mode === 'prompt') {
                if (!pasted) { help = true; break; }
                continue; // no prompt "?" nunca vai como texto: em colagens é descartado
            }
            var a = ed.handle(tok);
            if (a === 'enter') { submitted.push(ed.take()); }
            else if (a === 'tab' || a === 'ctrl-c' || a === 'clear') { action = a; break; }
        }

        if (submitted.length) {
            if (submitted.length > 1 && !window.confirm(clean(T.pasteMulti))) {
                ed.buf = before.buf; ed.cur = before.cur;
                this.w(ed.render(prev));
                return;
            }
            var first = submitted.shift();
            if (submitted.length) {
                this.queue = submitted.filter(function (l) { return l.trim() !== ''; }).concat(this.queue).slice(0, 100);
            }
            if (ed.buf) { this.pending += ed.buf; ed.reset(); }
            this.updateQueueInfo();
            this.submit(first, prev);
            return;
        }

        this.w(ed.render(prev)).then(function () {
            if (action === 'tab') { self.requestComplete(); }
            else if (action === 'ctrl-c') { self.ctrlC(); }
            else if (action === 'clear') { self.clearScreen(); }
            else if (help) { self.requestHelp(); }
        });
    };

    /** Apaga o eco local e envia a linha (comando, resposta de pergunta ou senha). */
    App.prototype.submit = function (line, prev) {
        var self = this, ed = this.editor, kind = this.mode;
        this.editing = false;
        var erase = ed.echo ? this.w(ed.erase(prev.cur)) : Promise.resolve();
        erase.then(function () {
            if (kind === 'prompt') { self.sendLine(line, self.favoriteInFlight || 0); self.favoriteInFlight = 0; } else { self.sendRaw(line + '\r'); }
        });
    };

    // ------------------------------------------------------------------ envio ao servidor

    App.prototype.input = function (payload) {
        var self = this;
        if (!this.session) { return Promise.reject(new Error(T.sessionClosed)); }
        this.inflight++;
        return CNM.post('sessions/' + this.session.token + '/input', payload).then(function (r) {
            self.inflight--;
            return r;
        }, function (err) {
            self.inflight--;
            throw err;
        });
    };

    App.prototype.inputFailed = function (err, restore) {
        if (err.code === 'cnm_favorite_type') {
            this.queue = [];
            this.updateQueueInfo();
            this.say(err.message, 'error');
            return;
        }
        if (err.status === 404 || err.status === 410 || err.status === 403) {
            this.onClosed('lost', err.message);
            return;
        }
        if (restore) { this.pending = restore + this.pending; }
        this.say(err.message, 'error');
    };

    App.prototype.sendLine = function (line, favoriteId) {
        var self = this;
        this.mode = 'busy';
        this.editing = false;
        this.updateUi();
        this.input({ type: 'line', line: line, favorite_id: favoriteId || 0 }).then(function (r) {
            if (r.ok === false) {
                if (r.error === 'closed') { self.offerState(r.st, true); return; }
                // não estava no prompt: devolve a linha ao usuário e espera o estado real
                self.pending = line + self.pending;
            } else if (r.accepted === false) {
                self.queue = []; // bloqueada pela política: não segue com as linhas enfileiradas
                self.updateQueueInfo();
            }
            self.offerState(r.st, true);
        }).catch(function (err) { self.inputFailed(err, line); });
    };

    App.prototype.sendRaw = function (data) {
        var self = this;
        this.mode = 'busy';
        this.editing = false;
        this.updateUi();
        this.input({ type: 'raw', data: data }).then(function (r) {
            self.offerState(r.st, true);
        }).catch(function (err) { self.inputFailed(err, null); });
    };

    /** "?" : pergunta de ajuda ao equipamento com a linha atual; a lista volta pela saída normal. */
    App.prototype.requestHelp = function () {
        var self = this, ed = this.editor;
        if (this.mode !== 'prompt' || !this.editing) { return; }
        var prev = ed.screen();
        ed.end();
        var line = ed.buf;
        this.editing = false;
        this.reentry = 'help';
        this.w(ed.erase(prev.cur)).then(function () {
            self.mode = 'busy';
            self.updateUi();
            return self.input({ type: 'help', line: line });
        }).then(function (r) {
            if (r.ok === false) { throw new Error(r.error || 'help'); }
            self.offerState(r.st, true);
        }).catch(function (err) {
            // não foi possível pedir ajuda: redesenha a linha como estava
            self.reentry = null;
            if (err && err.status) { self.inputFailed(err, null); return; }
            self.mode = 'prompt';
            ed.captureStart(self.term.buffer.active.cursorX, 0);
            self.w(ed.render({ len: 0, cur: 0 })).then(function () { self.editing = true; self.updateUi(); });
        });
    };

    /** Tab: o equipamento diz qual seria a linha completada (a saída dele é suprimida no servidor). */
    App.prototype.requestComplete = function () {
        var self = this, ed = this.editor;
        if (this.mode !== 'prompt' || !this.editing || ed.buf.trim() === '') { return; }
        var line = ed.buf;
        this.editing = false;
        this.reentry = 'keep';
        this.mode = 'busy';
        this.updateUi();
        this.input({ type: 'complete', line: line }).then(function (r) {
            var work = Promise.resolve();
            if (r.ok !== false && typeof r.line === 'string' && r.line !== line && r.line.indexOf(line) === 0) {
                var prev = ed.screen();
                ed.set(r.line);
                work = self.w(ed.render(prev));
            } else if (r.ok === false) {
                self.reentry = null;
            }
            return work.then(function () { self.offerState(r.st, true); });
        }).catch(function (err) {
            self.reentry = null;
            self.inputFailed(err, null);
        });
    };

    App.prototype.ctrlC = function () {
        var self = this, ed = this.editor;
        if (!this.session || this.mode === 'closed' || this.mode === 'none') { return; }
        this.queue = [];
        this.pending = '';
        this.updateQueueInfo();

        if (this.mode === 'prompt' && this.editing) {
            // Como no console: mostra ^C, descarta a linha e abre um prompt novo (nada vai ao equipamento).
            var prev = ed.screen();
            this.editing = false;
            ed.end();
            this.w(ed.render(prev)).then(function () {
                return self.w('^C\r\n' + self.prompt);
            }).then(function () {
                ed.reset();
                ed.captureStart(self.term.buffer.active.cursorX, 0);
                self.editing = true;
            });
            return;
        }
        if (this.mode === 'busy' || this.mode === 'more' || this.mode === 'dialog' || this.mode === 'secret' || this.editing) {
            if (this.editing) { ed.reset(); this.editing = false; }
            this.input({ type: 'interrupt' }).then(function (r) {
                self.offerState(r.st, true);
            }).catch(function (err) { self.inputFailed(err, null); });
        }
    };

    // ------------------------------------------------------------------ tela

    App.prototype.clearScreen = function () {
        var self = this, ed = this.editor;
        var redraw = this.editing && this.mode === 'prompt';
        this.w('\x1b[2J\x1b[3J\x1b[H').then(function () {
            if (!redraw) { return; }
            return self.w(self.prompt).then(function () {
                ed.captureStart(self.term.buffer.active.cursorX, 0);
                return self.w(ed.render({ len: 0, cur: 0 }));
            });
        });
    };

    App.prototype.setStatus = function (kind, text) {
        var s = this.ui.status;
        s.className = 'cnm-status cnm-status--' + kind;
        if (s.lastElementChild) { s.lastElementChild.textContent = text; }
    };

    App.prototype.updateQueueInfo = function () {
        var n = this.queue.length;
        this.ui.status.setAttribute('title', n ? (n + ' ↵') : '');
    };

    App.prototype.updateUi = function () {
        var live = !!this.session && this.mode !== 'closed';
        var ui = this.ui;
        ui.connect.disabled = live || this.connecting;
        ui.reconnect.disabled = this.connecting || !(live || this.lastDevice || parseInt(ui.select.value, 10));
        ui.disconnect.disabled = !live;
        ui.ctrlc.disabled = !live;
        ui.select.disabled = live || this.connecting;
    };

    // ------------------------------------------------------------------ favoritos

    App.prototype.loadFavorites = function () {
        var self = this, list = this.ui.favorites;
        if (!list) { return; }
        CNM.get('favorites').then(function (r) {
            CNM.clear(list);
            var items = (r && r.favorites) || [];
            if (!items.length) { list.appendChild(el('li', { 'class': 'description', text: T.noFavorites })); return; }
            items.forEach(function (f) {
                var selected = self.ui.select && self.ui.select.options[self.ui.select.selectedIndex];
                var deviceType = selected ? selected.getAttribute('data-device-type') : '';
                var compatible = !f.device_type || !deviceType || f.device_type === deviceType;
                var li = el('li', { 'class': 'cnm-fav' }, [
                    el('div', { 'class': 'cnm-fav__name', text: f.name, title: f.description || '' }),
                    el('code', { text: f.command }),
                    el('div', { 'class': 'cnm-fav__actions' }, [
                        el('button', { type: 'button', 'class': 'button button-small', text: '↵', title: T.run, disabled: !compatible, onclick: function () { self.useCommand(f.command, true, f.id); } }),
                        el('button', { type: 'button', 'class': 'button button-small', text: '⇥', title: 'Inserir', disabled: !compatible, onclick: function () { self.useCommand(f.command, false, f.id); } })
                    ])
                ]);
                list.appendChild(li);
            });
        }).catch(function () {
            CNM.clear(list);
            list.appendChild(el('li', { 'class': 'description', text: T.networkError }));
        });
    };

    /** Favorito: só texto. Passa pela mesma edição/validação de qualquer linha digitada. */
    App.prototype.useCommand = function (command, run, favoriteId) {
        var ed = this.editor;
        if (!this.session || this.mode === 'closed') { return; }
        var lines = String(command).split(/\r?\n/).map(function (line) { return line.trim(); }).filter(Boolean);
        if (!lines.length) { return; }
        if (run && this.queue.length + lines.length > 100) { this.say('O limite da fila é 100 comandos.', 'error'); return; }
        if (this.mode === 'prompt' && this.editing) {
            var prev = ed.screen();
            ed.set(lines[0]);
            if (run) {
                var line = ed.take();
                this.favoriteInFlight = favoriteId || 0;
                this.submit(line, prev);
                for (var n = 1; n < lines.length && this.queue.length < 100; n++) { this.queue.push({ line: lines[n], favoriteId: favoriteId || 0 }); }
            } else {
                this.w(ed.render(prev));
            }
        } else if (run) {
            for (var i = 0; i < lines.length && this.queue.length < 100; i++) { this.queue.push({ line: lines[i], favoriteId: favoriteId || 0 }); }
            this.updateQueueInfo();
        } else {
            this.pending = lines[0];
        }
        this.term.focus();
    };

    CNM.ready(function () {
        if (document.getElementById('cnm-terminal-page')) { window.CNM_TERMINAL = new App(); }
    });
})();
