<?php
defined('ABSPATH') || exit;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Services\QueryService;

$preselect = isset($_GET['device']) ? absint($_GET['device']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
$devices   = RouterRepository::all('active');
?>
<div id="cnm-tools" class="cnm-tools">
    <div class="cnm-toolbar">
        <select id="cnm-tools-device" class="form-select" aria-label="<?php esc_attr_e('Equipamento', 'cisco-network-manager'); ?>">
            <option value="" data-device-type=""><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></option>
            <?php foreach ($devices as $r) :
                $trusted = $r['host_fingerprint'] !== '';
                ?>
                <option value="<?php echo esc_attr((int) $r['id']); ?>" data-device-type="<?php echo esc_attr($r['device_type']); ?>" <?php disabled(!$trusted); ?> <?php selected($preselect, (int) $r['id']); ?>>
                    <?php echo esc_html($r['name'] . ' (' . $r['ip_address'] . ')' . ($trusted ? '' : ' — ' . __('chave de host não confiada', 'cisco-network-manager'))); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="cnm-kinds" role="tablist" aria-label="<?php esc_attr_e('Consultas', 'cisco-network-manager'); ?>">
        <?php foreach (QueryService::kinds() as $kind => $def) : ?>
            <?php if (!current_user_can($def['cap'])) { continue; } ?>
            <button type="button" class="button cnm-kind" role="tab" data-kind="<?php echo esc_attr($kind); ?>" data-device-types="<?php echo esc_attr(implode(',', $def['device_types'] ?? [])); ?>"><?php echo esc_html($def['label']); ?></button>
        <?php endforeach; ?>
    </div>

    <p class="description"><?php esc_html_e('Cada consulta abre uma conexão SSH curta e executa comandos fixos de leitura. O texto exibido é a saída real do equipamento; as tabelas são apenas uma leitura dessa saída.', 'cisco-network-manager'); ?></p>

    <div id="cnm-tools-status" class="cnm-tools-status" role="status" aria-live="polite"></div>
    <div id="cnm-tools-result" class="cnm-tools-result"></div>
</div>
