<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\RouterRepository;
use CiscoNM\Support\Capabilities as C;

$preselect = isset($_GET['device']) ? absint($_GET['device']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
$devices   = RouterRepository::all('active');
$perm      = \CiscoNM\Support\Capabilities::terminalPerms(get_current_user_id());
?>
<div class="cnm-terminal-page" id="cnm-terminal-page">
    <div class="cnm-toolbar" role="toolbar" aria-label="<?php esc_attr_e('Controles do terminal', 'cisco-network-manager'); ?>">
        <label for="cnm-device"><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></label>
        <select id="cnm-device">
            <option value=""><?php esc_html_e('— selecione —', 'cisco-network-manager'); ?></option>
            <?php foreach ($devices as $r) :
                $trusted = $r['host_fingerprint'] !== '';
                ?>
                <option value="<?php echo esc_attr((int) $r['id']); ?>" data-device-type="<?php echo esc_attr($r['device_type']); ?>" <?php disabled(!$trusted); ?> <?php selected($preselect, (int) $r['id']); ?>>
                    <?php echo esc_html($r['name'] . ' (' . $r['ip_address'] . ')' . ($trusted ? '' : ' — ' . __('chave de host não confiada', 'cisco-network-manager'))); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="button button-primary" id="cnm-connect"><?php esc_html_e('Conectar', 'cisco-network-manager'); ?></button>
        <button type="button" class="button" id="cnm-reconnect" disabled><?php esc_html_e('Reconectar', 'cisco-network-manager'); ?></button>
        <button type="button" class="button" id="cnm-disconnect" disabled><?php esc_html_e('Desconectar', 'cisco-network-manager'); ?></button>
        <button type="button" class="button" id="cnm-clear"><?php esc_html_e('Limpar', 'cisco-network-manager'); ?></button>
        <button type="button" class="button" id="cnm-ctrlc" disabled title="Ctrl+C">Ctrl+C</button>
        <span id="cnm-status" class="cnm-status cnm-status--off" role="status" aria-live="polite"><i aria-hidden="true"></i><span><?php esc_html_e('Desconectado', 'cisco-network-manager'); ?></span></span>
        <span id="cnm-device-id" class="cnm-device-id"></span>
    </div>

    <div class="cnm-term-layout">
        <div class="cnm-term-wrap">
            <div id="cnm-term" class="cnm-term" tabindex="0" role="application" aria-label="<?php esc_attr_e('Terminal SSH', 'cisco-network-manager'); ?>"></div>
        </div>
        <aside class="cnm-term-side" aria-label="<?php esc_attr_e('Favoritos e dicas', 'cisco-network-manager'); ?>">
            <h2><?php esc_html_e('Comandos favoritos', 'cisco-network-manager'); ?></h2>
            <ul id="cnm-favorites" class="cnm-fav-list"></ul>
            <p><a href="<?php echo esc_url(View::url('cnm-favorites')); ?>"><?php esc_html_e('Gerenciar favoritos', 'cisco-network-manager'); ?></a></p>

            <h2><?php esc_html_e('Atalhos', 'cisco-network-manager'); ?></h2>
            <ul class="cnm-hints">
                <li><kbd>Enter</kbd> <?php esc_html_e('envia a linha', 'cisco-network-manager'); ?></li>
                <li><kbd>?</kbd> <?php esc_html_e('ajuda do IOS (consulta o equipamento)', 'cisco-network-manager'); ?></li>
                <li><kbd>Tab</kbd> <?php esc_html_e('completa o comando (pelo equipamento)', 'cisco-network-manager'); ?></li>
                <li><kbd>↑</kbd> <kbd>↓</kbd> <?php esc_html_e('histórico de comandos', 'cisco-network-manager'); ?></li>
                <li><kbd>Ctrl+C</kbd> <?php esc_html_e('interrompe o comando em execução', 'cisco-network-manager'); ?></li>
                <li><kbd>Espaço</kbd> / <kbd>Enter</kbd> <?php esc_html_e('avançam o "--More--"; q sai', 'cisco-network-manager'); ?></li>
            </ul>

            <h2><?php esc_html_e('Seu nível', 'cisco-network-manager'); ?></h2>
            <p class="description">
                <?php
                echo esc_html(
                    $perm['admin'] ? __('Leitura, configuração e comandos administrativos.', 'cisco-network-manager')
                    : ($perm['config'] ? __('Leitura e configuração (sem comandos administrativos).', 'cisco-network-manager')
                    : __('Somente leitura (show, ping, traceroute, terminal).', 'cisco-network-manager'))
                );
                ?>
                <br><?php esc_html_e('A política do plugin é uma proteção adicional: a autorização definitiva deve existir no equipamento (privilégio/TACACS+/RADIUS).', 'cisco-network-manager'); ?>
            </p>
        </aside>
    </div>
</div>
