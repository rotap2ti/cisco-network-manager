<?php
/**
 * Ações de formulário (admin-post.php). Todas: login + capability + restrição de IP + nonce, e só POST.
 * O resultado volta ao usuário por mensagem "flash" e redirecionamento (padrão Post/Redirect/Get).
 */

namespace CiscoNM\Admin;

use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Database\RouterRepository;
use CiscoNM\Database\SessionRepository;
use CiscoNM\Plugin;
use CiscoNM\Services\DeviceService;
use CiscoNM\Services\Logger;
use CiscoNM\Services\SessionManager;
use CiscoNM\Ssh\CommandPolicy;
use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\Redactor;
use CiscoNM\Support\Requirements;
use CiscoNM\Support\Settings;

final class Actions
{
    public static function register()
    {
        foreach (['save_device', 'delete_device', 'kill_session', 'save_favorite', 'delete_favorite', 'save_settings', 'recheck'] as $name) {
            add_action('admin_post_cnm_' . $name, [__CLASS__, lcfirst(str_replace('_', '', ucwords($name, '_')))]);
        }
        add_action('admin_post_cnm_audit_export', [__CLASS__, 'auditExport']);
    }

    /** Exporta apenas o conjunto de eventos permitido ao auditor; CSV e PDF textual autocontido. */
    public static function auditExport()
    {
        if (!is_user_logged_in() || !current_user_can(C::VIEW_LOGS) || !IpGuard::clientAllowed()) {
            Logger::log('logs.audit_export_denied', ['status' => 'denied', 'result_summary' => 'exportação da auditoria recusada']);
            wp_die(esc_html__('Você não tem permissão para exportar auditoria.', 'cisco-network-manager'), 403);
        }
        check_admin_referer('cnm_audit_export');
        Logger::log('logs.audit_export_attempt', ['status' => 'pending', 'result_summary' => 'exportação da trilha de comandos']);
        $filters = [];
        foreach (['router_id', 'user_id', 'session_id'] as $key) if (isset($_GET[$key])) $filters[$key] = absint($_GET[$key]); // phpcs:ignore WordPress.Security.NonceVerification
        foreach (['event_type', 'category', 'status', 'severity', 'q', 'from', 'to'] as $key) if (isset($_GET[$key])) $filters[$key] = sanitize_text_field(wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification
        $rows = \CiscoNM\Database\CommandAuditRepository::query($filters, 1, 5000)['rows'];
        Logger::log('logs.audit_export', ['status' => 'ok', 'result_summary' => 'formato=' . sanitize_key($_GET['format'] ?? 'csv') . '; registros=' . count($rows)]);
        $format = isset($_GET['format']) ? sanitize_key($_GET['format']) : 'csv'; // phpcs:ignore WordPress.Security.NonceVerification
        if ($format === 'pdf') {
            $lines = ['Cisco Network Manager - Auditoria', 'Registros: ' . count($rows), ''];
            foreach ($rows as $row) {
                $lines[] = sprintf('#%d %s | %s | user:%d (%s)', $row['id'], $row['created_at'], $row['event_type'], $row['user_id'], $row['user_name']);
                $lines[] = sprintf('Equipamento #%d: %s / %s / %s | origem: %s | protocolo: %s | sessão: %s', $row['router_id'], $row['router_hostname'], $row['router_ip'], $row['router_vendor'], $row['client_ip'], $row['protocol'], $row['session_id']);
                $lines[] = sprintf('Resultado: %s | criticidade: %s | código: %s | %s', $row['status'], $row['severity'], $row['return_code'], $row['error_message'] ?: $row['result_summary']);
                if (!empty($row['command'])) $lines[] = 'Comando: ' . $row['command'];
                $lines[] = 'Integridade: ' . $row['chain_hash']; $lines[] = '';
            }
            $pdf = self::makeAuditPdf($lines);
            header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="cnm-auditoria.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf; exit;
        }
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="cnm-auditoria.csv"');
        $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Data UTC', 'Usuário', 'Equipamento', 'Hostname', 'IP equipamento', 'Fabricante', 'IP origem', 'Protocolo', 'Tipo', 'Categoria', 'Comando', 'Status', 'Criticidade', 'Código', 'Mensagem', 'Sessão', 'Hash']);
        foreach ($rows as $r) fputcsv($out, [$r['id'], $r['created_at'], $r['user_name'], $r['router_id'], $r['router_hostname'], $r['router_ip'], $r['router_vendor'], $r['client_ip'], $r['protocol'], $r['event_type'], $r['category'], $r['command'], $r['status'], $r['severity'], $r['return_code'], $r['error_message'], $r['session_id'], $r['chain_hash']]);
        fclose($out); exit;
    }

    private static function makeAuditPdf(array $lines)
    {
        $pages = array_chunk($lines, 65);
        if (!$pages) $pages = [[]];
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>'];
        $kids = [];
        foreach ($pages as $i => $pageLines) {
            $pageObject = 4 + $i * 2; $contentObject = $pageObject + 1; $kids[] = $pageObject . ' 0 R';
            $text = "BT /F1 8 Tf 36 800 Td 11 TL\n";
            foreach ($pageLines as $line) {
                $line = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $line) : (string) $line;
                $text .= '(' . str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], substr((string) $line, 0, 150)) . ") Tj T*\n";
            }
            $text .= 'ET';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentObject . ' 0 R >>';
            $objects[] = '<< /Length ' . strlen($text) . ">>\nstream\n" . $text . "\nendstream";
        }
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $pdf = "%PDF-1.4\n"; $offsets = [0];
        foreach ($objects as $i => $object) { $offsets[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n"; }
        $size = count($objects) + 1; $xref = strlen($pdf); $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) $pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
        return $pdf . 'trailer << /Size ' . $size . ' /Root 1 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF";
    }

    // ------------------------------------------------------------ equipamentos

    public static function saveDevice()
    {
        self::guard(C::MANAGE_DEVICES, 'cnm_save_device');
        $in = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification -- verificado em guard()
        $id = isset($in['id']) ? absint($in['id']) : 0;

        $result = DeviceService::save($in, $id);
        if (is_wp_error($result)) {
            View::flash('error', $result->get_error_message());
            View::rememberForm('device', $in);
            self::redirect('cnm-devices', $id ? ['view' => 'edit', 'id' => $id] : ['view' => 'add']);
        }
        View::flash('success', __('Equipamento salvo. Use "Testar conexão" para verificar e confiar na chave de host.', 'cisco-network-manager'));
        self::redirect('cnm-devices', ['view' => 'edit', 'id' => $result]);
    }

    public static function deleteDevice()
    {
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        self::guard(C::MANAGE_DEVICES, 'cnm_delete_device_' . $id);
        if ($id && DeviceService::delete($id)) {
            View::flash('success', __('Equipamento excluído e sessões encerradas.', 'cisco-network-manager'));
        } else {
            View::flash('error', __('Equipamento não encontrado.', 'cisco-network-manager'));
        }
        self::redirect('cnm-devices');
    }

    // ------------------------------------------------------------------ sessões

    public static function killSession()
    {
        $sid = isset($_POST['session_id']) ? absint($_POST['session_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        self::guard(C::TERMINAL, 'cnm_kill_session_' . $sid);

        $session = $sid ? SessionRepository::find($sid) : null;
        if (!$session) {
            View::flash('error', __('Sessão não encontrada.', 'cisco-network-manager'));
            self::redirect('cnm-sessions');
        }
        $own = (int) $session['user_id'] === get_current_user_id();
        if (!$own && !current_user_can(C::MANAGE_SESSIONS)) {
            Logger::log('session.denied', [
                'router_id' => (int) $session['router_id'], 'session_id' => $sid, 'status' => 'denied',
                'result_summary' => 'Tentativa de encerrar sessão de outro usuário',
            ]);
            wp_die(esc_html__('Você não pode encerrar sessões de outros usuários.', 'cisco-network-manager'), 403);
        }

        SessionManager::close($session, $own ? 'user' : 'admin_kill');
        if (!$own) {
            Logger::log('session.kill', [
                'router_id' => (int) $session['router_id'], 'session_id' => $sid, 'status' => 'ok',
                'result_summary' => 'Encerrada por administrador (usuário #' . (int) $session['user_id'] . ')',
            ]);
        }
        View::flash('success', __('Sessão encerrada.', 'cisco-network-manager'));
        self::redirect('cnm-sessions');
    }

    // ---------------------------------------------------------------- favoritos

    public static function saveFavorite()
    {
        self::guard(C::TERMINAL, 'cnm_save_favorite');
        $name    = mb_substr(sanitize_text_field(wp_unslash(isset($_POST['name']) ? $_POST['name'] : '')), 0, 100); // phpcs:ignore WordPress.Security.NonceVerification
        $rawCommand = (string) wp_unslash(isset($_POST['command']) ? $_POST['command'] : ''); // phpcs:ignore WordPress.Security.NonceVerification
        $commands = [];
        foreach (preg_split('/\\r\\n|\\r|\\n/', $rawCommand) as $line) {
            $line = trim($line);
            if ($line !== '') { $commands[] = $line; }
        }
        $command = implode("\n", $commands);
        $desc    = mb_substr(sanitize_text_field(wp_unslash(isset($_POST['description']) ? $_POST['description'] : '')), 0, 255); // phpcs:ignore WordPress.Security.NonceVerification
        $type    = isset($_POST['device_type']) ? sanitize_key(wp_unslash($_POST['device_type'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $id      = isset($_POST['id']) ? absint($_POST['id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        $shared  = !empty($_POST['shared']) && current_user_can(C::MANAGE_SETTINGS); // phpcs:ignore WordPress.Security.NonceVerification

        $invalid = $type !== '' && !in_array($type, DeviceService::TYPE_LIST, true);
        foreach ($commands as $line) {
            if (strlen($line) > 500 || !CommandPolicy::isCleanLine($line) || Redactor::command($line) !== $line) { $invalid = true; break; }
        }
        $existing = $id ? FavoriteRepository::find($id) : null;
        if ($id && (!$existing || ((int) $existing['user_id'] !== get_current_user_id() && !((int) $existing['user_id'] === 0 && current_user_can(C::MANAGE_SETTINGS))))) {
            View::flash('error', __('Você não pode editar este favorito.', 'cisco-network-manager'));
        } elseif ($name === '' || !$commands) {
            View::flash('error', __('Informe o nome e ao menos um comando.', 'cisco-network-manager'));
        } elseif (strlen($command) > 5000 || count($commands) > 100 || $invalid) {
            View::flash('error', __('Comando inválido, incompatível ou contendo possível segredo.', 'cisco-network-manager'));
        } elseif (Redactor::command($command) !== $command) {
            View::flash('error', __('O comando parece conter uma senha ou segredo. Favoritos são guardados em texto e não devem conter credenciais.', 'cisco-network-manager'));
        } elseif (!$id && count(FavoriteRepository::forUser(get_current_user_id())) >= 200) {
            View::flash('error', __('Limite de favoritos atingido.', 'cisco-network-manager'));
        } else {
            if ($id) {
                FavoriteRepository::update($id, $name, $command, $desc, $type);
            } else {
                FavoriteRepository::insert($shared ? 0 : get_current_user_id(), $name, $command, $desc, $type);
            }
            Logger::log($id ? 'favorite.update' : 'favorite.create', ['status' => 'ok', 'result_summary' => $name]);
            View::flash('success', $id ? __('Favorito atualizado.', 'cisco-network-manager') : __('Favorito salvo.', 'cisco-network-manager'));
        }
        self::redirect('cnm-favorites');
    }

    public static function deleteFavorite()
    {
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        self::guard(C::TERMINAL, 'cnm_delete_favorite_' . $id);

        $fav = $id ? FavoriteRepository::find($id) : null;
        if (!$fav) {
            View::flash('error', __('Favorito não encontrado.', 'cisco-network-manager'));
        } else {
            $own    = (int) $fav['user_id'] === get_current_user_id();
            $shared = (int) $fav['user_id'] === 0;
            if ($own || ($shared && current_user_can(C::MANAGE_SETTINGS))) {
                FavoriteRepository::delete($id);
                Logger::log('favorite.delete', ['status' => 'ok', 'result_summary' => 'favorito #' . $id]);
                View::flash('success', __('Favorito removido.', 'cisco-network-manager'));
            } else {
                wp_die(esc_html__('Você não pode remover este favorito.', 'cisco-network-manager'), 403);
            }
        }
        self::redirect('cnm-favorites');
    }

    // ------------------------------------------------------------ configurações

    public static function saveSettings()
    {
        self::guard(C::MANAGE_SETTINGS, 'cnm_save_settings');
        $in = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : []; // phpcs:ignore WordPress.Security.NonceVerification
        $tab = isset($_POST['tab']) ? sanitize_key($_POST['tab']) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification
        $tab = in_array($tab, ['general', 'security', 'permissions', 'requirements'], true) ? $tab : 'general';

        // Mescla com os valores atuais: cada aba envia só os seus campos.
        $merged = array_merge(Settings::all(), array_intersect_key($in, Settings::defaults()));
        if ($tab === 'general' && empty($in['remove_data_on_uninstall'])) {
            $merged['remove_data_on_uninstall'] = 0;
        }

        // Listas de IP: entrada inválida => recusa (falhar fechado; descartar em silêncio abriria o acesso).
        if ($tab === 'security') {
            foreach (['allowed_client_ips', 'allowed_target_cidrs', 'trusted_proxies'] as $field) {
                $raw    = isset($in[$field]) ? (string) $in[$field] : '';
                $tokens = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
                if (count($tokens) !== count(IpGuard::parseList($raw))) {
                    View::flash('error', sprintf(
                        /* translators: %s: nome do campo */
                        __('Há entradas inválidas ou repetidas no campo "%s". Use IPs ou CIDR (ex.: 203.0.113.10, 10.0.0.0/8), um por linha. Nada foi salvo.', 'cisco-network-manager'),
                        $field
                    ));
                    self::redirect('cnm-settings', ['tab' => $tab]);
                }
            }
            // Evita travar o próprio administrador fora do plugin.
            $clean = Settings::sanitize($merged);
            if ($clean['allowed_client_ips'] !== '' && !IpGuard::inList(IpGuard::clientIp(), IpGuard::parseList($clean['allowed_client_ips']))) {
                View::flash('error', sprintf(
                    __('Seu IP atual (%s) não está na lista de IPs autorizados: salvar bloquearia o seu próprio acesso. Nada foi salvo.', 'cisco-network-manager'),
                    IpGuard::clientIp()
                ));
                self::redirect('cnm-settings', ['tab' => $tab]);
            }
        }

        Settings::update($merged);

        if ($tab === 'permissions') {
            self::saveCapabilityMatrix();
        }

        Requirements::clearCache();
        Plugin::scheduleEvents(false);
        Logger::log('settings.update', ['status' => 'ok', 'result_summary' => 'Aba: ' . $tab]);
        View::flash('success', __('Configurações salvas.', 'cisco-network-manager'));
        self::redirect('cnm-settings', ['tab' => $tab]);
    }

    /** Matriz papel x capability. Somente quem tem "manage_options"; o papel administrador nunca perde acesso. */
    private static function saveCapabilityMatrix()
    {
        if (!current_user_can('manage_options') || empty($_POST['cnm_caps_submitted'])) { // phpcs:ignore WordPress.Security.NonceVerification
            return;
        }
        $posted = isset($_POST['cnm_caps']) && is_array($_POST['cnm_caps']) ? wp_unslash($_POST['cnm_caps']) : []; // phpcs:ignore WordPress.Security.NonceVerification
        foreach (wp_roles()->role_objects as $roleName => $role) {
            if ($roleName === 'administrator') {
                continue;
            }
            foreach (C::slugs() as $cap) {
                $want = !empty($posted[$roleName][$cap]);
                if ($want && !$role->has_cap($cap)) {
                    $role->add_cap($cap);
                } elseif (!$want && $role->has_cap($cap)) {
                    $role->remove_cap($cap);
                }
            }
        }
        // Capabilities de monitoramento/terminal dependem de "ver": quem pode abrir o terminal precisa do painel.
        foreach (wp_roles()->role_objects as $roleName => $role) {
            if ($roleName !== 'administrator' && $role->has_cap(C::TERMINAL) && !$role->has_cap(C::VIEW)) {
                $role->add_cap(C::VIEW);
            }
        }
    }

    public static function recheck()
    {
        self::guard(C::MANAGE_SETTINGS, 'cnm_recheck');
        Requirements::clearCache();
        View::flash('success', __('Requisitos verificados novamente.', 'cisco-network-manager'));
        self::redirect('cnm-settings', ['tab' => 'requirements']);
    }

    // ------------------------------------------------------------------ comum

    /** Login + capability + IP + método POST + nonce (check_admin_referer encerra com 403 se falhar). */
    private static function guard($cap, $nonceAction)
    {
        Logger::log('admin.attempt', ['status' => 'pending', 'result_summary' => (string) $nonceAction]);
        if (!is_user_logged_in() || !current_user_can($cap)) {
            Logger::log('admin.denied', ['status' => 'denied', 'result_summary' => (string) $nonceAction]);
            wp_die(esc_html__('Você não tem permissão para esta operação.', 'cisco-network-manager'), 403);
        }
        if (!IpGuard::clientAllowed()) {
            wp_die(esc_html__('Seu endereço IP não está autorizado.', 'cisco-network-manager'), 403);
        }
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Método não permitido.', 'cisco-network-manager'), 405);
        }
        check_admin_referer($nonceAction);
    }

    private static function redirect($page, array $args = [])
    {
        wp_safe_redirect(View::url($page, $args));
        exit;
    }
}
