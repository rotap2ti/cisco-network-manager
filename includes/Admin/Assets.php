<?php
/**
 * Scripts e estilos: carregados somente nas telas do plugin.
 * Nada que seja segredo vai para o JavaScript: apenas URL da API, nonce REST, limites e textos.
 */

namespace CiscoNM\Admin;

use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\Settings;

final class Assets
{
    public static function enqueue()
    {
        if (!Menu::isPluginScreen()) {
            return;
        }
        $slug = Menu::currentSlug();
        $v    = CNM_VERSION;
        $js   = CNM_URL . 'assets/js/';
        $vendorRoot = dirname(CNM_DIR) . '/vendor/';
        $vendorUrl = plugins_url('../vendor/', CNM_FILE);

        wp_enqueue_style('cnm-admin', CNM_URL . 'assets/css/admin.css', [], $v);
        if (in_array($slug, ['cnm-devices', 'cnm-tools', 'cnm-settings', 'cnm-audit'], true)
            && is_file($vendorRoot . 'twbs/bootstrap/dist/css/bootstrap.min.css')) {
            wp_enqueue_style('cnm-bootstrap', $vendorUrl . 'twbs/bootstrap/dist/css/bootstrap.min.css', [], '5.3.9');
        }
        wp_enqueue_script('cnm-api', $js . 'api.js', [], $v, true);
        wp_localize_script('cnm-api', 'CNM_CONFIG', self::config());

        switch ($slug) {
            case 'cnm':
                wp_enqueue_script('cnm-chart', CNM_URL . 'assets/vendor/chartjs/chart.umd.js', [], '4.4.4', true);
                wp_enqueue_script('cnm-dashboard', $js . 'dashboard.js', ['cnm-api', 'cnm-chart'], $v, true);
                break;
            case 'cnm-monitoring':
                wp_enqueue_script('cnm-chart', CNM_URL . 'assets/vendor/chartjs/chart.umd.js', [], '4.4.4', true);
                wp_enqueue_script('cnm-monitoring', $js . 'monitoring.js', ['cnm-api', 'cnm-chart'], $v, true);
                break;
            case 'cnm-terminal':
                wp_enqueue_style('cnm-xterm', CNM_URL . 'assets/vendor/xterm/xterm.css', [], '5');
                wp_enqueue_script('cnm-xterm', CNM_URL . 'assets/vendor/xterm/xterm.js', [], '5', true);
                wp_enqueue_script('cnm-xterm-fit', CNM_URL . 'assets/vendor/xterm/addon-fit.js', ['cnm-xterm'], '0.8', true);
                wp_enqueue_script('cnm-line-editor', $js . 'line-editor.js', ['cnm-api'], $v, true);
                wp_enqueue_script('cnm-terminal', $js . 'terminal.js', ['cnm-api', 'cnm-line-editor', 'cnm-xterm', 'cnm-xterm-fit'], $v, true);
                break;
            case 'cnm-tools':
                wp_enqueue_script('cnm-tools', $js . 'tools.js', ['cnm-api'], $v, true);
                break;
            case 'cnm-audit':
                if (is_file($vendorRoot . 'twbs/bootstrap/dist/js/bootstrap.bundle.min.js')
                    && is_file($vendorRoot . 'wenzhixin/bootstrap-table/dist/bootstrap-table.min.js')) {
                    wp_enqueue_style('cnm-bootstrap-table', $vendorUrl . 'wenzhixin/bootstrap-table/dist/bootstrap-table.min.css', ['cnm-bootstrap'], '1.28.0');
                    wp_enqueue_script('cnm-bootstrap-js', $vendorUrl . 'twbs/bootstrap/dist/js/bootstrap.bundle.min.js', ['jquery'], '5.3.9', true);
                    wp_enqueue_script('cnm-bootstrap-table', $vendorUrl . 'wenzhixin/bootstrap-table/dist/bootstrap-table.min.js', ['jquery', 'cnm-bootstrap-js'], '1.28.0', true);
                    wp_enqueue_script('cnm-bootstrap-table-ptbr', $vendorUrl . 'wenzhixin/bootstrap-table/dist/locale/bootstrap-table-pt-BR.min.js', ['cnm-bootstrap-table'], '1.28.0', true);
                    $exportExtension = $vendorRoot . 'wenzhixin/bootstrap-table/dist/extensions/export/bootstrap-table-export.min.js';
                    $auditDeps = ['cnm-api', 'cnm-bootstrap-table-ptbr'];
                    if (is_file($exportExtension)) {
                        wp_enqueue_script('cnm-bootstrap-table-export', $vendorUrl . 'wenzhixin/bootstrap-table/dist/extensions/export/bootstrap-table-export.min.js', ['cnm-bootstrap-table-ptbr'], '1.28.0', true);
                        $auditDeps[] = 'cnm-bootstrap-table-export';
                    }
                    wp_enqueue_script('cnm-audit', $js . 'audit.js', $auditDeps, $v, true);
                }
                break;
            case 'cnm-devices':
            case 'cnm-sessions':
            case 'cnm-favorites':
            case 'cnm-settings':
                wp_enqueue_script('cnm-admin', $js . 'admin.js', ['cnm-api'], $v, true);
                break;
        }
    }

    private static function config()
    {
        $s = Settings::all();
        return [
            'rest'       => esc_url_raw(rest_url('cisco-nm/v1/')),
            'nonce'      => wp_create_nonce('wp_rest'),
            'pollWait'   => (int) $s['poll_wait'],
            'cols'       => (int) $s['term_cols'],
            'rows'       => (int) $s['term_rows'],
            'pages'      => ['terminal' => View::url('cnm-terminal'), 'devices' => View::url('cnm-devices'), 'logs' => View::url('cnm-logs')],
            'can'        => [
                'manageDevices'  => current_user_can(C::MANAGE_DEVICES),
                'manageSessions' => current_user_can(C::MANAGE_SESSIONS),
                'viewLogs'       => current_user_can(C::VIEW_LOGS),
            ],
            'i18n'       => self::i18n(),
        ];
    }

    private static function i18n()
    {
        return [
            'connecting'      => __('Conectando…', 'cisco-network-manager'),
            'connected'       => __('Conectado', 'cisco-network-manager'),
            'disconnected'    => __('Desconectado', 'cisco-network-manager'),
            'reconnecting'    => __('Reconectando…', 'cisco-network-manager'),
            'sessionClosed'   => __('Sessão encerrada.', 'cisco-network-manager'),
            'selectDevice'    => __('Selecione um equipamento.', 'cisco-network-manager'),
            'connect'         => __('Conectar', 'cisco-network-manager'),
            'disconnect'      => __('Desconectar', 'cisco-network-manager'),
            'reconnect'       => __('Reconectar', 'cisco-network-manager'),
            'clear'           => __('Limpar', 'cisco-network-manager'),
            'networkError'    => __('Falha de comunicação com o servidor.', 'cisco-network-manager'),
            'loading'         => __('Carregando…', 'cisco-network-manager'),
            'noData'          => __('Sem dados.', 'cisco-network-manager'),
            'unsupported'     => __('Comando não suportado neste equipamento.', 'cisco-network-manager'),
            'truncated'       => __('Saída truncada.', 'cisco-network-manager'),
            'run'             => __('Executar', 'cisco-network-manager'),
            'rawOutput'       => __('Saída bruta', 'cisco-network-manager'),
            'pageView'        => __('Visualizar como página', 'cisco-network-manager'),
            'testing'         => __('Testando…', 'cisco-network-manager'),
            'testOk'          => __('Conexão OK', 'cisco-network-manager'),
            'trustPrompt'     => __('Confirme que o fingerprint abaixo é o do equipamento (compare por um canal seguro, por exemplo "show ip ssh" no console) e então confie nele.', 'cisco-network-manager'),
            'trust'           => __('Confiar nesta chave', 'cisco-network-manager'),
            'confirmKill'     => __('Encerrar esta sessão?', 'cisco-network-manager'),
            'confirmDelete'   => __('Excluir este item? Esta ação não pode ser desfeita.', 'cisco-network-manager'),
            'cpu'             => __('CPU (%)', 'cisco-network-manager'),
            'memory'          => __('Memória (%)', 'cisco-network-manager'),
            'opsPerDay'       => __('Comandos/consultas por dia', 'cisco-network-manager'),
            'cardTotal'       => __('Equipamentos', 'cisco-network-manager'),
            'cardActive'      => __('Ativos', 'cisco-network-manager'),
            'cardSessions'    => __('Sessões ativas', 'cisco-network-manager'),
            'online'          => __('Online', 'cisco-network-manager'),
            'offline'         => __('Offline', 'cisco-network-manager'),
            'unknown'         => __('Desconhecido', 'cisco-network-manager'),
            'untrusted'       => __('Chave de host não confiada', 'cisco-network-manager'),
            'pasteMulti'      => __('Colar várias linhas executa cada uma em sequência. Continuar?', 'cisco-network-manager'),
            'helpHint'        => __('Use "?" para ajuda e Tab para completar. O "?" é enviado ao equipamento, nunca simulado.', 'cisco-network-manager'),
            'blocked'         => __('Bloqueado pela política de comandos.', 'cisco-network-manager'),
            'noFavorites'     => __('Nenhum favorito.', 'cisco-network-manager'),
            'selectKind'      => __('Selecione uma consulta.', 'cisco-network-manager'),
            'reasons'         => [
                'user'               => __('solicitado pelo usuário', 'cisco-network-manager'),
                'idle_timeout'       => __('inatividade', 'cisco-network-manager'),
                'abandoned'          => __('navegador sem resposta', 'cisco-network-manager'),
                'max_lifetime'       => __('tempo máximo de sessão', 'cisco-network-manager'),
                'admin_kill'         => __('encerrada por um administrador', 'cisco-network-manager'),
                'admin'              => __('encerrada por um administrador', 'cisco-network-manager'),
                'worker_gone'        => __('o processo da sessão terminou', 'cisco-network-manager'),
                'device_closed'      => __('conexão encerrada pelo equipamento', 'cisco-network-manager'),
                'remote_closed'      => __('conexão encerrada pelo equipamento', 'cisco-network-manager'),
                'permission_revoked' => __('permissão revogada', 'cisco-network-manager'),
                'device_deleted'     => __('equipamento excluído', 'cisco-network-manager'),
                'plugin_deactivated' => __('plugin desativado', 'cisco-network-manager'),
                'terminated'         => __('finalizada pelo servidor', 'cisco-network-manager'),
            ],
        ];
    }
}
