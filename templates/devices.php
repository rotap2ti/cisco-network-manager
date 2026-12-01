<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\RouterRepository;
use CiscoNM\Support\Capabilities as C;

$canManage = current_user_can(C::MANAGE_DEVICES);
$canTerm   = current_user_can(C::TERMINAL);
$view      = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification
$editId    = isset($_GET['id']) ? absint($_GET['id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification

if (in_array($view, ['add', 'edit'], true)) {
    if (!$canManage) {
        wp_die(esc_html__('Você não tem permissão para editar equipamentos.', 'cisco-network-manager'), 403);
    }
    $device = $view === 'edit' ? RouterRepository::find($editId) : null;
    if ($view === 'edit' && !$device) {
        echo '<div class="notice notice-error"><p>' . esc_html__('Equipamento não encontrado.', 'cisco-network-manager') . '</p></div>';
    } else {
        View::render('partials/device-form', ['device' => $device, 'draft' => View::takeForm('device')]);
        return;
    }
}

$devices = RouterRepository::all();
?>
<div class="cnm-devices-toolbar">
    <div class="cnm-device-search-wrap">
        <input type="search" id="cnm-device-search" class="form-control" autocomplete="off" aria-label="<?php esc_attr_e('Buscar equipamentos', 'cisco-network-manager'); ?>" placeholder="<?php esc_attr_e('Nome, IP, sistema ou chave de host', 'cisco-network-manager'); ?>">
        <span id="cnm-device-search-count" class="description" aria-live="polite"></span>
    </div>
    <?php if ($canManage) : ?>
        <a class="button button-primary" href="<?php echo esc_url(View::url('cnm-devices', ['view' => 'add'])); ?>"><?php esc_html_e('Adicionar equipamentos', 'cisco-network-manager'); ?></a>
    <?php endif; ?>
</div>

<div id="cnm-test-panel" class="cnm-panel" hidden role="status" aria-live="polite"></div>

<table class="widefat striped cnm-table">
    <thead><tr>
        <th><?php esc_html_e('Nome', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Endereço', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Sistema / modelo', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Estado', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Chave de host', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Conectividade', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Ações', 'cisco-network-manager'); ?></th>
    </tr></thead>
    <tbody>
    <?php if (!$devices) : ?>
        <tr class="cnm-device-empty"><td colspan="7"><?php esc_html_e('Nenhum equipamento cadastrado.', 'cisco-network-manager'); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($devices as $r) :
        $id      = (int) $r['id'];
        $trusted = $r['host_fingerprint'] !== '';
        ?>
        <tr class="cnm-device-row" data-search="<?php echo esc_attr(mb_strtolower(implode(' ', [$r['name'], $r['hostname'], $r['ip_address'], $r['operating_system'], $r['model'], $r['auth_type'], $r['host_fingerprint'], $r['host_fingerprint'] !== '' ? 'confiada' : 'pendente']))); ?>">
            <td><strong><?php echo esc_html($r['name']); ?></strong><?php if ($r['hostname'] !== '') : ?><br><span class="description"><?php echo esc_html($r['hostname']); ?></span><?php endif; ?></td>
            <td><code><?php echo esc_html($r['ip_address'] . ':' . (int) $r['port']); ?></code></td>
            <td><?php echo esc_html($r['operating_system'] . ($r['model'] !== '' ? ' / ' . $r['model'] : '')); ?><br><span class="description"><?php echo esc_html($r['device_type']); ?></span></td>
            <td><span class="cnm-pill cnm-pill--<?php echo $r['status'] === 'active' ? 'ok' : 'off'; ?>"><?php echo $r['status'] === 'active' ? esc_html__('Ativo', 'cisco-network-manager') : esc_html__('Inativo', 'cisco-network-manager'); ?></span></td>
            <td><?php if ($trusted) : ?>
                <span class="cnm-pill cnm-pill--ok"><?php esc_html_e('Confiada', 'cisco-network-manager'); ?></span>
                <br><code class="cnm-fp" title="<?php echo esc_attr($r['host_fingerprint']); ?>"><?php echo esc_html(substr(chunk_split($r['host_fingerprint'], 2, ':'), 0, -1)); ?></code>
            <?php else : ?>
                <span class="cnm-pill cnm-pill--warn"><?php esc_html_e('Pendente', 'cisco-network-manager'); ?></span>
            <?php endif; ?></td>
            <td><?php
                if ($r['last_check_ok'] === null) {
                    echo '<span class="cnm-pill cnm-pill--off">' . esc_html__('Sem verificação', 'cisco-network-manager') . '</span>';
                } else {
                    echo '<span class="cnm-pill cnm-pill--' . ((int) $r['last_check_ok'] === 1 ? 'ok' : 'err') . '">' . ((int) $r['last_check_ok'] === 1 ? esc_html__('Online', 'cisco-network-manager') : esc_html__('Offline', 'cisco-network-manager')) . '</span>';
                    echo '<br><span class="description">' . esc_html(View::localTime($r['last_check_at'])) . '</span>';
                }
            ?></td>
            <td class="cnm-actions">
                <select class="cnm-device-action" aria-label="<?php echo esc_attr(sprintf(__('Ações para %s', 'cisco-network-manager'), $r['name'])); ?>">
                    <option value=""><?php esc_html_e('— Ações —', 'cisco-network-manager'); ?></option>
                <?php if ($canManage) : ?>
                    <option value="test" data-id="<?php echo esc_attr($id); ?>"><?php esc_html_e('Testar conexão', 'cisco-network-manager'); ?></option>
                <?php endif; ?>
                <?php if ($canTerm && $trusted && $r['status'] === 'active') : ?>
                    <option value="navigate" data-url="<?php echo esc_url(View::url('cnm-terminal', ['device' => $id])); ?>"><?php esc_html_e('Abrir terminal', 'cisco-network-manager'); ?></option>
                <?php endif; ?>
                <?php if ($canManage) : ?>
                    <option value="navigate" data-url="<?php echo esc_url(View::url('cnm-devices', ['view' => 'edit', 'id' => $id])); ?>"><?php esc_html_e('Editar', 'cisco-network-manager'); ?></option>
                    <option value="delete"><?php esc_html_e('Excluir equipamento', 'cisco-network-manager'); ?></option>
                <?php endif; ?>
                    </select>
                <?php if ($canManage) : ?>
                    <form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-inline cnm-device-delete-form" data-confirm="<?php echo esc_attr__('Excluir este equipamento? As sessões abertas nele serão encerradas.', 'cisco-network-manager'); ?>" hidden>
                        <?php View::formFields('cnm_delete_device', 'cnm_delete_device_' . $id); ?>
                        <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if ($devices) : ?><tr class="cnm-device-no-results" hidden><td colspan="7"><?php esc_html_e('Nenhum equipamento corresponde à pesquisa.', 'cisco-network-manager'); ?></td></tr><?php endif; ?>
    </tbody>
</table>
<p class="description"><?php esc_html_e('A chave de host (fingerprint) precisa ser confiada uma vez, por confirmação explícita, antes que qualquer credencial seja enviada ao equipamento.', 'cisco-network-manager'); ?></p>
