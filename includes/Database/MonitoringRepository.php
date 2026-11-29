<?php
/**
 * Coletas de monitoramento (cisco_monitoring). Valores ausentes ficam NULL:
 * nem todos os modelos fornecem os mesmos indicadores.
 */

namespace CiscoNM\Database;

final class MonitoringRepository
{
    private static function t()
    {
        return Schema::table('monitoring');
    }

    public static function insert($routerId, $cpu, $memory, $uptimeSeconds, array $interfaces)
    {
        global $wpdb;
        return (bool) $wpdb->insert(self::t(), [
            'router_id' => (int) $routerId, 'cpu_usage' => $cpu, 'memory_usage' => $memory, 'uptime' => $uptimeSeconds,
            'interfaces_status' => wp_json_encode($interfaces), 'collected_at' => Schema::now(),
        ]);
    }

    /**
     * @param int $sinceSeconds Janela (segundos) até agora
     * @return array[] ordenado do mais antigo ao mais recente (reduzido a ~$maxPoints pontos)
     */
    public static function series($routerId, $sinceSeconds, $maxPoints = 400)
    {
        global $wpdb;
        $since = gmdate('Y-m-d H:i:s', time() - (int) $sinceSeconds);
        $rows  = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT collected_at, cpu_usage, memory_usage, uptime, interfaces_status FROM ' . self::t() . ' WHERE router_id = %d AND collected_at >= %s ORDER BY collected_at ASC', // phpcs:ignore WordPress.DB.PreparedSQL
            (int) $routerId,
            $since
        ), ARRAY_A);
        if (count($rows) > $maxPoints) {
            $step = (int) ceil(count($rows) / $maxPoints);
            $rows = array_values(array_filter($rows, static function ($r, $i) use ($step) {
                return $i % $step === 0;
            }, ARRAY_FILTER_USE_BOTH));
        }
        return $rows;
    }

    /** Última coleta de cada equipamento (router_id => linha). */
    public static function latestAll()
    {
        global $wpdb;
        $t   = self::t();
        $sql = "SELECT m.* FROM {$t} m INNER JOIN (SELECT router_id, MAX(collected_at) AS mc FROM {$t} GROUP BY router_id) x
                ON x.router_id = m.router_id AND x.mc = m.collected_at"; // phpcs:ignore WordPress.DB.PreparedSQL
        $out = [];
        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $r) { // phpcs:ignore WordPress.DB.PreparedSQL
            $out[(int) $r['router_id']] = $r;
        }
        return $out;
    }

    public static function purgeOlderThan($days)
    {
        global $wpdb;
        $cut = gmdate('Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::t() . ' WHERE collected_at < %s', $cut)); // phpcs:ignore WordPress.DB.PreparedSQL
    }
}
