<?php
/**
 * Log de auditoria (cisco_logs). Comandos chegam já mascarados (Redactor); nunca há senhas aqui.
 */

namespace CiscoNM\Database;

final class LogRepository
{
    private static function t()
    {
        return Schema::table('logs');
    }

    public static function insert(array $e)
    {
        global $wpdb;
        $router = !empty($e['router_id']) ? $wpdb->get_row($wpdb->prepare('SELECT hostname,ip_address,vendor FROM ' . Schema::table('routers') . ' WHERE id=%d', (int) $e['router_id']), ARRAY_A) : null; // phpcs:ignore WordPress.DB.PreparedSQL
        $row = [
            'user_id'        => (int) ($e['user_id'] ?? 0),
            'router_id'      => (int) ($e['router_id'] ?? 0),
            'router_hostname'=> substr((string) ($router['hostname'] ?? ''), 0, 100),
            'router_ip'      => substr((string) ($router['ip_address'] ?? ''), 0, 191),
            'router_vendor'  => substr((string) ($router['vendor'] ?? ''), 0, 30),
            'session_id'     => isset($e['session_id']) ? (int) $e['session_id'] : null,
            'operation'      => substr((string) $e['operation'], 0, 40),
            'command'        => isset($e['command']) ? (string) $e['command'] : null,
            'status'         => substr((string) ($e['status'] ?? 'ok'), 0, 20),
            'execution_time' => isset($e['execution_time']) ? max(0, (int) $e['execution_time']) : null,
            'result_summary' => substr((string) ($e['result_summary'] ?? ''), 0, 255),
            'client_ip'      => substr((string) ($e['client_ip'] ?? ''), 0, 45),
            'protocol'       => substr((string) ($e['protocol'] ?? ''), 0, 12),
            'severity'       => in_array(($e['severity'] ?? ''), ['info', 'low', 'medium', 'high', 'critical'], true) ? $e['severity'] : self::severity($e),
            'return_code'    => substr((string) ($e['return_code'] ?? ''), 0, 40),
            'error_message'  => substr((string) ($e['error_message'] ?? ''), 0, 255),
            'created_at'     => isset($e['created_at']) ? (string) $e['created_at'] : Schema::now(),
        ];
        // Serialize append operations so concurrent requests cannot fork the chain.
        $lock = 'cnm_audit_' . md5(self::t());
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));
        if ((string) $locked !== '1') {
            return 0;
        }
        try {
            $prev = (string) $wpdb->get_var('SELECT chain_hash FROM ' . self::t() . ' ORDER BY id DESC LIMIT 1'); // phpcs:ignore WordPress.DB.PreparedSQL
            $row['chain_prev'] = $prev;
            ksort($row);
            $row['chain_hash'] = hash('sha256', $prev . wp_json_encode(self::canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $wpdb->insert(self::t(), $row) ? (int) $wpdb->insert_id : 0;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function severity(array $e)
    {
        if (in_array(($e['status'] ?? ''), ['denied', 'blocked'], true)) return 'high';
        if (in_array(($e['status'] ?? ''), ['failed', 'error'], true)) return 'medium';
        if (strpos((string) ($e['operation'] ?? ''), 'delete') !== false || strpos((string) ($e['operation'] ?? ''), 'kill') !== false) return 'high';
        return 'info';
    }

    public static function verifyChain($limit = 5000)
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::t() . ' ORDER BY id DESC LIMIT %d', (int) $limit), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = array_reverse($rows);
        $prev = isset($rows[0]['chain_prev']) ? (string) $rows[0]['chain_prev'] : '';
        foreach ($rows as $row) {
            $expectedPrev = (string) $row['chain_prev'];
            $hash = (string) $row['chain_hash'];
            unset($row['id'], $row['chain_hash']);
            ksort($row);
            if ($expectedPrev !== $prev || !hash_equals($hash, hash('sha256', $prev . wp_json_encode(self::canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))) {
                return false;
            }
            $prev = $hash;
        }
        return true;
    }

    private static function canonical(array $row)
    {
        foreach ($row as $key => $value) if ($value !== null) $row[$key] = (string) $value;
        return $row;
    }

    /** Hashes preexisting events once when the schema gains chain columns. */
    public static function backfillChain()
    {
        global $wpdb;
        $table = self::t(); $last = 0; $prev = '';
        do {
            $batch = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id > %d ORDER BY id ASC LIMIT 500', $last), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
            foreach ($batch as $row) {
                $last = (int) $row['id'];
                $stored = (string) ($row['chain_hash'] ?? '');
                if ($stored !== '') { $prev = $stored; continue; }
                if ((int) $row['router_id'] > 0) {
                    $device = $wpdb->get_row($wpdb->prepare('SELECT hostname,ip_address,vendor FROM ' . Schema::table('routers') . ' WHERE id=%d', (int) $row['router_id']), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
                    if ($device) { $row['router_hostname'] = $device['hostname']; $row['router_ip'] = $device['ip_address']; $row['router_vendor'] = $device['vendor']; }
                }
                unset($row['id'], $row['chain_hash']);
                $row['chain_prev'] = $prev;
                ksort($row);
                $hash = hash('sha256', $prev . wp_json_encode(self::canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $wpdb->update($table, ['router_hostname' => $row['router_hostname'], 'router_ip' => $row['router_ip'], 'router_vendor' => $row['router_vendor'], 'chain_prev' => $prev, 'chain_hash' => $hash], ['id' => $last]);
                $prev = $hash;
            }
        } while (count($batch) === 500);
    }

    /**
     * @param array $f router_id, user_id, operation, status, from (Y-m-d), to (Y-m-d), q
     * @return array{rows:array[],total:int}
     */
    public static function query(array $f, $page = 1, $perPage = 50)
    {
        global $wpdb;
        $where = ['1=1'];
        $args  = [];
        foreach (['router_id' => 'l.router_id = %d', 'user_id' => 'l.user_id = %d', 'session_id' => 'l.session_id = %d'] as $k => $clause) {
            if (!empty($f[$k])) {
                $where[] = $clause;
                $args[]  = (int) $f[$k];
            }
        }
        if (!empty($f['severity'])) { $where[] = 'l.severity = %s'; $args[] = (string) $f['severity']; }
        foreach (['operation' => 'l.operation = %s', 'status' => 'l.status = %s'] as $k => $clause) {
            if (!empty($f[$k])) {
                $where[] = $clause;
                $args[]  = (string) $f[$k];
            }
        }
        if (!empty($f['from'])) {
            $where[] = 'l.created_at >= %s';
            $args[]  = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to'])) {
            $where[] = 'l.created_at <= %s';
            $args[]  = $f['to'] . ' 23:59:59';
        }
        if (!empty($f['q'])) {
            $where[] = '(l.command LIKE %s OR l.client_ip LIKE %s OR l.result_summary LIKE %s OR r.name LIKE %s OR r.ip_address LIKE %s OR u.display_name LIKE %s)';
            $args[]  = '%' . $wpdb->esc_like((string) $f['q']) . '%';
            for ($i = 0; $i < 5; $i++) $args[] = '%' . $wpdb->esc_like((string) $f['q']) . '%';
        }
        $whereSql = implode(' AND ', $where);

        $countSql = 'SELECT COUNT(*) FROM ' . self::t() . ' l LEFT JOIN ' . Schema::table('routers') . ' r ON r.id=l.router_id LEFT JOIN ' . $wpdb->users . ' u ON u.ID=l.user_id WHERE ' . $whereSql; // phpcs:ignore WordPress.DB.PreparedSQL
        $total    = (int) $wpdb->get_var($args ? $wpdb->prepare($countSql, $args) : $countSql); // phpcs:ignore WordPress.DB.PreparedSQL

        $offset = max(0, ((int) $page - 1) * (int) $perPage);
        $sql    = 'SELECT l.*, r.name AS router_name, COALESCE(NULLIF(l.router_hostname,\'\'),r.hostname) AS router_hostname, COALESCE(NULLIF(l.router_ip,\'\'),r.ip_address) AS router_ip, COALESCE(NULLIF(l.router_vendor,\'\'),r.vendor) AS router_vendor, u.display_name AS user_name
                   FROM ' . self::t() . ' l
                   LEFT JOIN ' . Schema::table('routers') . ' r ON r.id = l.router_id
                   LEFT JOIN ' . $wpdb->users . ' u ON u.ID = l.user_id
                   WHERE ' . $whereSql . ' ORDER BY l.id DESC LIMIT %d OFFSET %d'; // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, array_merge($args, [(int) $perPage, $offset])), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return ['rows' => $rows, 'total' => $total];
    }

    /** @param string[] $operations Lista exata de operações; vazio = todas */
    public static function recent($limit, array $operations = [], $status = null)
    {
        global $wpdb;
        $where = ['1=1'];
        $args  = [];
        if ($operations) {
            $where[] = 'l.operation IN (' . implode(',', array_fill(0, count($operations), '%s')) . ')';
            $args    = array_merge($args, $operations);
        }
        if ($status !== null) {
            $where[] = 'l.status = %s';
            $args[]  = $status;
        }
        $args[] = (int) $limit;
        $sql    = 'SELECT l.*, r.name AS router_name, u.display_name AS user_name
                   FROM ' . self::t() . ' l
                   LEFT JOIN ' . Schema::table('routers') . ' r ON r.id = l.router_id
                   LEFT JOIN ' . $wpdb->users . ' u ON u.ID = l.user_id
                   WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT %d'; // phpcs:ignore WordPress.DB.PreparedSQL
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** @return array<int,array{status:string,total:int}> Contagem integral dos status registrados. */
    public static function statusCounts()
    {
        global $wpdb;
        $sql = 'SELECT status, COUNT(*) AS total FROM ' . self::t() . ' GROUP BY status ORDER BY total DESC, status ASC'; // phpcs:ignore WordPress.DB.PreparedSQL
        return (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** @return array<string,int> data (Y-m-d) => quantidade de comandos/consultas */
    public static function operationsPerDay($days = 7)
    {
        global $wpdb;
        $since = gmdate('Y-m-d 00:00:00', time() - ((int) $days - 1) * DAY_IN_SECONDS);
        $sql   = $wpdb->prepare(
            'SELECT DATE(created_at) AS d, COUNT(*) AS n FROM ' . self::t() . " WHERE operation IN ('terminal.command','query') AND created_at >= %s GROUP BY DATE(created_at)", // phpcs:ignore WordPress.DB.PreparedSQL
            $since
        );
        $out = [];
        for ($i = (int) $days - 1; $i >= 0; $i--) {
            $out[gmdate('Y-m-d', time() - $i * DAY_IN_SECONDS)] = 0;
        }
        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $r) { // phpcs:ignore WordPress.DB.PreparedSQL
            $out[$r['d']] = (int) $r['n'];
        }
        return $out;
    }

    public static function purgeOlderThan($days)
    {
        global $wpdb;
        $cut = gmdate('Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::t() . ' WHERE created_at < %s', $cut)); // phpcs:ignore WordPress.DB.PreparedSQL
    }
}
