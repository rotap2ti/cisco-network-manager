<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\Crypto;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\Requirements;
use CiscoNM\Support\Runtime;
use CiscoNM\Support\Settings;

$tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification
$tabs = [
    'general'      => __('Geral', 'cisco-network-manager'),
    'security'     => __('Segurança', 'cisco-network-manager'),
    'permissions'  => __('Permissões', 'cisco-network-manager'),
    'requirements' => __('Requisitos', 'cisco-network-manager'),
];
if (!isset($tabs[$tab])) {
    $tab = 'general';
}
$s = Settings::all();

$num = static function ($key, $label, $min, $max, $help = '') use ($s) {
    ?>
    <tr><th scope="row"><label for="cnm-s-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th>
        <td><input type="number" class="small-text" id="cnm-s-<?php echo esc_attr($key); ?>" name="settings[<?php echo esc_attr($key); ?>]" min="<?php echo esc_attr($min); ?>" max="<?php echo esc_attr($max); ?>" value="<?php echo esc_attr($s[$key]); ?>">
            <?php if ($help !== '') : ?><p class="description"><?php echo esc_html($help); ?></p><?php endif; ?></td></tr>
    <?php
};
$form = static function ($inner) use ($tab) {
    echo '<form method="post" action="' . esc_url(View::postUrl()) . '" class="cnm-form cnm-settings-form" autocomplete="off">';
    View::formFields('cnm_save_settings');
    echo '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
    $inner();
    echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__('Salvar configurações', 'cisco-network-manager') . '</button></p></form>';
};
?>
<div class="cnm-settings">
<nav class="nav nav-tabs cnm-subnav" aria-label="<?php esc_attr_e('Abas de configuração', 'cisco-network-manager'); ?>">
    <?php foreach ($tabs as $key => $label) : ?>
        <a class="nav-link<?php echo $key === $tab ? ' active' : ''; ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?> href="<?php echo esc_url(View::url('cnm-settings', ['tab' => $key])); ?>"><?php echo esc_html($label); ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'general') : ?>
    <?php $form(static function () use ($num, $s) { ?>
        <h2><?php esc_html_e('Sessões do terminal', 'cisco-network-manager'); ?></h2>
        <table class="form-table" role="presentation">
            <?php
            $num('max_sessions_per_user', __('Sessões simultâneas por usuário', 'cisco-network-manager'), 1, 20);
            $num('max_sessions_per_router', __('Sessões simultâneas por equipamento', 'cisco-network-manager'), 1, 10, __('O IOS limita as linhas vty (normalmente 5); deixe folga.', 'cisco-network-manager'));
            $num('max_sessions_total', __('Sessões simultâneas no total', 'cisco-network-manager'), 1, 200, __('Cada sessão mantém um processo PHP CLI e uma conexão SSH abertos.', 'cisco-network-manager'));
            $num('idle_timeout', __('Timeout por inatividade (s)', 'cisco-network-manager'), 60, 86400);
            $num('max_lifetime', __('Duração máxima da sessão (s)', 'cisco-network-manager'), 300, 172800);
            $num('abandon_timeout', __('Encerrar se o navegador sumir por (s)', 'cisco-network-manager'), 30, 900, __('Fechar a aba sem desconectar encerra a sessão após este tempo.', 'cisco-network-manager'));
            $num('poll_wait', __('Espera de cada requisição de saída (s)', 'cisco-network-manager'), 2, 20, __('Long-poll: cada requisição segura um worker PHP-FPM/Apache por até este tempo. Reduza em servidores pequenos.', 'cisco-network-manager'));
            $num('ring_bytes', __('Buffer de saída por sessão (bytes)', 'cisco-network-manager'), 65536, 4194304);
            $num('term_cols', __('Colunas do terminal', 'cisco-network-manager'), 80, 250, __('Definido na abertura da sessão: o ssh2 não permite redimensionar depois.', 'cisco-network-manager'));
            $num('term_rows', __('Linhas do terminal', 'cisco-network-manager'), 24, 80);
            ?>
        </table>

        <h2><?php esc_html_e('Monitoramento e retenção', 'cisco-network-manager'); ?></h2>
        <table class="form-table" role="presentation">
            <?php
            $num('monitor_interval', __('Intervalo de coleta (min)', 'cisco-network-manager'), 1, 1440, __('Executado pelo WP-Cron; o agendamento é refeito ao salvar.', 'cisco-network-manager'));
            $num('monitor_retention_days', __('Reter coletas por (dias)', 'cisco-network-manager'), 1, 365);
            $num('log_retention_days', __('Reter logs e sessões por (dias)', 'cisco-network-manager'), 7, 730);
            ?>
        </table>

        <h2><?php esc_html_e('Servidor', 'cisco-network-manager'); ?></h2>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><label for="cnm-s-php_binary"><?php esc_html_e('Binário do PHP CLI', 'cisco-network-manager'); ?></label></th>
                <td><input type="text" class="regular-text code" id="cnm-s-php_binary" name="settings[php_binary]" value="<?php echo esc_attr($s['php_binary']); ?>" placeholder="/usr/bin/php">
                    <p class="description"><?php esc_html_e('Em branco = detectar automaticamente. Precisa ter a extensão ssh2 (verifique com "php -m | grep ssh2").', 'cisco-network-manager'); ?></p></td></tr>
            <tr><th scope="row"><label for="cnm-s-runtime_dir"><?php esc_html_e('Diretório de execução', 'cisco-network-manager'); ?></label></th>
                <td><input type="text" class="regular-text code" id="cnm-s-runtime_dir" name="settings[runtime_dir]" value="<?php echo esc_attr($s['runtime_dir']); ?>" placeholder="<?php echo esc_attr(sys_get_temp_dir()); ?>">
                    <p class="description"><?php esc_html_e('Onde ficam os sockets Unix locais das sessões (modo 0700, fora do diretório web). Caminho absoluto curto; altere somente sem sessões ativas.', 'cisco-network-manager'); ?></p></td></tr>
            <tr><th scope="row"><?php esc_html_e('Desinstalação', 'cisco-network-manager'); ?></th>
                <td><label><input type="checkbox" name="settings[remove_data_on_uninstall]" value="1" <?php checked((int) $s['remove_data_on_uninstall'], 1); ?>> <?php esc_html_e('Apagar tabelas, opções e capacidades ao excluir o plugin', 'cisco-network-manager'); ?></label></td></tr>
        </table>
    <?php }); ?>

<?php elseif ($tab === 'security') : ?>
    <?php $form(static function () use ($num, $s) { ?>
        <h2><?php esc_html_e('Proteção contra força bruta', 'cisco-network-manager'); ?></h2>
        <table class="form-table" role="presentation">
            <?php
            $num('auth_max_failures', __('Falhas de autenticação SSH para bloquear', 'cisco-network-manager'), 1, 20, __('Por equipamento. Evita bloquear contas no equipamento por tentativas repetidas.', 'cisco-network-manager'));
            $num('auth_window', __('Janela de contagem das falhas (s)', 'cisco-network-manager'), 60, 86400);
            $num('auth_lockout', __('Duração do bloqueio (s)', 'cisco-network-manager'), 60, 86400);
            ?>
        </table>

        <h2><?php esc_html_e('Restrições de IP', 'cisco-network-manager'); ?></h2>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><label for="cnm-s-allowed_client_ips"><?php esc_html_e('IPs de clientes autorizados', 'cisco-network-manager'); ?></label></th>
                <td><textarea id="cnm-s-allowed_client_ips" name="settings[allowed_client_ips]" rows="4" class="large-text code" spellcheck="false"><?php echo esc_textarea($s['allowed_client_ips']); ?></textarea>
                    <p class="description"><?php printf(esc_html__('Opcional. Se preenchido, só estes IPs/CIDR usam o plugin (um por linha). Seu IP atual: %s', 'cisco-network-manager'), '<code>' . esc_html(IpGuard::clientIp()) . '</code>'); ?></p></td></tr>
            <tr><th scope="row"><label for="cnm-s-allowed_target_cidrs"><?php esc_html_e('Faixas de equipamentos permitidas', 'cisco-network-manager'); ?></label></th>
                <td><textarea id="cnm-s-allowed_target_cidrs" name="settings[allowed_target_cidrs]" rows="4" class="large-text code" spellcheck="false"><?php echo esc_textarea($s['allowed_target_cidrs']); ?></textarea>
                    <p class="description"><?php esc_html_e('Opcional. Só permite cadastrar equipamentos nestas faixas (ex.: 10.0.0.0/8). O navegador nunca informa o IP de destino: ele sempre vem do cadastro.', 'cisco-network-manager'); ?></p></td></tr>
            <tr><th scope="row"><label for="cnm-s-trusted_proxies"><?php esc_html_e('Proxies reversos confiáveis', 'cisco-network-manager'); ?></label></th>
                <td><textarea id="cnm-s-trusted_proxies" name="settings[trusted_proxies]" rows="3" class="large-text code" spellcheck="false"><?php echo esc_textarea($s['trusted_proxies']); ?></textarea>
                    <p class="description"><?php esc_html_e('Só então X-Forwarded-For é considerado para descobrir o IP do cliente. Deixe vazio se não usa proxy/CDN.', 'cisco-network-manager'); ?></p></td></tr>
        </table>
    <?php }); ?>

<?php elseif ($tab === 'permissions') : ?>
    <p class="description"><?php esc_html_e('O administrador sempre tem todas as permissões. Para os demais papéis, marque o que cada um pode fazer. Ao ativar "Terminal", o papel também recebe "Ver painel".', 'cisco-network-manager'); ?></p>
    <?php if (!current_user_can('manage_options')) : ?>
        <div class="notice notice-warning inline"><p><?php esc_html_e('Somente quem tem a capacidade "manage_options" pode alterar a matriz de permissões.', 'cisco-network-manager'); ?></p></div>
    <?php endif; ?>
    <?php $caps = C::all(); $roles = wp_roles()->role_objects; $names = wp_roles()->get_names(); ?>
    <form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-form">
        <?php View::formFields('cnm_save_settings'); ?>
        <input type="hidden" name="tab" value="permissions">
        <input type="hidden" name="cnm_caps_submitted" value="1">
        <div class="cnm-scroll">
        <table class="widefat striped cnm-matrix">
            <thead><tr><th><?php esc_html_e('Permissão', 'cisco-network-manager'); ?></th>
                <?php foreach ($roles as $roleName => $role) : ?><th><?php echo esc_html(translate_user_role(isset($names[$roleName]) ? $names[$roleName] : $roleName)); ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($caps as $cap => $desc) : ?>
                <tr><td><strong><code><?php echo esc_html($cap); ?></code></strong><br><span class="description"><?php echo esc_html($desc); ?></span></td>
                    <?php foreach ($roles as $roleName => $role) :
                        $isAdmin = $roleName === 'administrator';
                        ?>
                        <td class="cnm-center">
                            <input type="checkbox" name="cnm_caps[<?php echo esc_attr($roleName); ?>][<?php echo esc_attr($cap); ?>]" value="1"
                                <?php checked($isAdmin || $role->has_cap($cap)); ?> <?php disabled($isAdmin || !current_user_can('manage_options')); ?>
                                aria-label="<?php echo esc_attr($cap . ' — ' . $roleName); ?>">
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if (current_user_can('manage_options')) : ?>
            <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Salvar permissões', 'cisco-network-manager'); ?></button></p>
        <?php endif; ?>
    </form>
    <p class="description"><?php esc_html_e('Atenção: "Terminal: configuração" e "Terminal: administrativo" permitem alterar o equipamento. Conceda-os com parcimônia e mantenha a autorização no próprio equipamento (privilégios, TACACS+/RADIUS).', 'cisco-network-manager'); ?></p>

<?php else : ?>
    <form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-inline">
        <?php View::formFields('cnm_recheck'); ?>
        <button type="submit" class="button"><?php esc_html_e('Verificar novamente', 'cisco-network-manager'); ?></button>
    </form>
    <table class="table table-striped table-hover cnm-table" style="margin-top:12px">
        <thead><tr><th><?php esc_html_e('Requisito', 'cisco-network-manager'); ?></th><th>Status</th><th><?php esc_html_e('Detalhe', 'cisco-network-manager'); ?></th></tr></thead>
        <tbody>
        <?php foreach (Requirements::checks() as $c) : ?>
            <tr>
                <td><?php echo esc_html($c['label']); ?></td>
                <td><span class="cnm-pill cnm-pill--<?php echo $c['ok'] ? 'ok' : ($c['level'] === 'error' ? 'err' : 'warn'); ?>"><?php echo $c['ok'] ? 'OK' : ($c['level'] === 'error' ? esc_html__('Falhou', 'cisco-network-manager') : esc_html__('Atenção', 'cisco-network-manager')); ?></span></td>
                <td><?php echo esc_html($c['detail']); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <h2><?php esc_html_e('Como habilitar a extensão ssh2', 'cisco-network-manager'); ?></h2>
    <?php foreach (Requirements::sshHelp() as $title => $text) : ?>
        <details class="cnm-help"><summary><?php echo esc_html($title); ?></summary><pre><?php echo esc_html($text); ?></pre></details>
    <?php endforeach; ?>

    <h2><?php esc_html_e('Chave de criptografia e diretório de execução', 'cisco-network-manager'); ?></h2>
    <p class="description">
        <?php
        $src = Crypto::available() ? Crypto::keySource() : 'missing';
        $labels = [
            'constant' => __('Chave definida em CNM_ENCRYPTION_KEY (wp-config.php) — recomendado.', 'cisco-network-manager'),
            'file'     => __('Chave em arquivo fora do banco (CNM_KEY_FILE ou wp-content/cnm-secrets; o .htaccess só protege o Apache — no nginx bloqueie esse caminho). Prefira CNM_ENCRYPTION_KEY em wp-config.php.', 'cisco-network-manager'),
            'invalid'  => __('A chave configurada é inválida: deve ser base64 de exatamente 32 bytes. Corrija a definição antes de usar credenciais.', 'cisco-network-manager'),
            'missing'  => __('Nenhuma chave disponível.', 'cisco-network-manager'),
        ];
        echo esc_html(isset($labels[$src]) ? $labels[$src] : $labels['file']);
        ?>
    </p>
    <p class="description">
        <?php esc_html_e('Faça backup da chave separadamente do banco de dados: sem ela, as credenciais guardadas não podem ser lidas e precisam ser informadas de novo.', 'cisco-network-manager'); ?>
    </p>
    <?php
    try {
        $runtimeDir = Runtime::dir();
    } catch (\Throwable $e) {
        $runtimeDir = '';
    }
    ?>
    <p class="description"><?php esc_html_e('Diretório de sockets:', 'cisco-network-manager'); ?> <code><?php echo esc_html($runtimeDir !== '' ? $runtimeDir : '—'); ?></code></p>
    <h2>WP-Cron</h2>
    <p class="description"><?php esc_html_e('Se o WP-Cron do site estiver desativado (DISABLE_WP_CRON), agende no cron do sistema, por exemplo:', 'cisco-network-manager'); ?></p>
    <pre class="cnm-pre">*/5 * * * * cd <?php echo esc_html(untrailingslashit(ABSPATH)); ?> &amp;&amp; wp cron event run --due-now &gt;/dev/null 2&gt;&amp;1</pre>
<?php endif; ?>
</div>
