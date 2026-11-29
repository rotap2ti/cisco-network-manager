/**
 * Cisco Network Manager — editor de linha do terminal (modo "cozido").
 *
 * O navegador edita a linha localmente e só a envia no Enter; o equipamento recebe sempre
 * "<linha>\r" e a política de comandos é aplicada no servidor sobre exatamente esses bytes.
 * Este módulo não depende de DOM nem do xterm: gera sequências ANSI e é testável em Node.
 *
 * Geometria: o cursor do terminal fica sempre no índice `cur` do buffer; `startX` é a coluna
 * onde o texto digitado começa (logo após o prompt) e `cols` a largura do terminal.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) { module.exports = api; }
    else { root.CNM = root.CNM || {}; root.CNM.LineEditor = api; }
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var MAX_LEN = 500;
    var MAX_HISTORY = 200;

    function LineEditor(opts) {
        opts = opts || {};
        this.cols = opts.cols || 120;
        this.maxLen = opts.maxLen || MAX_LEN;
        this.startX = 0;
        this.echo = true;
        this.buf = '';
        this.cur = 0;
        this.history = [];
        this.histPos = -1;
        this.draft = '';
        this.dropped = 0; // caracteres não aceitos na última tokenização
    }

    // ------------------------------------------------------------------ entrada

    var CSI_KEYS = { A: 'up', B: 'down', C: 'right', D: 'left', H: 'home', F: 'end' };
    var CSI_TILDE = { '1': 'home', '7': 'home', '4': 'end', '8': 'end', '3': 'delete' };
    var CTRL = {
        '\x01': 'home', '\x02': 'left', '\x03': 'ctrl-c', '\x04': 'ctrl-d', '\x05': 'end', '\x06': 'right',
        '\x0b': 'kill-end', '\x0c': 'clear', '\x0e': 'down', '\x10': 'up', '\x15': 'kill-start',
        '\x17': 'kill-word', '\x1a': 'ctrl-z', '\x7f': 'backspace', '\x08': 'backspace', '\t': 'tab'
    };

    /** Aceita ASCII imprimível e letras latinas acentuadas (descrições em português/espanhol/francês). */
    function printable(code) {
        return (code >= 0x20 && code <= 0x7e) || (code >= 0xa0 && code <= 0x24f);
    }

    /**
     * Converte os bytes recebidos do xterm (teclas, colagem) em tokens.
     * @return {Array<{t:string,k?:string,ch?:string}>} t = 'key' | 'char'
     */
    LineEditor.tokenize = function (data) {
        var out = [], i = 0, n = data.length, dropped = 0;
        while (i < n) {
            var c = data.charAt(i), code = data.charCodeAt(i);
            if (c === '\x1b') {
                var nx = data.charAt(i + 1);
                if (nx === '[') {
                    var j = i + 2;
                    while (j < n && /[0-9;:]/.test(data.charAt(j))) { j++; }
                    var params = data.slice(i + 2, j), fin = data.charAt(j);
                    i = j + 1;
                    var k = null;
                    if (fin === '~') { k = CSI_TILDE[params.split(';')[0]] || null; }
                    else if (CSI_KEYS[fin]) {
                        k = CSI_KEYS[fin];
                        if (/;[2-8]$/.test(params) && /;(?:3|5|7)$/.test(params)) {
                            if (k === 'left') { k = 'word-left'; } else if (k === 'right') { k = 'word-right'; }
                        }
                    }
                    if (k) { out.push({ t: 'key', k: k }); }
                    continue;
                }
                if (nx === 'O') {
                    var f = data.charAt(i + 2);
                    i += 3;
                    if (CSI_KEYS[f]) { out.push({ t: 'key', k: CSI_KEYS[f] }); }
                    continue;
                }
                if (i + 1 < n) {
                    i += 2;
                    if (nx === 'b') { out.push({ t: 'key', k: 'word-left' }); }
                    else if (nx === 'f') { out.push({ t: 'key', k: 'word-right' }); }
                    else if (nx === '\x7f') { out.push({ t: 'key', k: 'kill-word' }); }
                    continue;
                }
                i++;
                continue;
            }
            if (c === '\r') {
                out.push({ t: 'key', k: 'enter' });
                i += data.charAt(i + 1) === '\n' ? 2 : 1;
                continue;
            }
            if (c === '\n') {
                out.push({ t: 'key', k: 'enter' });
                i++;
                continue;
            }
            if (CTRL[c]) {
                out.push({ t: 'key', k: CTRL[c] });
                i++;
                continue;
            }
            if (printable(code)) {
                out.push({ t: 'char', ch: c });
            } else {
                dropped++;
            }
            i++;
        }
        LineEditor.lastDropped = dropped;
        return out;
    };

    // ------------------------------------------------------------------ edição

    LineEditor.prototype.reset = function () {
        this.buf = '';
        this.cur = 0;
        this.histPos = -1;
        this.draft = '';
    };

    LineEditor.prototype.set = function (text) {
        this.buf = String(text).slice(0, this.maxLen);
        this.cur = this.buf.length;
    };

    LineEditor.prototype.insert = function (text) {
        var room = this.maxLen - this.buf.length;
        if (room <= 0) { return false; }
        text = String(text).slice(0, room);
        this.buf = this.buf.slice(0, this.cur) + text + this.buf.slice(this.cur);
        this.cur += text.length;
        this.histPos = -1;
        return true;
    };

    LineEditor.prototype.backspace = function () {
        if (this.cur > 0) {
            this.buf = this.buf.slice(0, this.cur - 1) + this.buf.slice(this.cur);
            this.cur--;
        }
    };

    LineEditor.prototype.del = function () {
        if (this.cur < this.buf.length) { this.buf = this.buf.slice(0, this.cur) + this.buf.slice(this.cur + 1); }
    };

    LineEditor.prototype.left = function () { if (this.cur > 0) { this.cur--; } };
    LineEditor.prototype.right = function () { if (this.cur < this.buf.length) { this.cur++; } };
    LineEditor.prototype.home = function () { this.cur = 0; };
    LineEditor.prototype.end = function () { this.cur = this.buf.length; };

    LineEditor.prototype.wordLeft = function () {
        var i = this.cur;
        while (i > 0 && this.buf.charAt(i - 1) === ' ') { i--; }
        while (i > 0 && this.buf.charAt(i - 1) !== ' ') { i--; }
        this.cur = i;
    };

    LineEditor.prototype.wordRight = function () {
        var i = this.cur, n = this.buf.length;
        while (i < n && this.buf.charAt(i) === ' ') { i++; }
        while (i < n && this.buf.charAt(i) !== ' ') { i++; }
        this.cur = i;
    };

    LineEditor.prototype.killToEnd = function () { this.buf = this.buf.slice(0, this.cur); };
    LineEditor.prototype.killToStart = function () { this.buf = this.buf.slice(this.cur); this.cur = 0; };

    LineEditor.prototype.killWord = function () {
        var end = this.cur;
        this.wordLeft();
        this.buf = this.buf.slice(0, this.cur) + this.buf.slice(end);
    };

    /**
     * Aplica um token de edição. Devolve null quando consumido; caso contrário o nome da tecla que o
     * chamador precisa tratar ('enter', 'tab', 'ctrl-c', 'ctrl-d', 'ctrl-z', 'clear').
     * A tecla "?" não passa por aqui: ela é interceptada antes (ajuda do IOS).
     */
    LineEditor.prototype.handle = function (tok) {
        if (tok.t === 'char') { this.insert(tok.ch); return null; }
        switch (tok.k) {
            case 'left': this.left(); return null;
            case 'right': this.right(); return null;
            case 'home': this.home(); return null;
            case 'end': this.end(); return null;
            case 'word-left': this.wordLeft(); return null;
            case 'word-right': this.wordRight(); return null;
            case 'backspace': this.backspace(); return null;
            case 'delete': this.del(); return null;
            case 'kill-end': this.killToEnd(); return null;
            case 'kill-start': this.killToStart(); return null;
            case 'kill-word': this.killWord(); return null;
            case 'up': this.historyPrev(); return null;
            case 'down': this.historyNext(); return null;
            default: return tok.k;
        }
    };

    // ---------------------------------------------------------------- histórico

    LineEditor.prototype.historyPrev = function () {
        if (!this.history.length) { return; }
        if (this.histPos === -1) { this.draft = this.buf; this.histPos = this.history.length - 1; }
        else if (this.histPos > 0) { this.histPos--; }
        this.set(this.history[this.histPos]);
    };

    LineEditor.prototype.historyNext = function () {
        if (this.histPos === -1) { return; }
        if (this.histPos < this.history.length - 1) {
            this.histPos++;
            this.set(this.history[this.histPos]);
        } else {
            this.histPos = -1;
            this.set(this.draft);
        }
    };

    /** Entrega a linha digitada e limpa o buffer. Só linhas visíveis (não secretas) entram no histórico. */
    LineEditor.prototype.take = function () {
        var line = this.buf;
        if (this.echo && line.trim() !== '' && this.history[this.history.length - 1] !== line) {
            this.history.push(line);
            if (this.history.length > MAX_HISTORY) { this.history.shift(); }
        }
        this.reset();
        return line;
    };

    // ------------------------------------------------------------- renderização

    /** Posição (linha relativa ao início, coluna) do índice `index` do buffer. */
    LineEditor.prototype.pos = function (index) {
        var offset = this.startX + index;
        return { row: Math.floor(offset / this.cols), col: offset % this.cols };
    };

    /** Move o cursor do índice `fromCur` para o início do texto digitado. */
    LineEditor.prototype.gotoStart = function (fromCur) {
        var rows = this.pos(fromCur).row, out = '';
        if (rows > 0) { out += '\x1b[' + rows + 'A'; }
        return out + '\x1b[' + (this.startX + 1) + 'G';
    };

    /** Apaga o eco local (do início ao fim da tela) e deixa o cursor no início do texto. */
    LineEditor.prototype.erase = function (fromCur) {
        return this.gotoStart(fromCur) + '\x1b[J';
    };

    /**
     * Redesenha a linha. `prev` = { len, cur } do que está na tela (cursor no índice prev.cur).
     * Caminho rápido: inserir no fim sem quebrar linha escreve só o sufixo.
     */
    LineEditor.prototype.render = function (prev) {
        var text = this.echo ? this.buf : '';
        var len = text.length;
        var cur = this.echo ? this.cur : 0;
        var cols = this.cols;

        if (this.echo && prev.cur === prev.len && cur === len && len > prev.len && this._prevText !== undefined &&
            text.slice(0, prev.len) === this._prevText && (this.startX + len) % cols !== 0 &&
            Math.floor((this.startX + len) / cols) === Math.floor((this.startX + prev.len) / cols)) {
            this._prevText = text;
            return text.slice(prev.len);
        }

        var out = this.gotoStart(prev.cur) + '\x1b[J' + text;
        var oEnd = this.startX + len;
        if (len > 0 && oEnd % cols === 0) { out += ' \b'; } // força a quebra pendente do xterm
        var rowEnd = Math.floor(oEnd / cols);
        var at = this.pos(cur);
        if (rowEnd > at.row) { out += '\x1b[' + (rowEnd - at.row) + 'A'; }
        out += '\x1b[' + (at.col + 1) + 'G';
        this._prevText = text;
        return out;
    };

    /** Estado que está na tela após render(): usado como `prev` da próxima chamada. */
    LineEditor.prototype.screen = function () {
        return { len: this.echo ? this.buf.length : 0, cur: this.echo ? this.cur : 0 };
    };

    /** Define a origem do texto a partir da coluna do cursor, estando o cursor no índice `index` do buffer. */
    LineEditor.prototype.captureStart = function (cursorX, index) {
        var x = cursorX - (index || 0);
        this.startX = ((x % this.cols) + this.cols) % this.cols;
        this._prevText = this.echo ? this.buf : '';
    };

    return LineEditor;
});
