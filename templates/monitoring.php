<?php
defined('ABSPATH') || exit;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\Settings;

$preselect = isset($_GET['device']) ? absint($_GET['device']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
$devices   = RouterRepository::all('active');
$canManage = current_user_can(C::MANAGE_DEVICES);
?>
<div id="cnm-monitoring" class="cnm-monitoring">
    <div class="cnm-toolbar">
        <label for="cnm-mon-device"><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></label>
        <select id="cnm-mon-device">
            <option value=""><?php esc_html_e('— selecione —', 'cisco-network-manager'); ?></option>
            <?php foreach ($devices as $r) : ?>
                <option value="<?php echo esc_attr((int) $r['id']); ?>" <?php selected($preselect, (int) $r['id']); ?>><?php echo esc_html($r['name'] . ' (' . $r['ip_address'] . ')'); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="cnm-mon-range"><?php esc_html_e('Período', 'cisco-network-manager'); ?></label>
        <select id="cnm-mon-range">
            <option value="1h">1 h</option>
            <option value="6h">6 h</option>
            <option value="24h" selected>24 h</option>
            <option value="7d">7 d</option>
            <option value="30d">30 d</option>
        </select>
        <?php if ($canManage) : ?>
            <button type="button" class="button" id="cnm-mon-collect"><?php esc_html_e('Coletar agora', 'cisco-network-manager'); ?></button>
        <?php endif; ?>
        <span id="cnm-mon-status" class="description" role="status" aria-live="polite"></span>
    </div>

    <div class="cnm-grid">
        <section class="cnm-panel" aria-labelledby="cnm-h-cpu">
            <h2 id="cnm-h-cpu"><?php esc_html_e('CPU (%)', 'cisco-network-manager'); ?></h2>
            <div class="cnm-chart-box"><canvas id="cnm-chart-cpu" role="img" aria-label="<?php esc_attr_e('Série de uso de CPU', 'cisco-network-manager'); ?>"></canvas></div>
        </section>
        <section class="cnm-panel" aria-labelledby="cnm-h-mem">
            <h2 id="cnm-h-mem"><?php esc_html_e('Memória (%)', 'cisco-network-manager'); ?></h2>
            <div class="cnm-chart-box"><canvas id="cnm-chart-mem" role="img" aria-label="<?php esc_attr_e('Série de uso de memória', 'cisco-network-manager'); ?>"></canvas></div>
        </section>
    </div>

    <section class="cnm-panel">
        <h2><?php esc_html_e('Últimas coletas', 'cisco-network-manager'); ?></h2>
        <table class="widefat striped cnm-table" id="cnm-mon-table">
            <thead><tr>
                <th><?php esc_html_e('Data/hora', 'cisco-network-manager'); ?></th><th>CPU</th><th><?php esc_html_e('Memória', 'cisco-network-manager'); ?></th>
                <th>Uptime</th><th><?php esc_html_e('Interfaces (up / down / admin down)', 'cisco-network-manager'); ?></th>
            </tr></thead>
            <tbody></tbody>
        </table>
        <p class="description">
            <?php
            printf(
                /* translators: %d: minutos */
                esc_html__('Coleta automática a cada %d min (WP-Cron). Valores que o modelo não fornece aparecem como "—": nem todos os equipamentos expõem os mesmos indicadores.', 'cisco-network-manager'),
                (int) Settings::get('monitor_interval')
            );
            ?>
        </p>
    </section>
</div>
