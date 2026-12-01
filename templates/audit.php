<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\CommandAuditRepository;
use CiscoNM\Services\Logger;

Logger::log('logs.audit_view', ['status' => 'ok', 'result_summary' => 'consulta da trilha de comandos']);
$date = static function ($key) {
    $value = isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
};
$filters = ['from' => $date('from'), 'to' => $date('to')];
$result = CommandAuditRepository::query($filters, 1, 5000);
$exportArgs = array_filter($filters, static function ($value) { return $value !== ''; });
$exportArgs['action'] = 'cnm_audit_export';
?>
<div id="cnm-audit-live" data-after-id="0">
    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" id="cnm-audit-date-filters" class="row g-2 align-items-end cnm-audit-filters">
        <input type="hidden" name="page" value="cnm-audit">
        <div class="col-auto"><label class="form-label" for="cnm-audit-from"><?php esc_html_e('De', 'cisco-network-manager'); ?></label><input class="form-control" type="date" id="cnm-audit-from" name="from" value="<?php echo esc_attr($filters['from']); ?>"></div>
        <div class="col-auto"><label class="form-label" for="cnm-audit-to"><?php esc_html_e('Até', 'cisco-network-manager'); ?></label><input class="form-control" type="date" id="cnm-audit-to" name="to" value="<?php echo esc_attr($filters['to']); ?>"></div>
        <div class="col-auto"><span id="cnm-audit-refresh-status" class="text-muted" role="status" aria-live="polite"><?php esc_html_e('Atualização automática a cada 5 segundos', 'cisco-network-manager'); ?></span></div>
    </form>

    <div class="cnm-audit-export-buttons">
        <?php foreach (['csv' => 'CSV', 'pdf' => 'PDF'] as $format => $label) : $url = wp_nonce_url(add_query_arg(array_merge($exportArgs, ['format' => $format]), admin_url('admin-post.php')), 'cnm_audit_export'); ?>
            <a class="button cnm-audit-export" data-format="<?php echo esc_attr($format); ?>" href="<?php echo esc_url($url); ?>"><?php echo esc_html(sprintf(__('Exportar %s', 'cisco-network-manager'), $label)); ?></a>
        <?php endforeach; ?>
        <span class="description"><?php echo CommandAuditRepository::verifyChain() ? esc_html__('Integridade verificada na cadeia recente (até 5.000 comandos).', 'cisco-network-manager') : esc_html__('Falha na verificação de integridade da trilha.', 'cisco-network-manager'); ?></span>
    </div>
    <p class="description"><?php printf(esc_html__('%d registro(s) encontrados. A pesquisa da tabela procura em todos os campos apresentados.', 'cisco-network-manager'), (int) $result['total']); ?></p>

    <div class="table-responsive">
        <table id="cnm-audit-table" class="table table-striped table-hover table-sm" data-toggle="table" data-search="true" data-pagination="true" data-page-size="25" data-page-list="[10, 25, 50, 100]" data-show-columns="true" data-show-export="true" data-export-types="['csv']" data-export-data-type="all" data-sort-name="id" data-sort-order="desc" data-locale="pt-BR">
            <thead><tr>
                <th data-field="id" data-sortable="true" data-escape="true">ID</th>
                <th data-field="created_at" data-sortable="true" data-escape="true"><?php esc_html_e('Data/hora', 'cisco-network-manager'); ?></th>
                <th data-field="user_name" data-sortable="true" data-escape="true"><?php esc_html_e('Usuário', 'cisco-network-manager'); ?></th>
                <th data-field="equipment" data-escape="true"><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></th>
                <th data-field="protocol" data-escape="true"><?php esc_html_e('Protocolo', 'cisco-network-manager'); ?></th>
                <th data-field="session_id" data-sortable="true" data-escape="true"><?php esc_html_e('Sessão', 'cisco-network-manager'); ?></th>
                <th data-field="event_type" data-escape="true"><?php esc_html_e('Evento', 'cisco-network-manager'); ?></th>
                <th data-field="category" data-escape="true"><?php esc_html_e('Categoria', 'cisco-network-manager'); ?></th>
                <th data-field="command" data-escape="true"><?php esc_html_e('Comando', 'cisco-network-manager'); ?></th>
                <th data-field="status" data-escape="true"><?php esc_html_e('Status / criticidade', 'cisco-network-manager'); ?></th>
                <th data-field="result" data-escape="true"><?php esc_html_e('Resultado/erro', 'cisco-network-manager'); ?></th>
                <th data-field="execution_time" data-escape="true"><?php esc_html_e('Duração (ms)', 'cisco-network-manager'); ?></th>
                <th data-field="client_ip" data-escape="true">IP</th>
                <th data-field="chain_hash" data-visible="false" data-escape="true">Hash</th>
            </tr></thead>
            <tbody>
            <?php foreach ($result['rows'] as $event) :
                $equipment = '#' . (int) $event['router_id'] . ' · ' . $event['router_hostname'] . ' · ' . $event['router_ip'] . ' · ' . $event['router_vendor'];
                $resultText = $event['error_message'] ?: $event['result_summary'];
                ?>
                <tr>
                    <td><?php echo esc_html((int) $event['id']); ?></td>
                    <td><?php echo esc_html(View::localTime($event['created_at'])); ?></td>
                    <td><?php echo esc_html($event['user_name'] ?: ('#' . (int) $event['user_id'])); ?></td>
                    <td><?php echo esc_html($equipment); ?></td>
                    <td><?php echo esc_html(strtoupper($event['protocol'])); ?></td>
                    <td><?php echo $event['session_id'] ? esc_html((int) $event['session_id']) : '—'; ?></td>
                    <td><?php echo esc_html($event['event_type']); ?></td>
                    <td><?php echo esc_html($event['category'] ?: '—'); ?></td>
                    <td><?php echo esc_html($event['command']); ?></td>
                    <td><?php echo esc_html($event['status'] . ' / ' . $event['severity']); ?></td>
                    <td><?php echo esc_html($resultText); ?></td>
                    <td><?php echo $event['execution_time'] === null ? '—' : esc_html((int) $event['execution_time']); ?></td>
                    <td><?php echo esc_html($event['client_ip']); ?></td>
                    <td><?php echo esc_html($event['chain_hash']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
