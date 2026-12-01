<?php
/**
 * Worker de sessão SSH persistente (executa em PHP CLI, fora do WordPress).
 *
 * Mantém UMA conexão ssh2 + shell aberta e expõe a sessão por um socket Unix
 * local (permissão 0600), com protocolo JSON-por-linha autenticado por segredo.
 * As requisições HTTP do WordPress são independentes, então a sessão vive aqui.
 *
 * Garantia de segurança central: no prompt, os únicos bytes enviados ao
 * equipamento são "<linha validada pela CommandPolicy>\r" (e sequências de
 * controle geradas pelo próprio worker). A linha é editada no navegador e
 * validada AQUI, no momento do envio. Fora do prompt (paginador, perguntas
 * interativas), só entrada restrita é aceita.
 *
 * Sem dependência do WordPress.
 */

namespace CiscoNM\Session;

use CiscoNM\Ssh\CliSession;
use CiscoNM\Ssh\CommandPolicy;
use CiscoNM\Ssh\Connection;
use CiscoNM\Ssh\LineEmulator;
use CiscoNM\Ssh\PromptDetector;
use CiscoNM\Ssh\SshException;
use CiscoNM\Support\Redactor;

final class Worker
{
    const QUIET        = 0.15; // s sem saída para classificar a tela
    const QUIET_DIALOG = 0.30;
    const CLOSE_GRACE  = 6;    // s mantendo o socket após encerrar (clientes leem o estado final)

    /** @var array */
    private $cfg;
    /** @var resource|null */
    private $server = null;
    /** @var resource|null */
    private $shell = null;
    /** @var CliSession|null */
    private $cli = null;
    /** @var LineEmulator */
    private $emu;
    /** @var CommandPolicy */
    private $policy;

    private $clients = [];
    private $ring = '';
    private $ringStart = 0;
    private $state = 'connecting';
    private $inputMode = 'busy';
    private $prompt = '';
    private $cliMode = CommandPolicy::MODE_OTHER;
    private $stv = 1;
    private $startedAt;
    private $lastData;
    private $lastInput;
    private $lastPoll;
    private $pendingSince = null;
    private $pendingCmd = null;
    private $running = '';
    private $op = null;
    private $suppress = false;
    private $closeReason = '';
    private $closedAt = 0;
    private $shutdown = false;

    public static function main(array $cfg)
    {
        $worker = new self($cfg);
        return $worker->run();
    }

    private function __construct(array $cfg)
    {
        $this->cfg       = $cfg;
        $this->emu       = new LineEmulator();
        $this->policy    = new CommandPolicy((array) ($cfg['perms'] ?? []));
        $this->startedAt = time();
        $this->lastData  = microtime(true);
        $this->lastInput = time();
        $this->lastPoll  = time();
    }

    public function run()
    {
        umask(0077);
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () { $this->shutdown = true; });
            pcntl_signal(SIGINT, function () { $this->shutdown = true; });
        }
        $this->writeState('connecting', ['pid' => getmypid()]);

        try {
            $this->connect();
            $this->listen();
        } catch (SshException $e) {
            $this->audit(['ev' => 'open_failed', 'reason' => $e->reason(), 'msg' => $e->getMessage()]);
            $this->writeState('failed', ['error' => $e->getMessage(), 'reason' => $e->reason(), 'fingerprint' => $e->fingerprint()]);
            $this->cleanup();
            return 1;
        } catch (\Throwable $e) {
            $this->audit(['ev' => 'open_failed', 'reason' => 'internal', 'msg' => $e->getMessage()]);
            $this->writeState('failed', ['error' => 'Erro interno do worker: ' . $e->getMessage(), 'reason' => 'internal']);
            $this->cleanup();
            return 1;
        }

        $this->state = 'ready';
        $this->writeState('ready', ['pid' => getmypid(), 'prompt' => $this->prompt]);
        $this->audit(['ev' => 'open', 'prompt' => $this->prompt]);

        try {
            $this->loop();
        } catch (\Throwable $e) {
            $this->closeSession('internal_error');
        }
        $this->cleanup();
        return 0;
    }

    // ------------------------------------------------------------------ conexão

    private function connect()
    {
        $c    = $this->cfg;
        $conn = new Connection([
            'host' => $c['host'], 'port' => $c['port'], 'username' => $c['username'], 'auth_type' => $c['auth_type'],
            'password' => $c['password'] ?? '', 'private_key' => $c['private_key'] ?? '', 'public_key' => $c['public_key'] ?? '',
            'passphrase' => $c['passphrase'] ?? '', 'expected_fingerprint' => $c['expected_fingerprint'] ?? '',
            'compat' => $c['compat'] ?? 'auto', 'connect_timeout' => 8, 'runtime_dir' => $c['run_dir'],
        ]);
        $conn->connect();

        $this->cli = new CliSession($conn, $c['enable_secret'] ?? '');
        $this->cli->setAuditCallback(function ($event) {
            $attempt = ($event['event_type'] ?? '') === 'attempt';
            return $this->audit([
                'ev' => $attempt ? 'command_attempt' : 'command', 'cmd' => (string) ($event['command'] ?? ''),
                'ok' => true,
                'cat' => (string) ($event['category'] ?? 'system'), 'status' => (string) ($event['status'] ?? 'ok'),
                'ms' => (int) ($event['execution_time'] ?? 0), 'reason' => (string) ($event['error_message'] ?? ''),
            ]);
        });
        $this->cli->start((int) $c['cols'], (int) $c['rows'], false);
        $this->shell = $this->cli->shell();

        // segredos não permanecem em memória além do necessário
        foreach (['password', 'private_key', 'public_key', 'passphrase', 'enable_secret'] as $k) {
            $this->cfg[$k] = '';
        }

        $login = $this->cli->loginOutput();
        $this->append($login);
        $this->emu->feed($login);
        $this->prompt    = $this->cli->prompt();
        $this->cliMode   = CommandPolicy::modeFromPrompt($this->prompt);
        $this->inputMode = 'prompt';
    }

    private function listen()
    {
        $sock = $this->cfg['sock_path'];
        @unlink($sock);
        $old    = umask(0177);
        $server = @stream_socket_server('unix://' . $sock, $errno, $errstr);
        umask($old);
        if (!$server) {
            throw new SshException('Não foi possível criar o socket local da sessão: ' . $errstr, 'internal');
        }
        @chmod($sock, 0600);
        stream_set_blocking($server, false);
        $this->server = $server;
    }

    // --------------------------------------------------------------- laço principal

    private function loop()
    {
        while (true) {
            $read = [];
            if (is_resource($this->shell)) {
                $read[] = $this->shell;
            }
            if (is_resource($this->server)) {
                $read[] = $this->server;
            }
            foreach ($this->clients as $c) {
                $read[] = $c['s'];
            }
            $w = $e = null;
            if (@stream_select($read, $w, $e, 0, 50000) > 0) {
                foreach ($read as $s) {
                    if ($s === $this->shell) {
                        $this->pumpShell();
                    } elseif ($s === $this->server) {
                        $this->acceptClients();
                    } else {
                        $this->pumpClient($s);
                    }
                }
            }
            $this->tick();

            if ($this->shutdown && $this->state === 'ready') {
                $this->closeSession('terminated');
            }
            if ($this->state === 'closed' && (time() - $this->closedAt) >= self::CLOSE_GRACE) {
                break;
            }
        }
    }

    private function pumpShell()
    {
        $data = fread($this->shell, 32768);
        if ($data !== false && $data !== '') {
            $this->lastData = microtime(true);
            $this->emu->feed($data);
            if (!$this->suppress) {
                $this->append($data);
            }
        }
        if (feof($this->shell)) {
            $this->closeSession('device_closed');
        }
    }

    private function tick()
    {
        $now = microtime(true);
        if ($this->state === 'ready') {
            $this->detectMode($now);
            $this->advanceOp($now);

            $idle = (int) $this->cfg['idle_timeout'];
            if ($idle > 0 && (time() - $this->lastInput) > $idle) {
                $this->closeSession('idle_timeout');
            } elseif ((time() - $this->lastPoll) > (int) $this->cfg['abandon_timeout']) {
                $this->closeSession('abandoned');
            } elseif ((time() - $this->startedAt) > (int) $this->cfg['max_lifetime']) {
                $this->closeSession('max_lifetime');
            }
        }
        $this->serveWaiters($now);

        foreach ($this->clients as $id => $c) {
            if ($c['wait'] === null && $c['deferred'] === false && ($now - $c['created']) > 5.0) {
                $this->dropClient($id);
            }
        }
    }

    /** Classifica a tela quando o equipamento fica em silêncio. */
    private function detectMode($now)
    {
        if ($this->op !== null || $this->inputMode === 'prompt') {
            return;
        }
        if ($this->pendingSince !== null && $this->lastData < $this->pendingSince && ($now - $this->pendingSince) < 8.0) {
            return; // ainda não chegou resposta ao que foi enviado
        }
        $quiet = $now - $this->lastData;
        $line  = $this->emu->lastLine();
        $kind  = PromptDetector::kind($line);

        if ($kind === 'prompt' && $quiet >= self::QUIET) {
            $this->prompt  = rtrim($line);
            $this->cliMode = CommandPolicy::modeFromPrompt($this->prompt);
            $this->finishCommand('ok');
            $this->pendingSince = null;
            $this->setMode('prompt');
        } elseif ($kind === 'more' && $quiet >= self::QUIET) {
            $this->setMode('more');
        } elseif (($kind === 'secret' || $kind === 'dialog') && $quiet >= self::QUIET_DIALOG) {
            $this->setMode($kind);
        }
        // dialog/secret só saem por envio de Enter ou interrupção (evita perder o modo durante a digitação)
    }

    private function setMode($mode)
    {
        if ($this->inputMode !== $mode) {
            $this->inputMode = $mode;
            $this->stv++;
        }
    }

    private function finishCommand($status)
    {
        if ($this->pendingCmd === null) {
            return;
        }
        $c = $this->pendingCmd;
        $this->pendingCmd = null;
        $this->audit([
            'ev' => 'command', 'cmd' => $c['cmd'], 'ok' => true, 'cat' => $c['cat'], 'mode' => $c['mode'],
            'status' => $status, 'ms' => (int) round((microtime(true) - $c['start']) * 1000),
        ]);
    }

    // ---------------------------------------------------------------- operações

    private function handle($id, $raw)
    {
        $req = json_decode($raw, true);
        if (!is_array($req) || !isset($req['op'])) {
            return $this->respond($id, ['ok' => false, 'error' => 'bad_request']);
        }
        if (!hash_equals((string) $this->cfg['ipc_secret'], (string) ($req['token'] ?? ''))) {
            return $this->respond($id, ['ok' => false, 'error' => 'unauthorized']);
        }

        switch ($req['op']) {
            case 'status':
            case 'ping':
                $this->lastPoll = time();
                return $this->respond($id, ['ok' => true, 'st' => $this->status()]);
            case 'read':
                return $this->opRead($id, $req);
            case 'close':
                $this->closeSession('user');
                return $this->respond($id, ['ok' => true, 'st' => $this->status()]);
        }
        if ($this->state !== 'ready') {
            return $this->respond($id, ['ok' => false, 'error' => 'closed', 'st' => $this->status()]);
        }
        switch ($req['op']) {
            case 'line':
                return $this->respond($id, $this->opLine($req));
            case 'help':
                return $this->opHelp($id, $req);
            case 'complete':
                return $this->opComplete($id, $req);
            case 'raw':
                return $this->respond($id, $this->opRaw($req));
            case 'interrupt':
                return $this->respond($id, $this->opInterrupt());
        }
        return $this->respond($id, ['ok' => false, 'error' => 'unknown_op']);
    }

    private function opRead($id, array $req)
    {
        $this->lastPoll = time();
        $from = max(0, (int) ($req['from'] ?? 0));
        $max  = min(262144, max(1024, (int) ($req['max'] ?? 65536)));
        $wait = min(25000, max(0, (int) ($req['wait_ms'] ?? 0))) / 1000;
        $stv  = isset($req['stv']) ? (int) $req['stv'] : -1;

        $ready = $this->ringEnd() > $from || $wait <= 0 || $this->state !== 'ready' || ($stv >= 0 && $stv !== $this->stv);
        if ($ready) {
            return $this->respond($id, $this->readResponse($from, $max));
        }
        $this->clients[$id]['wait'] = ['from' => $from, 'max' => $max, 'stv' => $stv, 'deadline' => microtime(true) + $wait];
    }

    private function opLine(array $req)
    {
        if ($this->op !== null) {
            return ['ok' => false, 'accepted' => false, 'error' => 'busy', 'st' => $this->status()];
        }
        if ($this->inputMode !== 'prompt') {
            return ['ok' => false, 'accepted' => false, 'error' => 'not_at_prompt', 'st' => $this->status()];
        }
        $line = trim((string) ($req['line'] ?? ''));
        if (isset($req['perms']) && is_array($req['perms'])) {
            // O WordPress reavalia as capabilities do usuário a cada linha: a política vigente é sempre a mais recente.
            $this->policy = new CommandPolicy([
                'admin'       => !empty($req['perms']['admin']),
                'config'      => !empty($req['perms']['config']),
                'view_config' => !empty($req['perms']['view_config']),
            ]);
        }
        $v    = $this->policy->evaluate($line, $this->cliMode);
        $this->touch();
        $shown = Redactor::command($line);

        if (!$v['allowed']) {
            $this->audit(['ev' => 'command', 'cmd' => $shown, 'ok' => false, 'cat' => $v['category'], 'reason' => $v['reason'], 'mode' => $this->cliMode]);
            $this->inject("\r" . $this->prompt . $this->printable($line) . "\r\n\x1b[31m% [CNM] Comando bloqueado: " . $v['reason'] . "\x1b[0m\r\n" . $this->prompt);
            return ['ok' => true, 'accepted' => false, 'category' => $v['category'], 'reason' => $v['reason'], 'st' => $this->status()];
        }

        // Persist the attempt before sending bytes to the device. Fail closed if evidence cannot be written.
        if (!$this->audit(['ev' => 'command_attempt', 'cmd' => $shown, 'cat' => $v['category'], 'mode' => $this->cliMode])) {
            return ['ok' => false, 'accepted' => false, 'error' => 'audit_unavailable', 'st' => $this->status()];
        }

        $this->inject("\r" . $this->prompt); // o navegador já apagou a linha digitada; o eco real vem do equipamento
        $this->resetEmulatorToPrompt();
        $this->send($line . "\r");
        $this->pendingCmd   = ['cmd' => $shown, 'cat' => $v['category'], 'mode' => $this->cliMode, 'start' => microtime(true)];
        $this->running      = $line;
        $this->pendingSince = microtime(true);
        $this->setMode('busy');
        return ['ok' => true, 'accepted' => true, 'category' => $v['category'], 'st' => $this->status()];
    }

    /** "?" : envia "<linha>?" e, depois da ajuda, limpa o buffer do equipamento e redesenha a linha local. */
    private function opHelp($id, array $req)
    {
        $line = (string) ($req['line'] ?? '');
        if ($this->op !== null || $this->inputMode !== 'prompt') {
            return $this->respond($id, ['ok' => false, 'error' => 'not_at_prompt', 'st' => $this->status()]);
        }
        if (!CommandPolicy::isCleanLine($line)) {
            return $this->respond($id, ['ok' => false, 'error' => 'invalid_line', 'st' => $this->status()]);
        }
        $this->touch();
        $this->inject("\r" . $this->prompt);
        $this->resetEmulatorToPrompt();
        $this->send($line . '?');
        $this->op = ['type' => 'help', 'phase' => 1, 'line' => $line, 'sent' => microtime(true), 'timeout' => 4.0];
        $this->setMode('busy');
        $this->respond($id, ['ok' => true, 'st' => $this->status()]);
    }

    /** Tab: pergunta ao equipamento qual seria a linha completada (saída suprimida) e responde ao navegador. */
    private function opComplete($id, array $req)
    {
        $line = (string) ($req['line'] ?? '');
        if ($this->op !== null || $this->inputMode !== 'prompt' || !CommandPolicy::isCleanLine($line)) {
            return $this->respond($id, ['ok' => false, 'error' => 'not_at_prompt', 'line' => $line, 'st' => $this->status()]);
        }
        $this->touch();
        $this->suppress = true;
        $this->resetEmulatorToPrompt();
        $this->send($line . "\t");
        $this->op = ['type' => 'complete', 'phase' => 1, 'line' => $line, 'sent' => microtime(true), 'timeout' => 1.5, 'client' => $id];
        $this->clients[$id]['deferred'] = true;
        $this->setMode('busy');
    }

    private function advanceOp($now)
    {
        if ($this->op === null) {
            return;
        }
        $op    = &$this->op;
        $quiet = $now - $this->lastData;
        $fresh = $this->lastData >= $op['sent'];
        $late  = ($now - $op['sent']) > $op['timeout'];

        if ($op['type'] === 'help') {
            if ($op['phase'] === 1 && (($fresh && $quiet >= self::QUIET && strpos($this->emu->lastLine(), $this->prompt) === 0) || $late)) {
                $this->send("\x05\x15"); // Ctrl+E, Ctrl+U: o equipamento não guarda a linha parcial
                $op['phase'] = 2;
                $op['sent']  = $now;
                $op['timeout'] = 1.5;
            } elseif ($op['phase'] === 2 && (($fresh && $quiet >= 0.12) || $late)) {
                $this->inject("\r\x1b[2K" . $this->prompt . $this->printable($op['line']));
                $this->resetEmulatorToPrompt();
                $this->op = null;
                $this->setMode('prompt');
            }
        } elseif ($op['type'] === 'complete') {
            if ($op['phase'] === 1 && (($fresh && $quiet >= self::QUIET) || $late)) {
                $cur       = $this->emu->lastLine();
                $completed = strpos($cur, $this->prompt) === 0 ? substr($cur, strlen($this->prompt)) : $op['line'];
                if (!CommandPolicy::isCleanLine($completed) || strpos($completed, $op['line']) !== 0) {
                    $completed = $op['line'];
                }
                $op['result'] = $completed;
                $this->send("\x05\x15");
                $op['phase']   = 2;
                $op['sent']    = $now;
                $op['timeout'] = 1.5;
            } elseif ($op['phase'] === 2 && (($fresh && $quiet >= 0.12) || $late)) {
                $this->suppress = false;
                $this->resetEmulatorToPrompt();
                $client = $op['client'];
                $result = $op['result'];
                $this->op = null;
                $this->setMode('prompt');
                $this->respond($client, ['ok' => true, 'line' => $result, 'st' => $this->status()]);
            }
        }
    }

    /** Entrada em paginador/perguntas: restrita, no máximo um Enter ao final. */
    private function opRaw(array $req)
    {
        $mode = $this->inputMode;
        if ($this->op !== null || !in_array($mode, ['more', 'dialog', 'secret'], true)) {
            return ['ok' => false, 'error' => 'not_accepting', 'st' => $this->status()];
        }
        $data = str_replace(["\r\n", "\n"], "\r", (string) ($req['data'] ?? ''));
        $this->touch();

        if ($mode === 'more') {
            $ch = $data === '' ? '' : $data[0];
            if (!in_array($ch, [' ', "\r", 'q', 'Q'], true)) {
                return ['ok' => true, 'sent' => 0, 'st' => $this->status()];
            }
            $this->send($ch);
            $this->pendingSince = microtime(true);
            $this->setMode('busy');
            return ['ok' => true, 'sent' => 1, 'st' => $this->status()];
        }

        if (strlen($data) > 128 || preg_match('/^(?:[\x20-\x7E\x80-\xFF]|\x08|\x7F)*\r?$/', $data) !== 1) {
            return ['ok' => true, 'sent' => 0, 'error' => 'rejected', 'st' => $this->status()];
        }
        if ($data !== '') {
            $this->send($data);
        }
        if (substr($data, -1) === "\r") {
            $this->audit(['ev' => 'dialog_input', 'secret' => $mode === 'secret', 'len' => strlen($data) - 1]);
            $this->pendingSince = microtime(true);
            $this->setMode('busy');
        }
        return ['ok' => true, 'sent' => strlen($data), 'st' => $this->status()];
    }

    private function opInterrupt()
    {
        $this->touch();
        if ($this->inputMode === 'prompt' || $this->op !== null) {
            return ['ok' => true, 'sent' => 0, 'st' => $this->status()];
        }
        // Ctrl+Shift+6 aborta ping/traceroute; Ctrl+C interrompe os demais
        $byte = preg_match('/^(?:pi|tr)/i', ltrim($this->running)) === 1 ? "\x1e" : "\x03";
        $this->send($byte);
        $this->pendingSince = microtime(true);
        $this->setMode('busy');
        return ['ok' => true, 'sent' => 1, 'st' => $this->status()];
    }

    // -------------------------------------------------------------- encerramento

    private function closeSession($reason)
    {
        if ($this->state === 'closed') {
            return;
        }
        $this->finishCommand('interrupted');
        $this->op       = null;
        $this->suppress = false;
        $this->state       = 'closed';
        $this->closeReason = $reason;
        $this->closedAt    = time();
        $this->stv++;
        $this->inject("\r\n\x1b[33m[CNM] Sessão encerrada (" . $this->reasonLabel($reason) . ").\x1b[0m\r\n");
        if ($this->cli !== null) {
            $this->cli->close();
        }
        $this->shell = null;
        $this->audit(['ev' => 'close', 'reason' => $reason]);
        $this->writeState('closed', ['reason' => $reason]);
    }

    private function reasonLabel($reason)
    {
        $map = [
            'user' => 'solicitado pelo usuário', 'idle_timeout' => 'inatividade', 'abandoned' => 'navegador desconectado',
            'max_lifetime' => 'tempo máximo de sessão', 'device_closed' => 'conexão encerrada pelo equipamento',
            'terminated' => 'finalizada pelo servidor', 'admin' => 'encerrada por um administrador',
        ];
        return $map[$reason] ?? $reason;
    }

    private function cleanup()
    {
        foreach ($this->clients as $id => $c) {
            $this->dropClient($id);
        }
        if (is_resource($this->server)) {
            fclose($this->server);
        }
        @unlink($this->cfg['sock_path']);
        if ($this->cli !== null) {
            $this->cli->close();
        }
    }

    // ------------------------------------------------------------------ IPC

    private function acceptClients()
    {
        while (($s = @stream_socket_accept($this->server, 0)) !== false) {
            stream_set_blocking($s, false);
            $this->clients[(int) $s] = ['s' => $s, 'buf' => '', 'created' => microtime(true), 'wait' => null, 'deferred' => false];
        }
    }

    private function pumpClient($s)
    {
        $id = (int) $s;
        if (!isset($this->clients[$id])) {
            return;
        }
        $data = fread($s, 65536);
        if ($data === false || $data === '') {
            if (feof($s)) {
                $this->dropClient($id);
            }
            return;
        }
        $this->clients[$id]['buf'] .= $data;
        $buf = $this->clients[$id]['buf'];
        if (($p = strpos($buf, "\n")) !== false) {
            $this->clients[$id]['buf'] = '';
            $this->handle($id, substr($buf, 0, $p));
        } elseif (strlen($buf) > 70000) {
            $this->dropClient($id);
        }
    }

    private function respond($id, array $payload)
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $s    = $this->clients[$id]['s'];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        stream_set_blocking($s, true);
        stream_set_timeout($s, 2);
        $len = strlen($json);
        for ($off = 0; $off < $len;) {
            $n = @fwrite($s, substr($json, $off));
            if ($n === false || $n === 0) {
                break;
            }
            $off += $n;
        }
        $this->dropClient($id);
    }

    private function dropClient($id)
    {
        if (isset($this->clients[$id])) {
            @fclose($this->clients[$id]['s']);
            unset($this->clients[$id]);
        }
    }

    private function serveWaiters($now)
    {
        foreach ($this->clients as $id => $c) {
            $w = $c['wait'];
            if ($w === null) {
                continue;
            }
            if ($this->ringEnd() > $w['from'] || $this->state !== 'ready' || ($w['stv'] >= 0 && $w['stv'] !== $this->stv) || $now >= $w['deadline']) {
                $this->clients[$id]['wait'] = null;
                $this->respond($id, $this->readResponse($w['from'], $w['max']));
            }
        }
    }

    // -------------------------------------------------------------- utilitários

    private function status()
    {
        return [
            'state' => $this->state, 'input' => $this->state === 'ready' ? $this->inputMode : 'closed',
            'mode' => $this->cliMode, 'prompt' => $this->prompt, 'seq' => $this->ringEnd(), 'stv' => $this->stv,
            'pid' => getmypid(), 'started' => $this->startedAt, 'last_input' => $this->lastInput, 'reason' => $this->closeReason,
        ];
    }

    private function readResponse($from, $max)
    {
        $end     = $this->ringEnd();
        $dropped = false;
        if ($from < $this->ringStart) {
            $from    = $this->ringStart;
            $dropped = true;
        }
        if ($from > $end) {
            $from = $end;
        }
        $chunk = (string) substr($this->ring, $from - $this->ringStart, $max);
        return ['ok' => true, 'from' => $from, 'next' => $from + strlen($chunk), 'data' => base64_encode($chunk), 'dropped' => $dropped, 'st' => $this->status()];
    }

    private function ringEnd()
    {
        return $this->ringStart + strlen($this->ring);
    }

    private function append($data)
    {
        $this->ring .= $data;
        $max = (int) $this->cfg['ring_bytes'];
        if (strlen($this->ring) > $max * 1.25) {
            $cut = strlen($this->ring) - $max;
            $this->ring       = (string) substr($this->ring, $cut);
            $this->ringStart += $cut;
        }
    }

    /** Texto gerado pelo próprio worker (mensagens, redesenho do prompt). */
    private function inject($text)
    {
        $this->append($text);
    }

    private function send($data)
    {
        if (!is_resource($this->shell) || @fwrite($this->shell, $data) === false) {
            $this->closeSession('device_closed');
        }
    }

    private function resetEmulatorToPrompt()
    {
        $this->emu->reset();
        $this->emu->feed($this->prompt);
    }

    private function printable($text)
    {
        return preg_replace('/[\x00-\x1F\x7F]/', '', (string) $text);
    }

    private function touch()
    {
        $this->lastInput = time();
    }

    private function statePath()
    {
        return preg_replace('/\.sock$/', '.state', $this->cfg['sock_path']);
    }

    private function writeState($state, array $extra = [])
    {
        $payload = json_encode(['state' => $state, 't' => time()] + $extra, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $path    = $this->statePath();
        $tmp     = $path . '.tmp';
        if (@file_put_contents($tmp, $payload) !== false) {
            @rename($tmp, $path);
        }
    }

    private function audit(array $event)
    {
        $event = ['t' => time(), 'sid' => (int) $this->cfg['session_id']] + $event;
        $written = @file_put_contents(
            $this->cfg['audit_file'],
            json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n",
            FILE_APPEND | LOCK_EX
        );
        return $written !== false;
    }
}
