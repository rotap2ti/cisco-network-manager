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
$filters = ['from' => $date('from'), 'to' => $date('to'), 'user_id' => isset($_GET['user_id']) ? absint($_GET['user_id']) : 0]; // phpcs:ignore WordPress.Security.NonceVerification
$result = CommandAuditRepository::query($filters, 1, 5000);
$users = get_users(['fields' => ['ID', 'display_name'], 'orderby' => 'display_name', 'number' => 300]);
$exportArgs = array_filter($filters, static function ($value) { return $value !== ''; });
$exportArgs['action'] = 'cnm_audit_export';
?>
<div id="cnm-audit-live" data-after-id="0">
    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" id="cnm-audit-date-filters" class="cnm-audit-filters">
        <input type="hidden" name="page" value="cnm-audit">
        <div class="cnm-audit-date-field"><label for="cnm-audit-from"><?php esc_html_e('De', 'cisco-network-manager'); ?></label><input type="date" id="cnm-audit-from" name="from" value="<?php echo esc_attr($filters['from']); ?>"></div>
        <div class="cnm-audit-date-field"><label for="cnm-audit-to"><?php esc_html_e('Até', 'cisco-network-manager'); ?></label><input type="date" id="cnm-audit-to" name="to" value="<?php echo esc_attr($filters['to']); ?>"></div>
        <div class="cnm-audit-date-field"><label for="cnm-audit-user"><?php esc_html_e('Usuário', 'cisco-network-manager'); ?></label><select id="cnm-audit-user" name="user_id"><option value="0"><?php esc_html_e('Todos os usuários', 'cisco-network-manager'); ?></option><?php foreach ($users as $user) : ?><option value="<?php echo esc_attr((int) $user->ID); ?>" <?php selected($filters['user_id'], (int) $user->ID); ?>><?php echo esc_html($user->display_name); ?></option><?php endforeach; ?></select></div>
        <button type="submit" class="button button-secondary"><?php esc_html_e('Pesquisar', 'cisco-network-manager'); ?></button>
        <?php $url = wp_nonce_url(add_query_arg(array_merge($exportArgs, ['format' => 'pdf']), admin_url('admin-post.php')), 'cnm_audit_export'); ?>
        <button type="button" class="button button-secondary" id="cnm-audit-csv"><?php esc_html_e('Exportar CSV', 'cisco-network-manager'); ?></button>
        <a class="button button-primary cnm-audit-export" data-format="pdf" href="<?php echo esc_url($url); ?>"><?php esc_html_e('Exportar PDF', 'cisco-network-manager'); ?></a>
    </form>

    <div class="table-responsive">
        <table id="cnm-audit-table" class="table table-striped table-hover table-sm" data-toggle="table" data-search="true" data-pagination="true" data-page-size="25" data-page-list="[10, 25, 50, 100]" data-show-columns="true" data-sort-name="id" data-sort-order="desc" data-locale="pt-BR">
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
                    <td><?php echo esc_html($event['user_name'] ?: ((int) $event['user_id'] ? '#' . (int) $event['user_id'] : __('Sistema (automático)', 'cisco-network-manager'))); ?></td>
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
