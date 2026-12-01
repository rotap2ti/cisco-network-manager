<?php
/**
 * Monitoramento periódico (WP-Cron): disponibilidade, CPU, memória, uptime e resumo de interfaces.
 *
 * Nem todos os modelos fornecem os mesmos indicadores: o que não puder ser lido é gravado como NULL.
 */

namespace CiscoNM\Services;

use CiscoNM\Database\MonitoringRepository;
use CiscoNM\Database\RouterRepository;
use CiscoNM\Parsers\CiscoParser as P;
use CiscoNM\Ssh\CliSession;
use CiscoNM\Ssh\Connection;
use CiscoNM\Ssh\SshException;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\Lock;
use CiscoNM\Support\RateLimiter;
use CiscoNM\Support\Runtime;
use CiscoNM\Support\Settings;

final class Monitor
{
    /** Chamado pelo WP-Cron: coleta os equipamentos que estão "vencidos" dentro de um orçamento de tempo. */
    public static function cron()
    {
        @set_time_limit(120);
        $deadline = time() + 50;
        $interval = max(1, (int) Settings::get('monitor_interval')) * 60;

        foreach (RouterRepository::dueForMonitoring(100) as $router) {
            if (time() > $deadline) {
                break;
            }
            if (!empty($router['last_check_at']) && strtotime($router['last_check_at'] . ' UTC') > (time() - $interval + 15)) {
                continue;
            }
            if (!Lock::acquire('router_' . $router['id'], 90)) {
                continue;
            }
            try {
                self::collect($router);
            } finally {
                Lock::release('router_' . $router['id']);
            }
        }
    }

    /**
     * Coleta imediata de um equipamento.
     *
     * @return array{ok:bool,error?:string,cpu?:?float,memory?:?float,uptime?:?int}
     */
    public static function collect(array $router)
    {
        $id = (int) $router['id'];

        if (!DeviceService::targetAllowed($router)) {
            return ['ok' => false, 'error' => 'target_denied']; // nem sequer sonda a porta
        }
        if (!self::tcpOpen($router['ip_address'], (int) $router['port'])) {
            RouterRepository::markCheck($id, false);
            return ['ok' => false, 'error' => 'unreachable'];
        }
        RouterRepository::markCheck($id, true); // alcançável; a coleta SSH pode falhar por outro motivo

        if ($router['host_fingerprint'] === '') {
            return ['ok' => false, 'error' => 'untrusted'];
        }
        if (RateLimiter::authLockRemaining($id) > 0) {
            return ['ok' => false, 'error' => 'locked'];
        }

        $cpu = $mem = $uptime = null;
        $ifaces = ['total' => 0, 'up' => 0, 'down' => 0, 'admin_down' => 0];
        try {
            $cfg  = DeviceService::connectionConfig($router);
            $conn = new Connection($cfg + ['runtime_dir' => self::runtimeDir()]);
            $conn->connect();
            $cli = new CliSession($conn, $cfg['enable_secret']);
            $cli->setAuditContext(['user_id' => 0, 'router_id' => $id, 'protocol' => 'ssh', 'category' => 'monitoring']);
            $cli->start();

            $cpuData = P::cpu(self::tryRun($cli, 'show processes cpu | include CPU utilization'));
            $cpu     = $cpuData ? (float) $cpuData['one_min'] : null;

            foreach (['show processes memory | include Pool Total', 'show memory statistics', 'show processes memory platform | include System memory'] as $cmd) {
                $m = P::memory(self::tryRun($cli, $cmd));
                if ($m) {
                    $mem = (float) $m['percent'];
                    break;
                }
            }
            $uptime = P::uptimeToSeconds(self::tryRun($cli, 'show version | include uptime is'));
            $ifaces = P::interfaceSummary(P::interfacesBrief(self::tryRun($cli, 'show ip interface brief')));
            $cli->close();
        } catch (SshException $e) {
            if ($e->reason() === 'auth_failed') {
                RateLimiter::recordAuthFailure($id);
                Logger::log('auth.failure', ['user_id' => 0, 'router_id' => $id, 'status' => 'failed', 'result_summary' => 'Monitoramento']);
            } elseif ($e->reason() === 'host_key_mismatch') {
                Logger::log('hostkey.mismatch', ['user_id' => 0, 'router_id' => $id, 'status' => 'blocked', 'result_summary' => $e->getMessage()]);
            } else {
                Logger::log('monitor.collect', ['user_id' => 0, 'router_id' => $id, 'status' => 'error', 'result_summary' => $e->getMessage()]);
            }
            return ['ok' => false, 'error' => $e->reason()];
        } catch (\Throwable $e) {
            Logger::log('monitor.collect', ['user_id' => 0, 'router_id' => $id, 'status' => 'error', 'result_summary' => 'Credenciais ilegíveis']);
            return ['ok' => false, 'error' => 'credentials'];
        }

        RateLimiter::clearAuth($id);
        MonitoringRepository::insert($id, $cpu, $mem, $uptime, $ifaces);
        return ['ok' => true, 'cpu' => $cpu, 'memory' => $mem, 'uptime' => $uptime];
    }

    /** Executa um comando opcional: indisponível/não suportado vira string vazia. */
    private static function tryRun(CliSession $cli, $command)
    {
        try {
            $out = $cli->run($command, 25);
        } catch (SshException $e) {
            if ($e->reason() === 'closed') {
                throw $e;
            }
            return '';
        }
        return QueryService::isUnsupported($out) ? '' : $out;
    }

    private static function tcpOpen($ip, $port)
    {
        $host = IpGuard::isValidIp($ip) && strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
        $fp   = @stream_socket_client('tcp://' . $host . ':' . (int) $port, $errno, $errstr, 3);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    private static function runtimeDir()
    {
        try {
            return Runtime::dir();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
