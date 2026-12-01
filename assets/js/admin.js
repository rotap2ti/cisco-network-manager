/**
 * Cisco Network Manager — comportamentos das telas de administração:
 * confirmações, formulário de equipamento, teste de conexão e confiança da chave de host.
 */
(function () {
    'use strict';

    var CNM = window.CNM;
    if (!CNM) { return; }
    var el = CNM.el, T = CNM.i18n;

    CNM.ready(function () {
        var deviceSearch = document.getElementById('cnm-device-search');
        if (deviceSearch) {
            var rows = Array.prototype.slice.call(document.querySelectorAll('.cnm-device-row'));
            var count = document.getElementById('cnm-device-search-count');
            var noResults = document.querySelector('.cnm-device-no-results');
            var filterDevices = function () {
                var query = deviceSearch.value.trim().toLocaleLowerCase();
                var visible = 0;
                rows.forEach(function (row) {
                    var match = !query || (row.getAttribute('data-search') || '').toLocaleLowerCase().indexOf(query) !== -1;
                    row.hidden = !match;
                    if (match) { visible += 1; }
                });
                if (noResults) { noResults.hidden = visible > 0; }
                if (count) { count.textContent = visible + ' equipamento(s)'; }
            };
            deviceSearch.addEventListener('input', filterDevices);
            filterDevices();
        }

        // Confirmação antes de enviar formulários destrutivos (data-confirm).
        document.addEventListener('submit', function (e) {
            var form = e.target;
            var message = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
            if (message && !window.confirm(message)) { e.preventDefault(); }
        });

        // Formulário de equipamento: mostra só o bloco do tipo de autenticação escolhido.
        var deviceForm = document.getElementById('cnm-device-form');
        if (deviceForm) {
            var sync = function () {
                var checked = deviceForm.querySelector('input[name="auth_type"]:checked');
                var type = checked ? checked.value : 'password';
                Array.prototype.forEach.call(deviceForm.querySelectorAll('.cnm-auth'), function (row) {
                    row.hidden = !row.classList.contains('cnm-auth--' + type);
                });
            };
            Array.prototype.forEach.call(deviceForm.querySelectorAll('input[name="auth_type"]'), function (r) {
                r.addEventListener('change', sync);
            });
            sync();

            var typeSelect = deviceForm.querySelector('#cnm-type');
            var modelSelect = deviceForm.querySelector('#cnm-model');
            if (typeSelect && modelSelect) {
                var modelOptions = Array.prototype.slice.call(modelSelect.options);
                var filterModels = function (typeChanged) {
                    var type = typeSelect.value;
                    var selected = modelSelect.options[modelSelect.selectedIndex];
                    var currentValue = selected ? selected.value : '';
                    if (typeChanged && selected && selected.getAttribute('data-device-type') !== 'all' && selected.getAttribute('data-device-type') !== type) {
                        currentValue = '';
                    }
                    modelOptions.forEach(function (option) {
                        var optionType = option.getAttribute('data-device-type') || 'all';
                        option.hidden = optionType !== 'all' && optionType !== type;
                        option.disabled = option.hidden;
                        option.selected = false;
                    });
                    var match = modelOptions.find(function (option) {
                        var optionType = option.getAttribute('data-device-type') || 'all';
                        return option.value === currentValue && (optionType === 'all' || optionType === type);
                    });
                    (match || modelOptions[0]).selected = true;
                };
                typeSelect.addEventListener('change', function () { filterModels(true); });
                filterModels(false);
            }
        }

        // Teste de conexão (lista de equipamentos).
        var panel = document.getElementById('cnm-test-panel');
        if (!panel) { return; }

        function show(kind, nodes) {
            CNM.clear(panel);
            panel.className = 'cnm-panel cnm-test cnm-test--' + kind;
            nodes.forEach(function (n) { if (n) { panel.appendChild(n); } });
            panel.hidden = false;
            panel.scrollIntoView({ block: 'nearest' });
        }

        function fingerprintBox(label, value) {
            return el('p', null, [el('strong', { text: label + ' ' }), el('code', { 'class': 'cnm-fp', text: value })]);
        }

        function trustButton(id, r, label, confirmText) {
            return el('button', {
                type: 'button', 'class': 'button button-primary', text: label,
                onclick: function (e) {
                    if (confirmText && !window.confirm(confirmText)) { return; }
                    e.target.disabled = true;
                    CNM.post('devices/' + id + '/trust', { fingerprint: r.fingerprint }).then(function () {
                        return test(id);
                    }).catch(function (err) {
                        e.target.disabled = false;
                        show('error', [el('p', { text: err.message })]);
                    });
                }
            });
        }

        function render(id, r) {
            switch (r.status) {
                case 'ok': {
                    var info = r.info || {};
                    var rows = [];
                    ['model', 'version', 'hostname', 'uptime'].forEach(function (k) {
                        if (info[k]) { rows.push(el('li', null, [el('strong', { text: k + ': ' }), el('span', { text: String(info[k]) })])); }
                    });
                    show('ok', [
                        el('p', null, [el('strong', { text: T.testOk }), el('span', { text: ' — ' + (r.prompt || '') + (r.privileged ? ' (privileged)' : '') })]),
                        fingerprintBox('Fingerprint', r.fingerprint),
                        rows.length ? el('ul', { 'class': 'cnm-list' }, rows) : null
                    ]);
                    break;
                }
                case 'untrusted':
                    show('warn', [
                        el('p', { text: r.message || T.trustPrompt }),
                        fingerprintBox('Fingerprint', r.fingerprint),
                        el('p', { 'class': 'description', text: T.trustPrompt }),
                        trustButton(id, r, T.trust, null)
                    ]);
                    break;
                case 'host_key_mismatch':
                    show('error', [
                        el('p', null, [el('strong', { text: r.message })]),
                        fingerprintBox('Esperado:', r.expected),
                        fingerprintBox('Apresentado:', r.fingerprint),
                        el('p', { 'class': 'description', text: 'Se o equipamento foi substituído ou reinstalado, confirme o novo fingerprint por um canal seguro antes de confiar. Caso contrário, trate como possível interceptação (MITM).' }),
                        trustButton(id, r, 'Confiar na nova chave', 'A chave de host mudou. Só confie se você substituiu/reinstalou este equipamento e conferiu o novo fingerprint. Continuar?')
                    ]);
                    break;
                default:
                    show('error', [el('p', { text: r.message || r.status })]);
            }
        }

        function test(id) {
            show('info', [el('p', { text: T.testing })]);
            return CNM.post('devices/' + id + '/test').then(function (r) { render(id, r); }).catch(function (err) {
                show('error', [el('p', { text: err.message })]);
            });
        }

        Array.prototype.forEach.call(document.querySelectorAll('.cnm-device-action'), function (select) {
            select.addEventListener('change', function () {
                var option = select.options[select.selectedIndex];
                var action = select.value;
                if (action === 'navigate' && option && option.getAttribute('data-url')) {
                    window.location.href = option.getAttribute('data-url');
                } else if (action === 'test' && option) {
                    select.disabled = true;
                    test(option.getAttribute('data-id')).then(function () { select.disabled = false; select.selectedIndex = 0; });
                } else if (action === 'delete') {
                    var form = select.closest('tr').querySelector('.cnm-device-delete-form');
                    if (form && form.requestSubmit) { form.requestSubmit(); }
                    select.selectedIndex = 0;
                }
            });
        });
    });
})();
