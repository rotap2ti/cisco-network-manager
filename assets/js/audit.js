(function ($, CNM) {
    'use strict';

    CNM.ready(function () {
        var root = document.getElementById('cnm-audit-live');
        var table = $('#cnm-audit-table');
        if (!root || !table.length || !$.fn.bootstrapTable) return;

        table.bootstrapTable();
        var rows = table.bootstrapTable('getData');
        var afterId = rows.reduce(function (max, row) { return Math.max(max, parseInt(row.id, 10) || 0); }, 0);
        root.setAttribute('data-after-id', String(afterId));

        var form = document.getElementById('cnm-audit-date-filters');
        Array.prototype.forEach.call(form.querySelectorAll('input[type="date"]'), function (input) {
            input.addEventListener('change', function () { form.submit(); });
        });

        function normalize(event) {
            var equipment = event.router_id ? '#' + event.router_id + ' · ' + (event.router_hostname || '') + ' · ' + (event.router_ip || '') + ' · ' + (event.router_vendor || '') : '—';
            var created = String(event.created_at || '').replace(' ', 'T') + 'Z';
            var parsedDate = new Date(created);
            return {
                id: event.id,
                created_at: isNaN(parsedDate.getTime()) ? event.created_at : parsedDate.toLocaleString(),
                user_name: event.user_name || ('#' + event.user_id),
                equipment: equipment,
                protocol: String(event.protocol || '').toUpperCase(),
                session_id: event.session_id || '—',
                event_type: event.event_type,
                category: event.category || '—',
                command: event.command,
                status: event.status + ' / ' + event.severity,
                result: event.error_message || event.result_summary || '',
                execution_time: event.execution_time === null ? '—' : event.execution_time,
                client_ip: event.client_ip || '',
                chain_hash: event.chain_hash || ''
            };
        }

        function poll() {
            var query = { after_id: afterId };
            var from = document.getElementById('cnm-audit-from').value;
            var to = document.getElementById('cnm-audit-to').value;
            if (from) query.from = from;
            if (to) query.to = to;
            CNM.get('audit/commands', query).then(function (data) {
                var incoming = (data && Array.isArray(data.rows)) ? data.rows : [];
                if (!incoming.length) return;
                var normalized = incoming.map(normalize);
                afterId = normalized.reduce(function (max, row) { return Math.max(max, parseInt(row.id, 10) || 0); }, afterId);
                root.setAttribute('data-after-id', String(afterId));
                table.bootstrapTable('prepend', normalized.reverse());
                var status = document.getElementById('cnm-audit-refresh-status');
                if (status) status.textContent = 'Atualizado às ' + new Date().toLocaleTimeString();
            }).catch(function () {
                var status = document.getElementById('cnm-audit-refresh-status');
                if (status) status.textContent = 'Falha na atualização; nova tentativa em 5 segundos.';
            }).then(function () { window.setTimeout(poll, 5000); });
        }

        window.setTimeout(poll, 5000);
    });
})(window.jQuery, window.CNM);
