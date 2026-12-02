(function ($, CNM) {
    'use strict';

    CNM.ready(function () {
        var root = document.getElementById('cnm-audit-live');
        var table = $('#cnm-audit-table');
        if (!root || !table.length || !$.fn.DataTable) return;

        var dataTable = table.DataTable({
            pageLength: 25,
            lengthMenu: [10, 25, 50, 100],
            order: [[0, 'desc']],
            language: { search: 'Buscar:', lengthMenu: 'Exibir _MENU_ registros', info: '_START_ a _END_ de _TOTAL_ registros', infoEmpty: 'Nenhum registro', zeroRecords: 'Nenhum registro encontrado', paginate: { first: 'Primeira', last: 'Última', next: 'Próxima', previous: 'Anterior' } },
            columnDefs: [{ targets: 13, visible: false }]
        });
        var initial = dataTable.rows().data().toArray();
        var afterId = initial.reduce(function (max, row) { return Math.max(max, parseInt(row[0], 10) || 0); }, 0);
        root.setAttribute('data-after-id', String(afterId));

        document.getElementById('cnm-audit-csv').addEventListener('click', function () {
            var visible = dataTable.columns(':visible').indexes().toArray();
            var headers = visible.map(function (index) { return table.find('thead th').eq(index).text().trim(); });
            var rows = dataTable.rows({ search: 'applied' }).data().toArray();
            var csv = [headers].concat(rows.map(function (row) { return visible.map(function (index) { return row[index]; }); }))
                .map(function (row) { return row.map(function (value) { return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"'; }).join(';'); }).join('\r\n');
            var selected = document.getElementById('cnm-audit-user');
            var userName = selected.value === '0' ? 'interna' : selected.options[selected.selectedIndex].text;
            var fileName = 'auditoria_' + userName.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '');
            var blob = new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' });
            var link = document.createElement('a');
            link.href = URL.createObjectURL(blob); link.download = fileName + '.csv'; link.click();
            URL.revokeObjectURL(link.href);
        });

        function normalize(event) {
            var equipment = event.router_id ? '#' + event.router_id + ' · ' + (event.router_hostname || '') + ' · ' + (event.router_ip || '') + ' · ' + (event.router_vendor || '') : '—';
            var created = String(event.created_at || '').replace(' ', 'T') + 'Z';
            var parsedDate = new Date(created);
            return [event.id, isNaN(parsedDate.getTime()) ? event.created_at : parsedDate.toLocaleString(), event.user_name || (parseInt(event.user_id, 10) ? '#' + event.user_id : 'Sistema (automático)'), equipment, String(event.protocol || '').toUpperCase(), event.session_id || '—', event.event_type, event.category || '—', event.command, event.status + ' / ' + event.severity, event.error_message || event.result_summary || '', event.execution_time === null ? '—' : event.execution_time, event.client_ip || '', event.chain_hash || ''];
        }

        function poll() {
            var query = { after_id: afterId };
            var from = document.getElementById('cnm-audit-from').value;
            var to = document.getElementById('cnm-audit-to').value;
            var userId = document.getElementById('cnm-audit-user').value;
            if (from) query.from = from;
            if (to) query.to = to;
            if (userId && userId !== '0') query.user_id = userId;
            CNM.get('audit/commands', query).then(function (data) {
                var incoming = data && Array.isArray(data.rows) ? data.rows : [];
                incoming.forEach(function (event) { dataTable.row.add(normalize(event)); afterId = Math.max(afterId, parseInt(event.id, 10) || 0); });
                if (incoming.length) dataTable.draw(false);
                root.setAttribute('data-after-id', String(afterId));
            }).catch(function () {}).then(function () { window.setTimeout(poll, 5000); });
        }

        window.setTimeout(poll, 5000);
    });
})(window.jQuery, window.CNM);
