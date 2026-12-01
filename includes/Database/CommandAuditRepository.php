<?php
/** Persistência exclusiva de comandos enviados ou tentados no equipamento. */

namespace CiscoNM\Database;

use CiscoNM\Support\Redactor;

final class CommandAuditRepository
{
    private static function table() { return Schema::table('command_audit'); }

    public static function insert(array $event)
    {
        global $wpdb;
        $router = !empty($event['router_id']) ? $wpdb->get_row($wpdb->prepare('SELECT hostname,ip_address,vendor FROM ' . Schema::table('routers') . ' WHERE id=%d', (int) $event['router_id']), ARRAY_A) : null; // phpcs:ignore WordPress.DB.PreparedSQL
        $status = sanitize_key((string) ($event['status'] ?? 'ok'));
        $row = [
            'user_id' => (int) ($event['user_id'] ?? 0),
            'router_id' => (int) ($event['router_id'] ?? 0),
            'router_hostname' => substr((string) ($router['hostname'] ?? ''), 0, 100),
            'router_ip' => substr((string) ($router['ip_address'] ?? ''), 0, 191),
            'router_vendor' => substr((string) ($router['vendor'] ?? ''), 0, 30),
            'session_id' => isset($event['session_id']) ? (int) $event['session_id'] : null,
            'source_log_id' => isset($event['source_log_id']) ? (int) $event['source_log_id'] : null,
            'command' => Redactor::command((string) ($event['command'] ?? '')),
            'event_type' => in_array(($event['event_type'] ?? ''), ['attempt', 'result'], true) ? $event['event_type'] : 'result',
            'category' => substr(sanitize_key((string) ($event['category'] ?? '')), 0, 20),
            'protocol' => substr(sanitize_key((string) ($event['protocol'] ?? '')), 0, 12),
            'status' => substr($status, 0, 20),
            'severity' => in_array(($event['severity'] ?? ''), ['info','low','medium','high','critical'], true) ? $event['severity'] : self::severity($status),
            'execution_time' => isset($event['execution_time']) ? max(0, (int) $event['execution_time']) : null,
            'return_code' => substr((string) ($event['return_code'] ?? ''), 0, 40),
            'error_message' => self::safeText($event['error_message'] ?? ''),
            'result_summary' => self::safeText($event['result_summary'] ?? ''),
            'client_ip' => substr((string) ($event['client_ip'] ?? ''), 0, 45),
            'created_at' => isset($event['created_at']) ? (string) $event['created_at'] : Schema::now(),
        ];
        if ($row['command'] === '') return 0;

        $lock = 'cnm_cmd_audit_' . md5(self::table());
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') return 0;
        try {
            $prev = (string) $wpdb->get_var('SELECT chain_hash FROM ' . self::table() . ' ORDER BY id DESC LIMIT 1'); // phpcs:ignore WordPress.DB.PreparedSQL
            $row['chain_prev'] = $prev;
            ksort($row);
            $row['chain_hash'] = hash('sha256', $prev . wp_json_encode(self::canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $wpdb->insert(self::table(), $row) ? (int) $wpdb->insert_id : 0;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function safeText($value)
    {
        return substr(wp_strip_all_tags(Redactor::command((string) $value)), 0, 255);
    }

    private static function severity($status)
    {
        if (in_array($status, ['blocked','denied'], true)) return 'high';
        if (in_array($status, ['failed','error'], true)) return 'medium';
        return 'info';
    }

    private static function canonical(array $row)
    {
        foreach ($row as $key => $value) if ($value !== null) $row[$key] = (string) $value;
        return $row;
    }

    public static function query(array $filters, $page = 1, $perPage = 50)
    {
        global $wpdb;
        $where = ['1=1']; $args = [];
        foreach (['user_id' => 'a.user_id=%d', 'router_id' => 'a.router_id=%d', 'session_id' => 'a.session_id=%d'] as $key => $clause) {
            if (!empty($filters[$key])) { $where[] = $clause; $args[] = (int) $filters[$key]; }
        }
        foreach (['status' => 'a.status=%s', 'event_type' => 'a.event_type=%s', 'category' => 'a.category=%s', 'severity' => 'a.severity=%s'] as $key => $clause) {
            if (!empty($filters[$key])) { $where[] = $clause; $args[] = (string) $filters[$key]; }
        }
        if (!empty($filters['after_id'])) { $where[] = 'a.id>%d'; $args[] = (int) $filters['after_id']; }
        foreach (['from' => 'a.created_at >= %s', 'to' => 'a.created_at <= %s'] as $key => $clause) {
            if (!empty($filters[$key])) {
                $local = new \DateTimeImmutable($filters[$key] . ($key === 'from' ? ' 00:00:00' : ' 23:59:59'), function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC'));
                $where[] = $clause;
                $args[] = $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        if (!empty($filters['q'])) {
            $where[] = '(a.command LIKE %s OR a.client_ip LIKE %s OR a.router_hostname LIKE %s OR a.router_ip LIKE %s OR u.display_name LIKE %s)';
            $like = '%' . $wpdb->esc_like((string) $filters['q']) . '%';
            for ($i = 0; $i < 5; $i++) $args[] = $like;
        }
        $base = ' FROM ' . self::table() . ' a LEFT JOIN ' . $wpdb->users . ' u ON u.ID=a.user_id WHERE ' . implode(' AND ', $where);
        $totalSql = 'SELECT COUNT(*)' . $base;
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($totalSql, $args)) : $wpdb->get_var($totalSql)); // phpcs:ignore WordPress.DB.PreparedSQL
        $offset = max(0, ((int) $page - 1) * (int) $perPage);
        $direction = !empty($filters['after_id']) ? 'ASC' : 'DESC';
        $sql = 'SELECT a.*, u.display_name AS user_name' . $base . ' ORDER BY a.id ' . $direction . ' LIMIT %d OFFSET %d';
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, array_merge($args, [(int) $perPage, $offset])), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return ['rows' => $rows, 'total' => $total];
    }

    /** Hourly cached ranking of successfully executed commands from the trailing 30 days. */
    public static function topCommandsLast30Days()
    {
        $cached = get_transient('cnm_top_commands_30d');
        if (is_array($cached)) return $cached;
        global $wpdb;
        $since = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        $sql = $wpdb->prepare(
            'SELECT command, COUNT(*) AS executions FROM ' . self::table() . " WHERE event_type='result' AND status NOT IN ('blocked','pending') AND created_at >= %s GROUP BY command ORDER BY executions DESC, command ASC LIMIT 10",
            $since
        ); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = array_map(static function ($row) { return ['command' => (string) $row['command'], 'executions' => (int) $row['executions']]; }, $rows);
        set_transient('cnm_top_commands_30d', $rows, HOUR_IN_SECONDS);
        return $rows;
    }

    public static function verifyChain($limit = 5000)
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', (int) $limit), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = array_reverse($rows);
        $prev = isset($rows[0]['chain_prev']) ? (string) $rows[0]['chain_prev'] : '';
        foreach ($rows as $row) {
            $expected = (string) $row['chain_prev']; $hash = (string) $row['chain_hash'];
            unset($row['id'], $row['chain_hash']); ksort($row);
            if ($expected !== $prev || !hash_equals($hash, hash('sha256', $prev . wp_json_encode(self::canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))) return false;
            $prev = $hash;
        }
        return true;
    }

    /** Migra cópia dos eventos de comando existentes; os registros de log originais são preservados. */
    public static function migrateLegacyCommands()
    {
        if (get_option('cnm_command_audit_migrated')) return;
        global $wpdb;
        $last = 0;
        do {
            $items = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM " . Schema::table('logs') . " WHERE id>%d AND operation IN ('terminal.command','terminal.attempt','query','query.attempt','query.command') AND command IS NOT NULL AND command<>'' ORDER BY id ASC LIMIT 250", $last), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
            foreach ($items as $item) {
                $last = (int) $item['id'];
                $exists = $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE source_log_id=%d', $last)); // phpcs:ignore WordPress.DB.PreparedSQL
                if ($exists) continue;
                $result = self::insert([
                    'user_id' => $item['user_id'], 'router_id' => $item['router_id'], 'session_id' => $item['session_id'],
                    'source_log_id' => $last,
                    'command' => $item['command'], 'event_type' => strpos($item['operation'], 'attempt') !== false ? 'attempt' : 'result',
                    'category' => 'legacy', 'protocol' => $item['protocol'] ?: 'ssh', 'status' => $item['status'],
                    'execution_time' => $item['execution_time'], 'result_summary' => $item['result_summary'],
                    'error_message' => $item['error_message'], 'client_ip' => $item['client_ip'], 'created_at' => $item['created_at'],
                ]);
                if (!$result) return;
            }
        } while (count($items) === 250);
        update_option('cnm_command_audit_migrated', 1, false);
    }
}
