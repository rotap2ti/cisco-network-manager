<?php
defined('ABSPATH') || exit;

use CiscoNM\Support\Capabilities as C;

$canLogs = current_user_can(C::VIEW_LOGS);
?>
<div id="cnm-dashboard" class="cnm-dashboard" aria-busy="true">
    <div id="cnm-cards" class="cnm-cards" role="list"></div>

    <div class="cnm-grid">
        <section class="cnm-panel" aria-labelledby="cnm-h-status">
            <h2 id="cnm-h-status"><?php esc_html_e('Equipamentos por estado', 'cisco-network-manager'); ?></h2>
            <div class="cnm-chart-box"><canvas id="cnm-chart-status" role="img" aria-label="<?php esc_attr_e('Gráfico de equipamentos por estado', 'cisco-network-manager'); ?>"></canvas></div>
        </section>
        <section class="cnm-panel" aria-labelledby="cnm-h-ops">
            <h2 id="cnm-h-ops"><?php esc_html_e('Comandos e consultas (7 dias)', 'cisco-network-manager'); ?></h2>
            <div class="cnm-chart-box"><canvas id="cnm-chart-ops" role="img" aria-label="<?php esc_attr_e('Gráfico de operações por dia', 'cisco-network-manager'); ?>"></canvas></div>
        </section>
        <section class="cnm-panel" aria-labelledby="cnm-h-alerts">
            <h2 id="cnm-h-alerts"><?php esc_html_e('Alertas de conectividade', 'cisco-network-manager'); ?></h2>
            <ul id="cnm-alerts" class="cnm-alerts"></ul>
        </section>
        <?php if ($canLogs) : ?>
        <section class="cnm-panel" aria-labelledby="cnm-h-log-status">
            <h2 id="cnm-h-log-status"><?php esc_html_e('Status registrados nos logs', 'cisco-network-manager'); ?></h2>
            <div class="cnm-log-status">
                <div class="cnm-chart-box"><canvas id="cnm-chart-log-status" role="img" aria-label="<?php esc_attr_e('Gráfico de rosca dos status registrados nos logs', 'cisco-network-manager'); ?>"></canvas></div>
                <ul id="cnm-log-status-list" class="cnm-status-list"></ul>
            </div>
        </section>
        <?php endif; ?>
        <section class="cnm-panel cnm-wide" aria-labelledby="cnm-h-res">
            <h2 id="cnm-h-res"><?php esc_html_e('CPU e memória (última coleta)', 'cisco-network-manager'); ?></h2>
            <div class="cnm-chart-box cnm-chart-box--tall"><canvas id="cnm-chart-resources" role="img" aria-label="<?php esc_attr_e('Gráfico de CPU e memória por equipamento', 'cisco-network-manager'); ?>"></canvas></div>
        </section>
    </div>

    <section class="cnm-panel" aria-labelledby="cnm-h-devices">
        <h2 id="cnm-h-devices"><?php esc_html_e('Equipamentos', 'cisco-network-manager'); ?></h2>
        <table class="widefat striped cnm-table" id="cnm-devices-table">
            <thead><tr>
                <th><?php esc_html_e('Nome', 'cisco-network-manager'); ?></th>
                <th><?php esc_html_e('IP', 'cisco-network-manager'); ?></th>
                <th><?php esc_html_e('Estado', 'cisco-network-manager'); ?></th>
                <th>CPU</th>
                <th><?php esc_html_e('Memória', 'cisco-network-manager'); ?></th>
                <th><?php esc_html_e('Última verificação', 'cisco-network-manager'); ?></th>
            </tr></thead>
            <tbody></tbody>
        </table>
    </section>

    <?php if ($canLogs) : ?>
    <div class="cnm-grid cnm-grid--3">
        <section class="cnm-panel" aria-labelledby="cnm-h-conn">
            <h2 id="cnm-h-conn"><?php esc_html_e('Últimas conexões', 'cisco-network-manager'); ?></h2>
            <ul id="cnm-last-connections" class="cnm-feed"></ul>
        </section>
        <section class="cnm-panel" aria-labelledby="cnm-h-op">
            <h2 id="cnm-h-op"><?php esc_html_e('Últimas operações', 'cisco-network-manager'); ?></h2>
            <ul id="cnm-last-operations" class="cnm-feed"></ul>
        </section>
        <section class="cnm-panel" aria-labelledby="cnm-h-fail">
            <h2 id="cnm-h-fail"><?php esc_html_e('Falhas de autenticação e chaves de host', 'cisco-network-manager'); ?></h2>
            <ul id="cnm-auth-failures" class="cnm-feed"></ul>
        </section>
    </div>
    <?php endif; ?>
</div>
