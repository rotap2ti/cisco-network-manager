<?php
/**
 * Gerenciamento das sessões SSH persistentes (lado WordPress).
 *
 * Cada sessão = 1 worker PHP CLI + socket Unix 0600 autenticado. O WordPress guarda só metadados e
 * o HASH do token; o token é entregue uma única vez ao navegador de quem abriu a sessão.
 * Todas as operações verificam que a sessão pertence ao usuário autenticado (anti-IDOR).
 */

namespace CiscoNM\Services;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Database\SessionRepository;
use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Session\IpcClient;
use CiscoNM\Session\Launcher;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\RateLimiter;
use CiscoNM\Support\Requirements;
use CiscoNM\Support\Runtime;
use CiscoNM\Support\Settings;

final class SessionManager
{
    /** Operações de entrada aceitas do navegador => op do worker. */
    private const INPUT_OPS = ['line' => 'line', 'help' => 'help', 'complete' => 'complete', 'raw' => 'raw', 'interrupt' => 'interrupt'];

    // ------------------------------------------------------------------ abrir

    /** @return array|\WP_Error ['token' => string, 'session' => array, 'poll_wait' => int, 'status' => array] */
    public static function open($routerId, $userId, $cols = 0, $rows = 0)
    {
        $router = RouterRepository::find($routerId);
        if (!$router || $router['status'] !== 'active') {
            return new \WP_Error('cnm_router', __('Equipamento não encontrado ou inativo.', 'cisco-network-manager'), ['status' => 404]);
        }
        if ($router['host_fingerprint'] === '') {
            return new \WP_Error('cnm_untrusted', __('A chave de host deste equipamento ainda não foi confiada. Use "Testar conexão" na tela de Equipamentos.', 'cisco-network-manager'), ['status' => 409]);
        }
        if (!DeviceService::targetAllowed($router)) {
            return new \WP_Error('cnm_target', __('O endereço deste equipamento não está na lista de destinos autorizados (Configurações > Segurança).', 'cisco-network-manager'), ['status' => 403]);
        }
        $wait = RateLimiter::authLockRemaining($routerId);
        if ($wait > 0) {
            return new \WP_Error('cnm_locked', sprintf(__('Equipamento bloqueado temporariamente por falhas de autenticação (%d s).', 'cisco-network-manager'), $wait), ['status' => 429]);
        }
        if (!RateLimiter::throttle('open:' . (int) $userId, 10, 60)) {
            return new \WP_Error('cnm_rate', __('Muitas aberturas de sessão. Aguarde um minuto.', 'cisco-network-manager'), ['status' => 429]);
        }
        $blocking = Requirements::blockingErrors();
        if ($blocking) {
            $labels = implode('; ', array_map(static function ($c) { return $c['label']; }, $blocking));
            return new \WP_Error('cnm_requirements', __('Requisitos do servidor não atendidos: ', 'cisco-network-manager') . $labels, ['status' => 503]);
        }

        self::reap();
        $s = Settings::all();
        if (SessionRepository::liveCount($userId) >= $s['max_sessions_per_user']) {
            return new \WP_Error('cnm_limit_user', __('Limite de sessões simultâneas do usuário atingido.', 'cisco-network-manager'), ['status' => 429]);
        }
        if (SessionRepository::liveCount(null, $routerId) >= $s['max_sessions_per_router']) {
            return new \WP_Error('cnm_limit_router', __('Limite de sessões simultâneas neste equipamento atingido.', 'cisco-network-manager'), ['status' => 429]);
        }
        if (SessionRepository::liveCount() >= $s['max_sessions_total']) {
            return new \WP_Error('cnm_limit_total', __('Limite global de sessões simultâneas atingido.', 'cisco-network-manager'), ['status' => 429]);
        }

        try {
            $cfg = DeviceService::connectionConfig($router);
        } catch (CredentialsException $e) {
            return new \WP_Error('cnm_creds', __('Não foi possível descriptografar as credenciais. Confira a chave de criptografia usada quando foram cadastradas; se ela foi perdida, será necessário informar as credenciais novamente.', 'cisco-network-manager'), ['status' => 500]);
        } catch (\Throwable $e) {
            return new \WP_Error('cnm_device_config', __('Falha ao preparar a conexão com o equipamento.', 'cisco-network-manager'), ['status' => 500]);
        }

        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $sid   = SessionRepository::create($userId, $routerId, $hash, IpGuard::clientIp());
        if (!$sid) {
            return new \WP_Error('cnm_db', __('Falha ao registrar a sessão.', 'cisco-network-manager'), ['status' => 500]);
        }
        Logger::log('session.open.attempt', ['user_id' => $userId, 'router_id' => $routerId, 'session_id' => $sid, 'protocol' => 'SSH', 'status' => 'pending', 'result_summary' => 'abertura de sessão iniciada']);

        try {
            $paths = Runtime::paths($sid, $hash);
            $boot  = $cfg + [
                'session_id' => $sid, 'run_dir' => Runtime::dir(), 'sock_path' => $paths['sock'], 'audit_file' => $paths['audit'],
                'ipc_secret' => Runtime::ipcSecret($sid, $hash),
                'cols' => $cols > 0 ? max(80, min(250, (int) $cols)) : $s['term_cols'],
                'rows' => $rows > 0 ? max(24, min(80, (int) $rows)) : $s['term_rows'],
                'ring_bytes' => $s['ring_bytes'], 'idle_timeout' => $s['idle_timeout'], 'abandon_timeout' => $s['abandon_timeout'],
                'max_lifetime' => $s['max_lifetime'], 'perms' => Capabilities::terminalPerms($userId),
            ];
        } catch (\Throwable $e) {
            self::fail($sid, 'runtime_error');
            return new \WP_Error('cnm_runtime', $e->getMessage(), ['status' => 500]);
        }

        $cli = Requirements::phpCli();
        $err = '';
        if (!Launcher::start($cli['path'], CNM_DIR . 'bin/session-worker.php', $boot, $err)) {
            self::fail($sid, 'launch_failed');
            return new \WP_Error('cnm_launch', $err, ['status' => 500]);
        }
        unset($boot, $cfg);

        $state = self::waitState($paths['state'], 25);
        if (($state['state'] ?? '') === 'ready') {
            SessionRepository::update($sid, ['session_status' => 'active', 'process_id' => (int) ($state['pid'] ?? 0), 'last_activity' => \CiscoNM\Database\Schema::now()]);
            RateLimiter::clearAuth($routerId);
            Logger::log('session.open', ['user_id' => $userId, 'router_id' => $routerId, 'session_id' => $sid, 'status' => 'ok', 'result_summary' => $state['prompt'] ?? '']);
            return ['token' => $token, 'session' => self::publicView(SessionRepository::find($sid), $router), 'poll_wait' => $s['poll_wait']];
        }

        // Falha: classifica, audita e limpa.
        $reason = $state['reason'] ?? 'timeout';
        $msg    = $state['error'] ?? __('O worker não respondeu a tempo. Verifique PHP CLI, extensão ssh2 e proc_open (tela Requisitos).', 'cisco-network-manager');
        if (($state['state'] ?? '') !== 'failed' && !empty($state['pid'])) {
            self::killPid((int) $state['pid']);
        }
        if ($reason === 'auth_failed') {
            RateLimiter::recordAuthFailure($routerId);
            Logger::log('auth.failure', ['user_id' => $userId, 'router_id' => $routerId, 'session_id' => $sid, 'status' => 'failed', 'result_summary' => 'Abertura de sessão']);
        } elseif ($reason === 'host_key_mismatch') {
            Logger::log('hostkey.mismatch', ['user_id' => $userId, 'router_id' => $routerId, 'session_id' => $sid, 'status' => 'blocked', 'result_summary' => $msg]);
        } else {
            Logger::log('session.open', ['user_id' => $userId, 'router_id' => $routerId, 'session_id' => $sid, 'status' => 'error', 'result_summary' => $msg]);
        }
        self::fail($sid, $reason);
        self::removeFiles($paths);
        return new \WP_Error('cnm_open_failed', $msg, ['status' => $reason === 'auth_failed' ? 401 : 502, 'reason' => $reason]);
    }

    // ------------------------------------------------------- leitura e entrada

    /** @return array|\WP_Error resposta do worker (data em base64) ou estado "fechada" */
    public static function read($token, $userId, $from, $waitSeconds, $stv)
    {
        $s = self::resolve($token, $userId);
        if (is_wp_error($s)) {
            return $s;
        }
        if (!in_array($s['session_status'], SessionRepository::LIVE, true)) {
            return self::closedPayload($s, $from);
        }
        $wait = max(0, min(20, (int) $waitSeconds));
        $r    = self::ipc($s)->call(['op' => 'read', 'from' => (int) $from, 'wait_ms' => $wait * 1000, 'stv' => (int) $stv, 'max' => 131072], $wait + 5);

        if (empty($r['ok'])) {
            if (in_array($r['error'] ?? '', ['unreachable', 'timeout'], true) && !self::workerAlive($s)) {
                self::finalize($s, 'worker_gone');
                return self::closedPayload(SessionRepository::find($s['id']), $from);
            }
            return new \WP_Error('cnm_ipc', __('Falha ao comunicar com a sessão.', 'cisco-network-manager'), ['status' => 502]);
        }

        self::touchThrottled($s);
        if (($r['st']['state'] ?? '') === 'closed') {
            self::finalize($s, (string) ($r['st']['reason'] ?: 'closed'));
        }
        return $r;
    }

    /** @return array|\WP_Error */
    public static function input($token, $userId, $type, array $payload)
    {
        $s = self::resolve($token, $userId);
        if (is_wp_error($s)) {
            return $s;
        }
        if (!in_array($s['session_status'], SessionRepository::LIVE, true)) {
            return new \WP_Error('cnm_closed', __('Sessão encerrada.', 'cisco-network-manager'), ['status' => 410]);
        }
        if (!isset(self::INPUT_OPS[$type])) {
            return new \WP_Error('cnm_bad_op', __('Operação inválida.', 'cisco-network-manager'), ['status' => 400]);
        }
        if (!user_can($userId, Capabilities::TERMINAL)) {
            self::close($s, 'permission_revoked');
            return new \WP_Error('cnm_forbidden', __('Permissão revogada: sessão encerrada.', 'cisco-network-manager'), ['status' => 403]);
        }

        if ($type === 'line' && !empty($payload['favorite_id'])) {
            $fav = FavoriteRepository::find((int) $payload['favorite_id']);
            $router = RouterRepository::find((int) $s['router_id']);
            $allowed = false;
            foreach (FavoriteRepository::forUser($userId) as $available) { if ((int) $available['id'] === (int) $payload['favorite_id']) { $allowed = true; break; } }
            $favoriteLines = $fav ? preg_split('/\\r\\n|\\r|\\n/', (string) $fav['command']) : [];
            $lineAllowed = false;
            foreach ($favoriteLines as $favoriteLine) { if (trim($favoriteLine) === trim((string) ($payload['line'] ?? ''))) { $lineAllowed = true; break; } }
            if (!$fav || !$router || !$allowed || !$lineAllowed || (!empty($fav['device_type']) && $fav['device_type'] !== $router['device_type'])) {
                return new \WP_Error('cnm_favorite_type', __('Este favorito não é compatível com o equipamento da sessão.', 'cisco-network-manager'), ['status' => 403]);
            }
        }

        $req = ['op' => self::INPUT_OPS[$type]];
        if ($type === 'line' || $type === 'help' || $type === 'complete') {
            $line = isset($payload['line']) ? (string) $payload['line'] : '';
            if (strlen($line) > 600) {
                return new \WP_Error('cnm_bad_line', __('Linha longa demais.', 'cisco-network-manager'), ['status' => 400]);
            }
            $req['line'] = $line;
            if ($type === 'line') {
                // Capabilities reavaliadas a cada linha: revogar um perfil vale na hora, sem esperar a sessão acabar.
                $req['perms'] = Capabilities::terminalPerms($userId);
            }
        } elseif ($type === 'raw') {
            $req['data'] = substr(isset($payload['data']) ? (string) $payload['data'] : '', 0, 256);
        }

        $r = self::ipc($s)->call($req, 8);
        if (empty($r['ok']) && in_array($r['error'] ?? '', ['unreachable', 'timeout'], true)) {
            if (!self::workerAlive($s)) {
                self::finalize($s, 'worker_gone');
            }
            return new \WP_Error('cnm_ipc', __('Falha ao comunicar com a sessão.', 'cisco-network-manager'), ['status' => 502]);
        }
        return $r;
    }

    // ---------------------------------------------------------------- encerrar

    /** Encerra a sessão (dono ou administrador). */
    public static function close(array $session, $reason = 'user')
    {
        if (!in_array($session['session_status'], SessionRepository::LIVE, true)) {
            return;
        }
        $r = self::ipc($session)->call(['op' => 'close'], 4);
        if (empty($r['ok'])) {
            $state = self::readState($session);
            if (!empty($state['pid'])) {
                self::killPid((int) $state['pid']);
            } elseif (!empty($session['process_id'])) {
                self::killPid((int) $session['process_id']);
            }
        } else {
            usleep(150000); // dá tempo ao worker de gravar o evento "close" na auditoria
        }
        self::finalize($session, $reason);
    }

    /** Encerra uma sessão pelo token do dono. @return true|\WP_Error */
    public static function closeByToken($token, $userId)
    {
        $s = self::resolve($token, $userId);
        if (is_wp_error($s)) {
            return $s;
        }
        self::close($s, 'user');
        return true;
    }

    /** Marca como encerrada, importa a auditoria pendente e registra o log (idempotente). */
    private static function finalize(array $session, $reason)
    {
        $fresh = SessionRepository::find($session['id']);
        if (!$fresh || !in_array($fresh['session_status'], SessionRepository::LIVE, true)) {
            return;
        }
        self::ingestAudit($fresh);
        SessionRepository::close($fresh['id'], $reason);
        $started = strtotime($fresh['started_at'] . ' UTC');
        Logger::log('session.close', [
            'user_id' => (int) $fresh['user_id'], 'router_id' => (int) $fresh['router_id'], 'session_id' => (int) $fresh['id'],
            'status' => 'ok', 'execution_time' => max(0, (time() - $started)) * 1000, 'result_summary' => $reason,
        ]);
        self::removeFiles(Runtime::paths($fresh['id'], $fresh['session_token_hash']), true);
    }

    private static function fail($sid, $reason)
    {
        SessionRepository::update($sid, ['session_status' => 'failed', 'end_reason' => substr((string) $reason, 0, 40), 'ended_at' => \CiscoNM\Database\Schema::now()]);
    }

    // ----------------------------------------------------------- manutenção

    /** Encerra sessões cujo worker morreu e remove arquivos órfãos. Chamado por cron e oportunisticamente. */
    public static function reap()
    {
        foreach (SessionRepository::listDetailed(null, true, 500) as $s) {
            $age = time() - strtotime($s['started_at'] . ' UTC');
            if ($s['session_status'] === 'starting' && $age > 60) {
                self::fail($s['id'], 'start_timeout');
                continue;
            }
            if ($s['session_status'] === 'active' && !self::workerAlive($s)) {
                self::finalize($s, 'worker_gone');
            }
        }
    }

    public static function housekeeping()
    {
        self::reap();
        Runtime::purge(86400);
        \CiscoNM\Database\LogRepository::purgeOlderThan((int) Settings::get('log_retention_days'));
        \CiscoNM\Database\MonitoringRepository::purgeOlderThan((int) Settings::get('monitor_retention_days'));
        SessionRepository::deleteOlderThan((int) Settings::get('log_retention_days'));
    }

    /** Encerra TODAS as sessões vivas (desativação do plugin). */
    public static function closeAll($reason = 'plugin_deactivated')
    {
        foreach (SessionRepository::listDetailed(null, true, 1000) as $s) {
            self::close($s, $reason);
        }
    }

    // --------------------------------------------------------------- consulta

    /** Sessões para exibição (admin vê todas; demais, as próprias). */
    public static function listFor($userId, $all, $liveOnly = true)
    {
        return SessionRepository::listDetailed($all ? null : (int) $userId, $liveOnly, 100);
    }

    public static function publicView(array $s, ?array $router = null)
    {
        return [
            'id' => (int) $s['id'], 'router_id' => (int) $s['router_id'], 'router_name' => $router ? $router['name'] : ($s['router_name'] ?? ''),
            'status' => $s['session_status'], 'started_at' => $s['started_at'], 'last_activity' => $s['last_activity'],
        ];
    }

    // ---------------------------------------------------------------- internos

    /** @return array|\WP_Error linha da sessão se (e somente se) pertencer ao usuário */
    private static function resolve($token, $userId)
    {
        $token = (string) $token;
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return new \WP_Error('cnm_session', __('Sessão inválida.', 'cisco-network-manager'), ['status' => 404]);
        }
        $row = SessionRepository::findByTokenHash(hash('sha256', $token));
        if (!$row) {
            return new \WP_Error('cnm_session', __('Sessão inválida.', 'cisco-network-manager'), ['status' => 404]);
        }
        if ((int) $row['user_id'] !== (int) $userId) {
            Logger::log('session.denied', ['user_id' => $userId, 'router_id' => (int) $row['router_id'], 'session_id' => (int) $row['id'], 'status' => 'denied', 'result_summary' => 'Tentativa de acesso à sessão de outro usuário']);
            return new \WP_Error('cnm_session', __('Sessão inválida.', 'cisco-network-manager'), ['status' => 404]);
        }
        return $row;
    }

    private static function ipc(array $s)
    {
        $paths = Runtime::paths($s['id'], $s['session_token_hash']);
        return new IpcClient($paths['sock'], Runtime::ipcSecret($s['id'], $s['session_token_hash']));
    }

    private static function readState(array $s)
    {
        $paths = Runtime::paths($s['id'], $s['session_token_hash']);
        $json  = is_file($paths['state']) ? @file_get_contents($paths['state']) : '';
        $data  = json_decode((string) $json, true);
        return is_array($data) ? $data : [];
    }

    private static function waitState($path, $timeout)
    {
        $deadline = microtime(true) + $timeout;
        $last     = [];
        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                $data = json_decode((string) @file_get_contents($path), true);
                if (is_array($data)) {
                    $last = $data;
                    if (in_array($data['state'] ?? '', ['ready', 'failed', 'closed'], true)) {
                        return $data;
                    }
                }
            }
            usleep(100000);
        }
        return $last + ['state' => 'timeout', 'reason' => 'timeout'];
    }

    private static function workerAlive(array $s)
    {
        $r = self::ipc($s)->call(['op' => 'status'], 2);
        return !empty($r['ok']) || ($r['error'] ?? '') === 'unauthorized';
    }

    private static function closedPayload($s, $from)
    {
        return [
            'ok' => true, 'from' => (int) $from, 'next' => (int) $from, 'data' => '', 'dropped' => false,
            'st' => ['state' => 'closed', 'input' => 'closed', 'mode' => 'other', 'prompt' => '', 'seq' => (int) $from, 'stv' => PHP_INT_MAX, 'reason' => (string) ($s['end_reason'] ?? 'closed')],
        ];
    }

    private static function touchThrottled(array $s)
    {
        $last = strtotime($s['last_activity'] . ' UTC');
        if ((time() - $last) >= 10) {
            SessionRepository::touch($s['id']);
            self::ingestAudit($s);
        }
    }

    /** Importa eventos de auditoria gravados pelo worker para cisco_logs. */
    private static function ingestAudit(array $s)
    {
        try {
            $file = Runtime::paths($s['id'], $s['session_token_hash'])['audit'];
        } catch (\Throwable $e) {
            return;
        }
        if (!is_file($file)) {
            return;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.proc';
        if (!@rename($file, $tmp)) {
            return;
        }
        $auditLines = (array) file($tmp, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $successfulCommands = [];
        foreach ($auditLines as $auditLine) {
            $auditEvent = json_decode($auditLine, true);
            if (is_array($auditEvent) && ($auditEvent['ev'] ?? '') === 'command' && !empty($auditEvent['ok']) && ($auditEvent['status'] ?? '') === 'ok') {
                $command = (string) ($auditEvent['cmd'] ?? '');
                $successfulCommands[$command] = isset($successfulCommands[$command]) ? $successfulCommands[$command] + 1 : 1;
            }
        }
        foreach ($auditLines as $line) {
            $e = json_decode($line, true);
            if (!is_array($e) || !isset($e['ev'])) {
                continue;
            }
            $base = ['user_id' => (int) $s['user_id'], 'router_id' => (int) $s['router_id'], 'session_id' => (int) $s['id'], 'client_ip' => $s['client_ip'], 'protocol' => 'SSH', 'created_at' => gmdate('Y-m-d H:i:s', (int) ($e['t'] ?? time()))];
            if ($e['ev'] === 'command_attempt') {
                $command = (string) ($e['cmd'] ?? '');
                if (!empty($successfulCommands[$command])) {
                    $successfulCommands[$command]--;
                    $saved = true;
                } else {
                    $saved = CommandAuditor::record($base + ['command' => $command, 'event_type' => 'attempt', 'category' => (string) ($e['cat'] ?? ''), 'status' => 'pending']);
                }
            } elseif ($e['ev'] === 'command') {
                $ok     = !empty($e['ok']);
                $status = !$ok ? 'blocked' : (in_array(($e['status'] ?? ''), ['interrupted', 'failed', 'error'], true) ? $e['status'] : 'ok');
                $saved = CommandAuditor::record($base + [
                    'command' => (string) ($e['cmd'] ?? ''), 'event_type' => $ok ? 'result' : 'attempt', 'category' => (string) ($e['cat'] ?? ''), 'status' => $status,
                    'execution_time' => isset($e['ms']) ? (int) $e['ms'] : null,
                    'error_message' => (!$ok || ($e['status'] ?? '') === 'error') ? (string) ($e['reason'] ?? '') : '',
                    'result_summary' => !$ok ? 'comando bloqueado pela política' : 'resultado registrado',
                ]);
            } elseif ($e['ev'] === 'dialog_input') {
                Logger::log('session.interactive_input', $base + ['status' => 'ok', 'result_summary' => 'entrada interativa (conteúdo não registrado)']);
                $saved = true;
            } else {
                $saved = true;
            }
            if (!$saved) @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        }
        @unlink($tmp);
    }

    private static function removeFiles(array $paths, $keepAudit = false)
    {
        foreach (['sock', 'state'] as $k) {
            if (isset($paths[$k]) && is_file($paths[$k])) {
                @unlink($paths[$k]);
            }
        }
        if (!$keepAudit && isset($paths['audit']) && is_file($paths['audit'])) {
            @unlink($paths['audit']);
        }
    }

    /** Envia SIGTERM somente se o PID realmente for um worker deste plugin (evita PID reutilizado). */
    private static function killPid($pid)
    {
        if ($pid <= 1 || !function_exists('posix_kill')) {
            return;
        }
        $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');
        if ($cmdline !== false && strpos($cmdline, 'session-worker.php') !== false) {
            @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
        }
    }
}
