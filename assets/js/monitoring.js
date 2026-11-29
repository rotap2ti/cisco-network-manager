/**
 * Cisco Network Manager — monitoramento: séries de CPU/memória por equipamento.
 * Valores que o equipamento não fornece chegam como null e aparecem como lacunas ("—").
 */
(function () {
    'use strict';

    var CNM = window.CNM;
    if (!CNM || !window.Chart) { return; }
    var el = CNM.el, T = CNM.i18n;

    CNM.ready(function () {
        var root = document.getElementById('cnm-monitoring');
        if (!root) { return; }
        var select = document.getElementById('cnm-mon-device');
        var range = document.getElementById('cnm-mon-range');
        var collect = document.getElementById('cnm-mon-collect');
        var statusBox = document.getElementById('cnm-mon-status');
        var tbody = root.querySelector('#cnm-mon-table tbody');
        var charts = {};
        var token = 0;

        function draw(id, label, color, points, key) {
            var canvas = document.getElementById(id);
            var config = {
                type: 'line',
                data: {
                    labels: points.map(function (p) { return CNM.fmtDate(p.t); }),
                    datasets: [{ label: label, data: points.map(function (p) { return p[key]; }), borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: points.length > 80 ? 0 : 2, spanGaps: false, tension: 0.2 }]
                },
                options: {
                    responsive: true, maintainAspectRatio: false, animation: false,
                    scales: { y: { min: 0, max: 100 }, x: { ticks: { maxTicksLimit: 8 } } },
                    plugins: { legend: { display: false } }
                }
            };
            if (charts[id]) {
                charts[id].data = config.data;
                charts[id].update();
            } else {
                charts[id] = new window.Chart(canvas, config);
            }
        }

        function render(r) {
            var points = r.points || [];
            draw('cnm-chart-cpu', T.cpu, '#2271b1', points, 'cpu');
            draw('cnm-chart-mem', T.memory, '#bf8700', points, 'memory');

            CNM.clear(tbody);
            points.slice(-30).reverse().forEach(function (p) {
                var itf = p.interfaces;
                var summary = itf ? [itf.up, itf.down, itf.admin_down].map(function (v) { return v === undefined ? '—' : v; }).join(' / ') : '—';
                tbody.appendChild(el('tr', null, [
                    el('td', { text: CNM.fmtDate(p.t) }), el('td', { text: CNM.fmtNum(p.cpu, '%') }), el('td', { text: CNM.fmtNum(p.memory, '%') }),
                    el('td', { text: CNM.fmtUptime(p.uptime) }), el('td', { text: summary })
                ]));
            });
            if (!tbody.firstChild) { tbody.appendChild(el('tr', null, [el('td', { colspan: '5', text: T.noData })])); }
            statusBox.textContent = points.length ? '' : T.noData;
        }

        function load() {
            var id = parseInt(select.value, 10);
            if (!id) { statusBox.textContent = T.selectDevice; return; }
            var mine = ++token;
            statusBox.textContent = T.loading;
            CNM.get('monitoring/' + id, { range: range.value }).then(function (r) {
                if (mine === token) { render(r); }
            }).catch(function (err) {
                if (mine === token) { statusBox.textContent = err.message; }
            });
        }

        select.addEventListener('change', load);
        range.addEventListener('change', load);
        if (collect) {
            collect.addEventListener('click', function () {
                var id = parseInt(select.value, 10);
                if (!id) { statusBox.textContent = T.selectDevice; return; }
                collect.disabled = true;
                statusBox.textContent = T.loading;
                CNM.post('monitoring/' + id + '/collect').then(function () { load(); }).catch(function (err) {
                    statusBox.textContent = err.message;
                }).then(function () { collect.disabled = false; });
            });
        }
        if (select.value) { load(); } else { statusBox.textContent = T.selectDevice; }
    });
})();
