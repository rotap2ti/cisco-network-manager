/**
 * Cisco Network Manager — painel (totais, alertas, gráficos, últimas operações).
 */
(function () {
    'use strict';

    var CNM = window.CNM;
    if (!CNM || !window.Chart) { return; }
    var el = CNM.el, T = CNM.i18n;

    var COLOR = { ok: '#1a7f37', err: '#cf222e', unk: '#8c8f94', cpu: '#2271b1', mem: '#bf8700' };

    CNM.ready(function () {
        var root = document.getElementById('cnm-dashboard');
        if (!root) { return; }
        var charts = {};

        function chart(id, config) {
            var canvas = document.getElementById(id);
            if (!canvas) { return; }
            if (charts[id]) {
                charts[id].data = config.data;
                charts[id].update();
                return;
            }
            config.options = config.options || {};
            config.options.responsive = true;
            config.options.maintainAspectRatio = false;
            config.options.animation = false;
            charts[id] = new window.Chart(canvas, config);
        }

        function card(label, value, kind) {
            return el('div', { 'class': 'cnm-card cnm-card--' + kind, role: 'listitem' }, [
                el('div', { 'class': 'cnm-card__value', text: String(value) }),
                el('div', { 'class': 'cnm-card__label', text: label })
            ]);
        }

        function pill(online) {
            if (online === null) { return el('span', { 'class': 'cnm-pill cnm-pill--off', text: T.unknown }); }
            return el('span', { 'class': 'cnm-pill cnm-pill--' + (online ? 'ok' : 'err'), text: online ? T.online : T.offline });
        }

        function feed(id, rows, formatter) {
            var ul = document.getElementById(id);
            if (!ul) { return; }
            CNM.clear(ul);
            if (!rows || !rows.length) { ul.appendChild(el('li', { 'class': 'description', text: T.noData })); return; }
            rows.forEach(function (r) { ul.appendChild(formatter(r)); });
        }

        function logItem(r) {
            var who = [r.user, r.router].filter(Boolean).join(' → ');
            return el('li', null, [
                el('span', { 'class': 'cnm-feed__time', text: CNM.fmtDate(r.time) }),
                el('span', { 'class': 'cnm-feed__op', text: r.operation }),
                who ? el('span', { text: ' ' + who }) : null,
                r.command ? el('code', { text: ' ' + r.command }) : null,
                r.summary ? el('span', { 'class': 'description', text: ' — ' + r.summary }) : null
            ]);
        }

        function render(d) {
            var s = d.stats || {};
            var cards = document.getElementById('cnm-cards');
            CNM.clear(cards);
            [
                [T.cardTotal || 'Total', s.total || 0, 'info'], [T.cardActive || 'Ativos', s.active || 0, 'info'],
                [T.online, s.online || 0, 'ok'], [T.offline, s.offline || 0, 'err'], [T.unknown, s.unknown || 0, 'off'],
                [T.cardSessions || 'Sessões ativas', s.sessions || 0, 'info']
            ].forEach(function (c) { cards.appendChild(card(c[0], c[1], c[2])); });

            // alertas
            var alerts = document.getElementById('cnm-alerts');
            CNM.clear(alerts);
            if (!d.alerts || !d.alerts.length) {
                alerts.appendChild(el('li', { 'class': 'description', text: T.noData }));
            } else {
                d.alerts.forEach(function (a) {
                    alerts.appendChild(el('li', { 'class': 'cnm-alert cnm-alert--' + a.level }, [
                        el('strong', { text: a.router + ': ' }), el('span', { text: a.message }),
                        a.since ? el('span', { 'class': 'description', text: ' (' + CNM.fmtDate(a.since) + ')' }) : null
                    ]));
                });
            }

            // gráficos
            chart('cnm-chart-status', {
                type: 'doughnut',
                data: { labels: [T.online, T.offline, T.unknown], datasets: [{ data: [s.online || 0, s.offline || 0, s.unknown || 0], backgroundColor: [COLOR.ok, COLOR.err, COLOR.unk] }] },
                options: { plugins: { legend: { position: 'bottom' } } }
            });
            var days = Object.keys(d.ops_per_day || {});
            chart('cnm-chart-ops', {
                type: 'bar',
                data: { labels: days, datasets: [{ label: T.opsPerDay, data: days.map(function (k) { return d.ops_per_day[k]; }), backgroundColor: COLOR.cpu }] },
                options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
            });
            var logStatuses = d.log_status_counts || [];
            var statusColors = ['#1a7f37', '#cf222e', '#bf8700', '#2271b1', '#8250df', '#8c8f94', '#0550ae', '#bc4c00'];
            chart('cnm-chart-log-status', {
                type: 'doughnut',
                data: { labels: logStatuses.map(function (x) { return x.status; }), datasets: [{ data: logStatuses.map(function (x) { return Number(x.total); }), backgroundColor: logStatuses.map(function (_, i) { return statusColors[i % statusColors.length]; }) }] },
                options: { plugins: { legend: { display: false } } }
            });
            var statusList = document.getElementById('cnm-log-status-list');
            if (statusList) {
                CNM.clear(statusList);
                var logsUrl = (window.CNM_CONFIG.pages || {}).logs || '';
                logStatuses.forEach(function (x) {
                    var link = el('a', { href: logsUrl + '&status=' + encodeURIComponent(x.status), text: x.status });
                    statusList.appendChild(el('li', null, [link, el('strong', { text: String(x.total) })]));
                });
                if (!statusList.firstChild) { statusList.appendChild(el('li', { 'class': 'description', text: T.noData })); }
            }
            var devs = (d.devices || []).filter(function (x) { return x.cpu !== null || x.memory !== null; });
            chart('cnm-chart-resources', {
                type: 'bar',
                data: {
                    labels: devs.map(function (x) { return x.name; }),
                    datasets: [
                        { label: T.cpu, data: devs.map(function (x) { return x.cpu; }), backgroundColor: COLOR.cpu },
                        { label: T.memory, data: devs.map(function (x) { return x.memory; }), backgroundColor: COLOR.mem }
                    ]
                },
                options: { scales: { y: { beginAtZero: true, max: 100 } }, plugins: { legend: { position: 'bottom' } } }
            });

            // tabela de equipamentos
            var tbody = root.querySelector('#cnm-devices-table tbody');
            CNM.clear(tbody);
            (d.devices || []).forEach(function (x) {
                tbody.appendChild(el('tr', null, [
                    el('td', null, [el('strong', { text: x.name })]),
                    el('td', null, [el('code', { text: x.ip })]),
                    el('td', null, [pill(x.online), x.trusted ? null : el('span', { 'class': 'cnm-pill cnm-pill--warn', text: T.untrusted })]),
                    el('td', { text: CNM.fmtNum(x.cpu, '%') }),
                    el('td', { text: CNM.fmtNum(x.memory, '%') }),
                    el('td', { text: x.last_check_at ? CNM.fmtDate(x.last_check_at.replace(' ', 'T') + 'Z') : '—' })
                ]));
            });
            if (!tbody.firstChild) {
                tbody.appendChild(el('tr', null, [el('td', { colspan: '6', text: T.noData })]));
            }

            feed('cnm-last-connections', d.connections, logItem);
            feed('cnm-last-operations', d.operations, logItem);
            feed('cnm-auth-failures', d.auth_failures, logItem);
        }

        function load() {
            CNM.get('dashboard').then(render).catch(function (err) {
                var alerts = document.getElementById('cnm-alerts');
                if (alerts) { CNM.clear(alerts); alerts.appendChild(el('li', { 'class': 'cnm-alert cnm-alert--error', text: err.message })); }
            }).then(function () { root.setAttribute('aria-busy', 'false'); });
        }

        load();
        setInterval(function () { if (!document.hidden) { load(); } }, 30000);
    });
})();
