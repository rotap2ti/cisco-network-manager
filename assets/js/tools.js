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

                if (item.output) {
                    var pre = el('pre', { 'class': 'cnm-pre', tabindex: '0', text: item.output });
                    if (table) {
                        box.appendChild(el('details', { 'class': 'cnm-help' }, [el('summary', { text: T.rawOutput }), pre]));
                    } else if (item.supported !== false) {
                        box.appendChild(pre);
                    }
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
