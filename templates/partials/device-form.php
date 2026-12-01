<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Services\DeviceService;

/** @var array|null $device  @var array $draft */
$isEdit = is_array($device);
$id     = $isEdit ? (int) $device['id'] : 0;
$val    = static function ($key, $default = '') use ($device, $draft) {
    if (isset($draft[$key])) {
        return (string) $draft[$key];
    }
    return $device && isset($device[$key]) && $device[$key] !== null ? (string) $device[$key] : $default;
};
$checked = static function ($key, $default) use ($device, $draft) {
    if ($draft) {
        return !empty($draft[$key]);
    }
    return $device ? !empty($device[$key]) : $default;
};
$hasPassword = $isEdit && !empty($device['password_encrypted']);
$hasKey      = $isEdit && !empty($device['private_key_encrypted']);
$hasEnable   = $isEdit && !empty($device['enable_password_encrypted']);
$authType    = $val('auth_type', 'password');
$modelCatalog = DeviceService::modelCatalog();
$selectedType = $val('device_type', 'router');
$knownCurrentModel = isset($modelCatalog[$selectedType][$val('model')]);
?>
<h2><?php echo $isEdit ? esc_html__('Editar equipamento', 'cisco-network-manager') : esc_html__('Novo equipamento', 'cisco-network-manager'); ?></h2>

<form method="post" action="<?php echo esc_url(View::postUrl()); ?>" autocomplete="off" class="cnm-form" id="cnm-device-form">
    <?php View::formFields('cnm_save_device'); ?>
    <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">

    <table class="form-table cnm-device-form-grid" role="presentation">
        <tr><th scope="row"><label class="visually-hidden" for="cnm-name"><?php esc_html_e('Nome do equipamento', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-name" name="name" class="form-control" maxlength="100" required aria-label="<?php esc_attr_e('Nome do equipamento', 'cisco-network-manager'); ?>" placeholder="<?php esc_attr_e('Nome do equipamento *', 'cisco-network-manager'); ?>" value="<?php echo esc_attr($val('name')); ?>"></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-hostname">Hostname</label></th>
            <td><input type="text" id="cnm-hostname" name="hostname" class="form-control" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" aria-label="Hostname" placeholder="Hostname (opcional)" value="<?php echo esc_attr($val('hostname')); ?>">
                <p class="description"><?php esc_html_e('Informativo. A conexão usa sempre o endereço IP cadastrado.', 'cisco-network-manager'); ?></p></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-ip"><?php esc_html_e('Endereço IP', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-ip" name="ip_address" class="form-control" maxlength="191" required aria-label="<?php esc_attr_e('Endereço IP', 'cisco-network-manager'); ?>" placeholder="<?php esc_attr_e('Endereço IP ou hostname *', 'cisco-network-manager'); ?>" value="<?php echo esc_attr($val('ip_address')); ?>">
                <p class="description"><?php esc_html_e('Informe IP ou hostname com ou sem http:// ou https://. Uma porta escrita no endereço prevalece sobre Porta SSH. Alterar o destino invalida a chave de host confiada.', 'cisco-network-manager'); ?></p></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-port"><?php esc_html_e('Porta SSH', 'cisco-network-manager'); ?></label></th>
            <td><input type="number" id="cnm-port" name="port" min="1" max="65535" class="form-control" aria-label="<?php esc_attr_e('Porta SSH', 'cisco-network-manager'); ?>" placeholder="Porta SSH" value="<?php echo esc_attr($val('port', '22')); ?>"></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-type"><?php esc_html_e('Tipo do equipamento', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-type" name="device_type" class="form-select" aria-label="<?php esc_attr_e('Tipo do equipamento', 'cisco-network-manager'); ?>">
                <?php foreach (DeviceService::TYPE_LABELS as $k => $label) : ?>
                    <option value="<?php echo esc_attr($k); ?>" <?php selected($val('device_type', 'router'), $k); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-os"><?php esc_html_e('Sistema operacional', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-os" name="operating_system" class="form-select" aria-label="<?php esc_attr_e('Sistema operacional', 'cisco-network-manager'); ?>">
                <?php foreach (DeviceService::OS_LIST as $os) : ?>
                    <option value="<?php echo esc_attr($os); ?>" <?php selected($val('operating_system', 'IOS'), $os); ?>><?php echo esc_html($os); ?></option>
                <?php endforeach; ?>
            </select> <span class="description">Vendor: Cisco</span></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-model"><?php esc_html_e('Modelo', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-model" name="model" class="form-select" aria-label="<?php esc_attr_e('Modelo', 'cisco-network-manager'); ?>">
                <option value="" data-device-type="all"><?php esc_html_e('Selecione o modelo', 'cisco-network-manager'); ?></option>
                <?php if ($val('model') !== '' && !$knownCurrentModel) : ?><option value="<?php echo esc_attr($val('model')); ?>" data-device-type="<?php echo esc_attr($selectedType); ?>" selected><?php echo esc_html($val('model') . ' (' . __('cadastrado', 'cisco-network-manager') . ')'); ?></option><?php endif; ?>
                <?php foreach ($modelCatalog as $typeKey => $models) : foreach ($models as $modelName => $year) : ?>
                    <option value="<?php echo esc_attr($modelName); ?>" data-device-type="<?php echo esc_attr($typeKey); ?>" <?php selected($selectedType === $typeKey && $val('model') === $modelName); ?>><?php echo esc_html($modelName . ' — ' . $year); ?></option>
                <?php endforeach; endforeach; ?>
            </select></td></tr>
        <tr><th scope="row"><label class="visually-hidden" for="cnm-user"><?php esc_html_e('Usuário SSH', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-user" name="username" class="form-control" maxlength="100" required autocomplete="off" aria-label="<?php esc_attr_e('Usuário SSH', 'cisco-network-manager'); ?>" placeholder="<?php esc_attr_e('Usuário SSH *', 'cisco-network-manager'); ?>" value="<?php echo esc_attr($val('username')); ?>"></td></tr>
        <tr><th scope="row"><?php esc_html_e('Autenticação', 'cisco-network-manager'); ?></th>
            <td>
                <label><input type="radio" name="auth_type" value="password" <?php checked($authType, 'password'); ?>> <?php esc_html_e('Senha', 'cisco-network-manager'); ?></label>
                &nbsp; <label><input type="radio" name="auth_type" value="key" <?php checked($authType, 'key'); ?>> <?php esc_html_e('Chave privada', 'cisco-network-manager'); ?></label>
            </td></tr>
        <tr class="cnm-auth cnm-auth--password"><th scope="row"><label for="cnm-pass"><?php esc_html_e('Senha SSH', 'cisco-network-manager'); ?></label></th>
            <td><input type="password" id="cnm-pass" name="password" class="form-control" autocomplete="new-password" aria-label="<?php esc_attr_e('Senha SSH', 'cisco-network-manager'); ?>" value="" placeholder="<?php echo $hasPassword ? esc_attr__('•••••••• (deixe em branco para manter)', 'cisco-network-manager') : esc_attr__('Senha SSH', 'cisco-network-manager'); ?>">
                <p class="description"><?php esc_html_e('Guardada criptografada. Nunca é exibida nem enviada ao navegador depois de salva.', 'cisco-network-manager'); ?></p></td></tr>
        <tr class="cnm-auth cnm-auth--key"><th scope="row"><label for="cnm-key"><?php esc_html_e('Chave privada (PEM/OpenSSH)', 'cisco-network-manager'); ?></label></th>
            <td><textarea id="cnm-key" name="private_key" rows="4" class="form-control code" autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e('Chave privada (PEM/OpenSSH)', 'cisco-network-manager'); ?>" placeholder="<?php echo $hasKey ? esc_attr__('Chave guardada — cole outra para substituir', 'cisco-network-manager') : '-----BEGIN OPENSSH PRIVATE KEY-----'; ?>"></textarea>
                <p><label for="cnm-keypass"><?php esc_html_e('Frase secreta da chave (se houver)', 'cisco-network-manager'); ?></label><br>
                <input type="password" id="cnm-keypass" name="key_passphrase" class="form-control" autocomplete="new-password" placeholder="<?php esc_attr_e('Frase secreta da chave (se houver)', 'cisco-network-manager'); ?>" value=""></p>
                <p><label for="cnm-pub"><?php esc_html_e('Chave pública (opcional; deduzida automaticamente para RSA/ECDSA)', 'cisco-network-manager'); ?></label><br>
                <textarea id="cnm-pub" name="public_key" rows="2" class="form-control code" spellcheck="false" placeholder="<?php esc_attr_e('Chave pública (opcional)', 'cisco-network-manager'); ?>"></textarea></p></td></tr>
        <tr><th scope="row"><label for="cnm-enable"><?php esc_html_e('Senha enable (opcional)', 'cisco-network-manager'); ?></label></th>
            <td><input type="password" id="cnm-enable" name="enable_password" class="form-control" autocomplete="new-password" aria-label="<?php esc_attr_e('Senha enable (opcional)', 'cisco-network-manager'); ?>" value="" placeholder="<?php echo $hasEnable ? esc_attr__('•••••••• (deixe em branco para manter)', 'cisco-network-manager') : esc_attr__('Senha enable (opcional)', 'cisco-network-manager'); ?>">
                <?php if ($hasEnable) : ?><label><input type="checkbox" name="clear_enable" value="1"> <?php esc_html_e('Remover a senha enable guardada', 'cisco-network-manager'); ?></label><?php endif; ?>
                <p class="description"><?php esc_html_e('Usada só para entrar no modo privilegiado quando o usuário SSH não cair direto no "#".', 'cisco-network-manager'); ?></p></td></tr>
        <tr><th scope="row"><label for="cnm-compat"><?php esc_html_e('Compatibilidade SSH', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-compat" name="ssh_compat" class="form-select" aria-label="<?php esc_attr_e('Compatibilidade SSH', 'cisco-network-manager'); ?>">
                <option value="auto" <?php selected($val('ssh_compat', 'auto'), 'auto'); ?>><?php esc_html_e('Automática (algoritmos modernos primeiro)', 'cisco-network-manager'); ?></option>
                <option value="legacy" <?php selected($val('ssh_compat', 'auto'), 'legacy'); ?>><?php esc_html_e('Legada (IOS antigo: aceita diffie-hellman-group1/CBC)', 'cisco-network-manager'); ?></option>
            </select></td></tr>
        <tr><th scope="row"><label for="cnm-status"><?php esc_html_e('Estado', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-status" name="status" class="form-select" aria-label="<?php esc_attr_e('Estado', 'cisco-network-manager'); ?>">
                <option value="active" <?php selected($val('status', 'active'), 'active'); ?>><?php esc_html_e('Ativo', 'cisco-network-manager'); ?></option>
                <option value="inactive" <?php selected($val('status', 'active'), 'inactive'); ?>><?php esc_html_e('Inativo (bloqueia terminal, consultas e monitoramento)', 'cisco-network-manager'); ?></option>
            </select></td></tr>
        <tr><th scope="row"><?php esc_html_e('Monitoramento', 'cisco-network-manager'); ?></th>
            <td><label><input type="checkbox" name="monitor_enabled" value="1" <?php checked($checked('monitor_enabled', true)); ?>> <?php esc_html_e('Coletar disponibilidade, CPU e memória periodicamente (WP-Cron)', 'cisco-network-manager'); ?></label></td></tr>
        <tr><th scope="row"><label for="cnm-notes"><?php esc_html_e('Observações', 'cisco-network-manager'); ?></label></th>
            <td><textarea id="cnm-notes" name="notes" rows="2" class="form-control" maxlength="2000" aria-label="<?php esc_attr_e('Observações', 'cisco-network-manager'); ?>" placeholder="<?php esc_attr_e('Observações (opcional)', 'cisco-network-manager'); ?>"><?php echo esc_textarea($val('notes')); ?></textarea>
                <p class="description"><?php esc_html_e('Não registre senhas aqui.', 'cisco-network-manager'); ?></p></td></tr>
        <?php if ($isEdit) : ?>
        <tr><th scope="row"><?php esc_html_e('Chave de host', 'cisco-network-manager'); ?></th>
            <td><?php if ($device['host_fingerprint'] !== '') : ?>
                <code><?php echo esc_html(substr(chunk_split($device['host_fingerprint'], 2, ':'), 0, -1)); ?></code>
            <?php else : ?>
                <em><?php esc_html_e('Ainda não confiada. Salve e use "Testar conexão" na lista.', 'cisco-network-manager'); ?></em>
            <?php endif; ?></td></tr>
        <?php endif; ?>
    </table>

    <p class="submit">
        <button type="submit" class="button button-primary"><?php esc_html_e('Salvar', 'cisco-network-manager'); ?></button>
        <a class="button" href="<?php echo esc_url(View::url('cnm-devices')); ?>"><?php esc_html_e('Voltar', 'cisco-network-manager'); ?></a>
    </p>
</form>
