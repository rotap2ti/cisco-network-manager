/**
 * Cisco Network Manager — consultas pré-definidas (informações, interfaces, rotas, vizinhos, VLANs…).
 * O navegador só escolhe o TIPO da consulta; os comandos são fixos no servidor.
 * Mostra sempre a saída real do equipamento; as tabelas são apenas uma leitura dela.
 */
(function () {
    'use strict';

    var CNM = window.CNM;
    if (!CNM) { return; }
    var el = CNM.el, T = CNM.i18n;

    CNM.ready(function () {
        var root = document.getElementById('cnm-tools');
        if (!root) { return; }
        var select = document.getElementById('cnm-tools-device');
        var statusBox = document.getElementById('cnm-tools-status');
        var result = document.getElementById('cnm-tools-result');
        var buttons = Array.prototype.slice.call(root.querySelectorAll('.cnm-kind'));
        function filterButtons() {
            var option = select.options[select.selectedIndex];
            var type = option ? option.getAttribute('data-device-type') : '';
            buttons.forEach(function (b) {
                var types = (b.getAttribute('data-device-types') || '').split(',').filter(Boolean);
                b.hidden = !!(type && types.length && types.indexOf(type) === -1);
            });
        }
        select.addEventListener('change', filterButtons);
        filterButtons();
        var token = 0;

        function setBusy(busy) {
            buttons.forEach(function (b) { b.disabled = busy; });
            select.disabled = busy;
        }

        function hasRows(parsed) {
            if (!parsed) { return false; }
            return Array.isArray(parsed) ? parsed.length > 0 : Object.keys(parsed).length > 0;
        }

        function outputPage(text) {
            var page = el('article', { 'class': 'cnm-output-page' });
            var details = null;
            function flushDetails() {
                if (details && details.childNodes.length) { page.appendChild(details); }
                details = null;
            }
            String(text).split(/\r?\n/).forEach(function (line) {
                var value = line.trim();
                if (!value || /^[-=]{3,}$/.test(value)) { return; }
                var pair = value.match(/^([^:]{2,60}):\s*(.*)$/);
                if (pair) {
                    if (!details) { details = el('dl', { 'class': 'cnm-output-fields' }); }
                    details.appendChild(el('dt', { text: pair[1] }));
                    details.appendChild(el('dd', { text: pair[2] || '—' }));
                } else {
                    flushDetails();
                    if (value.length <= 80 && /^[A-Z][A-Z0-9 _./()-]+$/.test(value)) {
                        page.appendChild(el('h4', { text: value }));
                    } else {
                        page.appendChild(el('p', { text: value }));
                    }
                }
            });
            flushDetails();
            return page;
        }

        function render(r) {
            CNM.clear(result);
            statusBox.textContent = r.label + ' — ' + CNM.fmtDate(r.collected_at) + (r.privileged ? ' (modo privilegiado)' : '');

            (r.results || []).forEach(function (item) {
                var box = el('section', { 'class': 'cnm-panel' }, [el('h3', null, [el('code', { text: item.command })])]);
                var table = item.supported !== false && !item.error && hasRows(item.parsed) ? CNM.table(item.parsed) : null;

                if (item.error) {
                    box.appendChild(el('p', { 'class': 'cnm-error', text: item.error }));
                } else if (item.supported === false) {
                    box.appendChild(el('p', { 'class': 'description', text: T.unsupported }));
                }
                if (table) { box.appendChild(table); }

                if (item.output && item.supported !== false) {
                    var pageView = outputPage(item.output);
                    var rawView = el('pre', { 'class': 'cnm-pre', tabindex: '0', text: item.output, hidden: true });
                    var pageButton = el('button', { type: 'button', 'class': 'button button-small', 'aria-pressed': 'true', text: T.pageView });
                    var rawButton = el('button', { type: 'button', 'class': 'button button-small', 'aria-pressed': 'false', text: T.rawOutput });
                    pageButton.addEventListener('click', function () { pageView.hidden = false; rawView.hidden = true; pageButton.setAttribute('aria-pressed', 'true'); rawButton.setAttribute('aria-pressed', 'false'); });
                    rawButton.addEventListener('click', function () { pageView.hidden = true; rawView.hidden = false; pageButton.setAttribute('aria-pressed', 'false'); rawButton.setAttribute('aria-pressed', 'true'); });
                    box.appendChild(el('div', { 'class': 'cnm-output-switch' }, [pageButton, rawButton]));
                    box.appendChild(pageView);
                    box.appendChild(rawView);
                }
                if (item.truncated) { box.appendChild(el('p', { 'class': 'description', text: T.truncated })); }
                result.appendChild(box);
            });
        }

        function run(kind, button) {
            var id = parseInt(select.value, 10);
            if (!id) { statusBox.textContent = T.selectDevice; return; }
            var mine = ++token;
            buttons.forEach(function (b) { b.setAttribute('aria-selected', b === button ? 'true' : 'false'); });
            CNM.clear(result);
            statusBox.textContent = T.loading;
            setBusy(true);
            CNM.get('devices/' + id + '/query/' + encodeURIComponent(kind)).then(function (r) {
                if (mine === token) { render(r); }
            }).catch(function (err) {
                if (mine === token) { statusBox.textContent = err.message; }
            }).then(function () { setBusy(false); });
        }

        buttons.forEach(function (b) {
            b.addEventListener('click', function () { run(b.getAttribute('data-kind'), b); });
        });
        statusBox.textContent = T.selectKind;
    });
})();
