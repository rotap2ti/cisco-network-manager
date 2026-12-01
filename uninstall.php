<?php
/**
 * Remoção do plugin (Plugins > Excluir).
 *
 * Sempre: encerra qualquer sessão SSH ainda viva e remove os agendamentos do WP-Cron.
 *
 * Por padrão NADA mais é apagado: equipamentos, credenciais cifradas, logs e a chave de criptografia
 * continuam no lugar (sem a chave, as credenciais cifradas seriam ilegíveis numa reinstalação).
 * Somente se "Remover todos os dados ao desinstalar" estiver marcado em Configurações > Geral são
 * apagados: as 6 tabelas (cisco_*), as opções, as capabilities, os arquivos de execução dos workers
 * e a chave de criptografia GERADA pelo plugin (uma chave definida em wp-config.php nunca é tocada).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

(static function () {
    $base = plugin_dir_path(__FILE__);
    if (!defined('CNM_DIR')) {
        define('CNM_DIR', $base);
    }
    require_once $base . 'includes/Autoloader.php';
    \CiscoNM\Autoloader::register($base . 'includes/');

    /**
     * Limpa um site (ou o site único). Devolve true se os dados foram removidos.
     *
     * @return bool
     */
    $cleanSite = static function () {
        global $wpdb;

        // Encerra workers que ainda existam (antes de qualquer remoção: precisa do banco e da chave).
        try {
            \CiscoNM\Services\SessionManager::closeAll('plugin_uninstalled');
        } catch (\Throwable $e) {
            // segue: a remoção não pode depender de um equipamento responder
        }
        wp_clear_scheduled_hook('cnm_cron_monitor');
        wp_clear_scheduled_hook('cnm_cron_housekeeping');

        $settings = get_option('cnm_settings', []);
        if (!is_array($settings) || empty($settings['remove_data_on_uninstall'])) {
            return false;
        }

        // Tabelas e a option de versão do esquema.
        \CiscoNM\Database\Schema::drop();

        // Opções, travas e transients do plugin.
        foreach (['cnm_settings', 'cnm_version', 'cnm_activated_at', 'cnm_db_version', 'cnm_command_audit_migrated'] as $option) {
            delete_option($option);
        }
        foreach (['cnm_lock_', '_transient_cnm_', '_transient_timeout_cnm_'] as $prefix) {
            $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
        }

        \CiscoNM\Support\Capabilities::uninstall();

        // Arquivos de execução (sockets, estado, auditoria pendente).
        try {
            $dir = \CiscoNM\Support\Runtime::dir();
            \CiscoNM\Support\Runtime::purge(-1); // -1: remove tudo, inclusive o que foi modificado agora
            @rmdir($dir);                        // só remove se ficou vazio
        } catch (\Throwable $e) {
            // diretório inexistente ou inacessível: nada a limpar
        }
        return true;
    };

    $retained = false;
    if (is_multisite()) {
        $ids = get_sites(['fields' => 'ids', 'number' => 0]);
        foreach ($ids as $id) {
            switch_to_blog((int) $id);
            if (!$cleanSite()) {
                $retained = true;
            }
            restore_current_blog();
        }
    } else {
        $retained = !$cleanSite();
    }

    // A chave gerada é compartilhada por toda a instalação: só é apagada se nenhum site guardou dados.
    if (!$retained && \CiscoNM\Support\Crypto::keySource() === 'generated') {
        $file = \CiscoNM\Support\Crypto::defaultKeyFile();
        $keyDir = dirname($file);
        @unlink($file);
        @unlink($keyDir . '/.htaccess');
        @unlink($keyDir . '/index.php');
        @rmdir($keyDir);
    }
})();
