/**
 * Cisco Network Manager — cliente da API REST + utilitários de DOM.
 *
 * Regras: nenhum dado do servidor entra no DOM por innerHTML (somente textContent/atributos via el()),
 * e nenhum segredo existe aqui: a API nunca devolve credenciais.
 */
(function (global) {
    'use strict';

    var cfg = global.CNM_CONFIG || {};
    var i18n = cfg.i18n || {};

    function buildUrl(path, query) {
        var url = String(cfg.rest || '') + String(path).replace(/^\//, '');
        if (query) {
            var parts = [];
            Object.keys(query).forEach(function (key) {
                var value = query[key];
                if (value !== undefined && value !== null) {
                    parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(value));
                }
            });
            if (parts.length) {
                url += (url.indexOf('?') === -1 ? '?' : '&') + parts.join('&');
            }
        }
        return url;
    }

    function parseBody(text) {
        try {
            return text ? JSON.parse(text) : null;
        } catch (e) {
            return null;
        }
    }

    /** O nonce REST expira (12–24 h): páginas abertas por muito tempo pedem um novo ao WordPress. */
    var refreshing = null;
    function refreshNonce() {
        if (!refreshing) {
            var ajax = global.ajaxurl || '/wp-admin/admin-ajax.php';
            refreshing = fetch(ajax + '?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (t) {
                    t = (t || '').trim();
                    if (/^[a-f0-9]{8,12}$/i.test(t)) {
                        cfg.nonce = t;
                        return true;
                    }
                    return false;
                })
                .catch(function () { return false; })
                .then(function (ok) { refreshing = null; return ok; });
        }
        return refreshing;
    }

    function request(method, path, opts, retried) {
        opts = opts || {};
        var headers = { 'X-WP-Nonce': cfg.nonce, 'Accept': 'application/json' };
        var init = { method: method, headers: headers, credentials: 'same-origin', cache: 'no-store' };
        if (opts.body !== undefined) {
            headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(opts.body);
        }
        if (opts.signal) { init.signal = opts.signal; }

        return fetch(buildUrl(path, opts.query), init).then(function (res) {
            return res.text().then(function (text) {
                var data = parseBody(text);
                if (res.ok) { return data; }
                if (!retried && res.status === 403 && data && data.code === 'rest_cookie_invalid_nonce') {
                    return refreshNonce().then(function (ok) {
                        if (ok) { return request(method, path, opts, true); }
                        throw httpError(res.status, data);
                    });
                }
                throw httpError(res.status, data);
            });
        }, function (e) {
            if (e && e.name === 'AbortError') { throw e; }
            var err = new Error(i18n.networkError || 'Network error');
            err.status = 0;
            err.network = true;
            throw err;
        });
    }

    function httpError(status, data) {
        var err = new Error((data && data.message) || (i18n.networkError || 'Error'));
        err.status = status;
        err.code = data && data.code;
        err.data = data;
        return err;
    }

    /** Cria um elemento. attrs: class, text, on<evento>, demais viram atributos. children: nós ou strings. */
    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                var v = attrs[k];
                if (v === undefined || v === null || v === false) { return; }
                if (k === 'class') { node.className = v; }
                else if (k === 'text') { node.textContent = String(v); }
                else if (k.slice(0, 2) === 'on' && typeof v === 'function') { node.addEventListener(k.slice(2), v); }
                else { node.setAttribute(k, v === true ? '' : String(v)); }
            });
        }
        (children || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) { return; }
            node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return node;
    }

    function clear(node) {
        while (node && node.firstChild) { node.removeChild(node.firstChild); }
        return node;
    }

    function fmtDate(iso) {
        if (!iso) { return '—'; }
        var d = new Date(iso);
        return isNaN(d.getTime()) ? '—' : d.toLocaleString();
    }

    function fmtNum(v, suffix) {
        return v === null || v === undefined ? '—' : String(v) + (suffix || '');
    }

    function fmtUptime(seconds) {
        if (seconds === null || seconds === undefined) { return '—'; }
        var s = Math.max(0, Math.floor(seconds));
        var d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
        return (d ? d + 'd ' : '') + (h || d ? h + 'h ' : '') + m + 'min';
    }

    /** Tabela genérica a partir de um array de objetos/linhas ou de um objeto chave/valor. */
    function table(data, opts) {
        opts = opts || {};
        var wrap = el('div', { 'class': 'cnm-scroll' });
        var t = el('table', { 'class': 'widefat striped cnm-table' });
        wrap.appendChild(t);

        function text(v) {
            if (v === null || v === undefined || v === '') { return '—'; }
            if (Array.isArray(v)) { return v.map(text).join(', '); }
            if (typeof v === 'object') { return JSON.stringify(v); }
            return String(v);
        }

        if (Array.isArray(data)) {
            var cols = [];
            data.forEach(function (row) {
                if (row && typeof row === 'object' && !Array.isArray(row)) {
                    Object.keys(row).forEach(function (k) { if (cols.indexOf(k) === -1) { cols.push(k); } });
                }
            });
            cols = cols.slice(0, opts.maxCols || 14);
            var head = el('tr');
            cols.forEach(function (c) { head.appendChild(el('th', { text: c })); });
            t.appendChild(el('thead', null, [head]));
            var body = el('tbody');
            data.slice(0, opts.maxRows || 1000).forEach(function (row) {
                var tr = el('tr');
                cols.forEach(function (c) { tr.appendChild(el('td', { text: text(row ? row[c] : null) })); });
                body.appendChild(tr);
            });
            t.appendChild(body);
        } else if (data && typeof data === 'object') {
            var tb = el('tbody');
            Object.keys(data).forEach(function (k) {
                tb.appendChild(el('tr', null, [el('th', { scope: 'row', text: k }), el('td', { text: text(data[k]) })]));
            });
            t.appendChild(tb);
        }
        return wrap;
    }

    function ready(fn) {
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
        else { fn(); }
    }

    global.CNM = {
        cfg: cfg,
        i18n: i18n,
        request: request,
        get: function (path, query, signal) { return request('GET', path, { query: query, signal: signal }); },
        post: function (path, body, signal) { return request('POST', path, { body: body === undefined ? {} : body, signal: signal }); },
        del: function (path) { return request('DELETE', path, {}); },
        el: el,
        clear: clear,
        table: table,
        fmtDate: fmtDate,
        fmtNum: fmtNum,
        fmtUptime: fmtUptime,
        ready: ready
    };
})(window);
