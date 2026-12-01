<?php
/**
 * REST: monitoramento (séries de CPU/memória), coleta imediata e dados do dashboard.
 */

namespace CiscoNM\Rest;

use CiscoNM\Database\LogRepository;
use CiscoNM\Database\CommandAuditRepository;
use CiscoNM\Database\MonitoringRepository;
use CiscoNM\Database\RouterRepository;
use CiscoNM\Database\SessionRepository;
use CiscoNM\Services\Monitor;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\Lock;
use CiscoNM\Support\RateLimiter;

final class MonitoringController extends BaseController
{
    private const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public function register()
    {
        register_rest_route(self::NS, '/monitoring/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [$this, 'series'], 'permission_callback' => $this->can(Capabilities::VIEW),
            'args' => ['id' => $this->idArg(), 'range' => ['type' => 'string', 'default' => '24h', 'enum' => array_keys(self::RANGES)]],
        ]);
        register_rest_route(self::NS, '/monitoring/(?P<id>\d+)/collect', [
            'methods' => 'POST', 'callback' => [$this, 'collect'], 'permission_callback' => $this->can(Capabilities::MANAGE_DEVICES),
            'args' => ['id' => $this->idArg()],
        ]);
        register_rest_route(self::NS, '/dashboard', [
            'methods' => 'GET', 'callback' => [$this, 'dashboard'], 'permission_callback' => $this->can(Capabilities::VIEW),
        ]);
    }

    public function series(\WP_REST_Request $req)
    {
        $router = RouterRepository::find((int) $req['id']);
        if (!$router) {
            return new \WP_Error('cnm_not_found', __('Equipamento não encontrado.', 'cisco-network-manager'), ['status' => 404]);
        }
        $rows   = MonitoringRepository::series((int) $req['id'], self::RANGES[$req['range']]);
        $points = array_map(static function ($r) {
            $if = json_decode((string) $r['interfaces_status'], true);
            return [
                't' => gmdate('c', strtotime($r['collected_at'] . ' UTC')),
                'cpu' => $r['cpu_usage'] === null ? null : (float) $r['cpu_usage'],
                'memory' => $r['memory_usage'] === null ? null : (float) $r['memory_usage'],
                'uptime' => $r['uptime'] === null ? null : (int) $r['uptime'],
                'interfaces' => is_array($if) ? $if : null,
            ];
        }, $rows);
        return $this->json(['device' => ['id' => (int) $router['id'], 'name' => $router['name']], 'range' => $req['range'], 'points' => $points]);
    }

    public function collect(\WP_REST_Request $req)
    {
        $router = RouterRepository::find((int) $req['id']);
        if (!$router) {
            return new \WP_Error('cnm_not_found', __('Equipamento não encontrado.', 'cisco-network-manager'), ['status' => 404]);
        }
        if (!Lock::acquire('router_' . $router['id'], 90)) {
            return new \WP_Error('cnm_busy', __('Já existe uma operação em andamento neste equipamento.', 'cisco-network-manager'), ['status' => 409]);
        }
        try {
            @set_time_limit(90);
            $r = Monitor::collect($router);
        } finally {
            Lock::release('router_' . $router['id']);
        }
        return $this->json($r);
    }

    public function dashboard()
    {
        $stats     = RouterRepository::stats();
        $canLogs   = current_user_can(Capabilities::VIEW_LOGS);
        $latest    = MonitoringRepository::latestAll();
        $alerts    = [];
        $devices   = [];
        foreach (RouterRepository::all('active') as $r) {
            $id   = (int) $r['id'];
            $lock = RateLimiter::authLockRemaining($id);
            $m    = $latest[$id] ?? null;
            $devices[] = [
                'id' => $id, 'name' => $r['name'], 'ip' => $r['ip_address'], 'online' => $r['last_check_ok'] === null ? null : (bool) $r['last_check_ok'],
                'trusted' => $r['host_fingerprint'] !== '', 'cpu' => $m && $m['cpu_usage'] !== null ? (float) $m['cpu_usage'] : null,
                'memory' => $m && $m['memory_usage'] !== null ? (float) $m['memory_usage'] : null, 'last_check_at' => $r['last_check_at'],
            ];
            if ($r['last_check_ok'] !== null && (int) $r['last_check_ok'] === 0) {
                $alerts[] = ['level' => 'error', 'router' => $r['name'], 'message' => __('Sem conectividade com o equipamento.', 'cisco-network-manager'), 'since' => $r['last_check_at']];
            }
            if ($lock > 0) {
                $alerts[] = ['level' => 'warning', 'router' => $r['name'], 'message' => sprintf(__('Autenticação bloqueada por %d s após falhas.', 'cisco-network-manager'), $lock), 'since' => null];
            }
            if ($r['host_fingerprint'] === '') {
                $alerts[] = ['level' => 'info', 'router' => $r['name'], 'message' => __('Chave de host ainda não confiada.', 'cisco-network-manager'), 'since' => null];
            }
            if ($m && $m['cpu_usage'] !== null && (float) $m['cpu_usage'] >= 85) {
                $alerts[] = ['level' => 'warning', 'router' => $r['name'], 'message' => sprintf(__('CPU em %s%%.', 'cisco-network-manager'), $m['cpu_usage']), 'since' => $m['collected_at']];
            }
        }

        $fmt = static function ($rows) {
            return array_map(static function ($l) {
                return [
                    'time' => gmdate('c', strtotime($l['created_at'] . ' UTC')), 'user' => $l['user_name'] ?? '', 'router' => $l['router_name'] ?? '',
                    'operation' => $l['operation'], 'command' => $l['command'], 'status' => $l['status'], 'summary' => $l['result_summary'],
                ];
            }, $rows);
        };

        return $this->json([
            'stats' => $stats + ['sessions' => SessionRepository::liveCount()],
            'devices' => $devices,
            'alerts' => $alerts,
            'log_status_counts' => $canLogs ? LogRepository::statusCounts() : [],
            'ops_per_day' => LogRepository::operationsPerDay(7),
            'connections' => $canLogs ? $fmt(LogRepository::recent(8, ['session.open', 'session.close'])) : [],
            'operations' => $canLogs ? $fmt(LogRepository::recent(8, ['terminal.command', 'query'])) : [],
            'top_commands' => $canLogs ? CommandAuditRepository::topCommandsLast30Days() : [],
        ]);
    }
}
