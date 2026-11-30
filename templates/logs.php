<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\LogRepository;
use CiscoNM\Database\RouterRepository;

$ops = [
    'session.open', 'session.close', 'session.denied', 'session.kill', 'terminal.command', 'terminal.input', 'query',
    'auth.failure', 'hostkey.mismatch', 'hostkey.trust', 'device.create', 'device.update', 'device.delete', 'device.test', 'settings.update',
];
$statuses = ['ok', 'error', 'failed', 'blocked', 'denied'];

// phpcs:disable WordPress.Security.NonceVerification -- filtros de leitura (GET)
$get = static function ($key) {
    return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
};
$date = static function ($value) {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
};
$filters = [
    'router_id' => absint($get('router_id')),
    'user_id'   => absint($get('user_id')),
    'operation' => in_array($get('operation'), $ops, true) ? $get('operation') : '',
    'status'    => preg_match('/^[a-z][a-z0-9_-]{0,19}$/i', $get('status')) ? $get('status') : '',
    'from'      => $date($get('from')),
    'to'        => $date($get('to')),
    'q'         => mb_substr($get('q'), 0, 100),
];
$paged = max(1, absint($get('paged')));
// phpcs:enable

$perPage = 50;
$result  = LogRepository::query($filters, $paged, $perPage);
$pages   = max(1, (int) ceil($result['total'] / $perPage));
$routers = RouterRepository::all();
$users   = get_users(['fields' => ['ID', 'display_name'], 'orderby' => 'display_name', 'number' => 300]);
?>
<form method="get" class="cnm-filters">
    <input type="hidden" name="page" value="cnm-logs">
    <label><span class="screen-reader-text"><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></span>
        <select name="router_id"><option value="0"><?php esc_html_e('Todos os equipamentos', 'cisco-network-manager'); ?></option>
            <?php foreach ($routers as $r) : ?><option value="<?php echo esc_attr((int) $r['id']); ?>" <?php selected($filters['router_id'], (int) $r['id']); ?>><?php echo esc_html($r['name']); ?></option><?php endforeach; ?>
        </select></label>
    <label><span class="screen-reader-text"><?php esc_html_e('Usuário', 'cisco-network-manager'); ?></span>
        <select name="user_id"><option value="0"><?php esc_html_e('Todos os usuários', 'cisco-network-manager'); ?></option>
            <?php foreach ($users as $u) : ?><option value="<?php echo esc_attr((int) $u->ID); ?>" <?php selected($filters['user_id'], (int) $u->ID); ?>><?php echo esc_html($u->display_name); ?></option><?php endforeach; ?>
        </select></label>
    <label><span class="screen-reader-text"><?php esc_html_e('Operação', 'cisco-network-manager'); ?></span>
        <select name="operation"><option value=""><?php esc_html_e('Todas as operações', 'cisco-network-manager'); ?></option>
            <?php foreach ($ops as $o) : ?><option value="<?php echo esc_attr($o); ?>" <?php selected($filters['operation'], $o); ?>><?php echo esc_html($o); ?></option><?php endforeach; ?>
        </select></label>
    <label><span class="screen-reader-text">Status</span>
        <select name="status"><option value=""><?php esc_html_e('Todos os status', 'cisco-network-manager'); ?></option>
            <?php foreach ($statuses as $st) : ?><option value="<?php echo esc_attr($st); ?>" <?php selected($filters['status'], $st); ?>><?php echo esc_html($st); ?></option><?php endforeach; ?>
        </select></label>
    <label><?php esc_html_e('De', 'cisco-network-manager'); ?> <input type="date" name="from" value="<?php echo esc_attr($filters['from']); ?>"></label>
    <label><?php esc_html_e('Até', 'cisco-network-manager'); ?> <input type="date" name="to" value="<?php echo esc_attr($filters['to']); ?>"></label>
    <label><span class="screen-reader-text"><?php esc_html_e('Buscar no comando', 'cisco-network-manager'); ?></span>
        <input type="search" name="q" value="<?php echo esc_attr($filters['q']); ?>" placeholder="<?php esc_attr_e('Buscar no comando', 'cisco-network-manager'); ?>"></label>
    <button type="submit" class="button"><?php esc_html_e('Filtrar', 'cisco-network-manager'); ?></button>
    <a class="button button-link" href="<?php echo esc_url(View::url('cnm-logs')); ?>"><?php esc_html_e('Limpar filtros', 'cisco-network-manager'); ?></a>
</form>

<p class="description"><?php printf(esc_html__('%d registro(s). Horários no fuso do site. Senhas e segredos são mascarados antes de qualquer gravação.', 'cisco-network-manager'), (int) $result['total']); ?></p>

<table class="widefat striped cnm-table cnm-logs">
    <thead><tr>
        <th><?php esc_html_e('Data/hora', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Usuário', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Operação', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Comando', 'cisco-network-manager'); ?></th>
        <th>Status</th>
        <th>ms</th>
        <th><?php esc_html_e('Resumo', 'cisco-network-manager'); ?></th>
        <th>IP</th>
    </tr></thead>
    <tbody>
    <?php if (!$result['rows']) : ?>
        <tr><td colspan="9"><?php esc_html_e('Nenhum registro.', 'cisco-network-manager'); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($result['rows'] as $l) : ?>
        <tr>
            <td><?php echo esc_html(View::localTime($l['created_at'])); ?></td>
            <td><?php echo esc_html($l['user_name'] !== null ? $l['user_name'] : ((int) $l['user_id'] > 0 ? '#' . (int) $l['user_id'] : '—')); ?></td>
            <td><?php echo esc_html($l['router_name'] !== null ? $l['router_name'] : ((int) $l['router_id'] > 0 ? '#' . (int) $l['router_id'] : '—')); ?></td>
            <td><code><?php echo esc_html($l['operation']); ?></code></td>
            <td><?php echo $l['command'] !== null && $l['command'] !== '' ? '<code>' . esc_html($l['command']) . '</code>' : '—'; ?></td>
            <td><span class="cnm-pill cnm-pill--<?php echo $l['status'] === 'ok' ? 'ok' : ($l['status'] === 'error' || $l['status'] === 'failed' ? 'err' : 'warn'); ?>"><?php echo esc_html($l['status']); ?></span></td>
            <td><?php echo $l['execution_time'] !== null ? esc_html((int) $l['execution_time']) : '—'; ?></td>
            <td><?php echo esc_html($l['result_summary']); ?></td>
            <td><code><?php echo esc_html($l['client_ip']); ?></code></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php if ($pages > 1) : ?>
    <div class="tablenav"><div class="tablenav-pages">
        <?php
        $query = array_filter($filters, static function ($v) { return $v !== '' && $v !== 0; });
        echo wp_kses_post(paginate_links([
            'base'      => add_query_arg(array_merge(['page' => 'cnm-logs'], $query, ['paged' => '%#%']), admin_url('admin.php')),
            'format'    => '',
            'current'   => $paged,
            'total'     => $pages,
            'prev_text' => '‹',
            'next_text' => '›',
        ]));
        ?>
    </div></div>
<?php endif; ?>
