<?php
/**
 * Acesso à tabela cisco_sessions. O banco guarda apenas metadados e o HASH do token:
 * recursos de conexão SSH nunca são armazenados aqui (vivem no worker).
 */

namespace CiscoNM\Database;

final class SessionRepository
{
    const LIVE = ['starting', 'active'];

    private static function t()
    {
        return Schema::table('sessions');
    }

    public static function create($userId, $routerId, $tokenHash, $clientIp)
    {
        global $wpdb;
        $now = Schema::now();
        $ok  = $wpdb->insert(self::t(), [
            'session_token_hash' => $tokenHash, 'user_id' => (int) $userId, 'router_id' => (int) $routerId,
            'session_status' => 'starting', 'client_ip' => (string) $clientIp, 'started_at' => $now, 'last_activity' => $now, 'created_at' => $now,
        ]);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    public static function find($id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::t() . ' WHERE id = %d', (int) $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return $row ?: null;
    }

    public static function findByTokenHash($hash)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::t() . ' WHERE session_token_hash = %s', (string) $hash), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return $row ?: null;
    }

    public static function update($id, array $data)
    {
        global $wpdb;
        $allowed = ['session_status', 'process_id', 'end_reason', 'last_activity', 'ended_at'];
        return $wpdb->update(self::t(), array_intersect_key($data, array_flip($allowed)), ['id' => (int) $id]) !== false;
    }

    public static function touch($id)
    {
        self::update($id, ['last_activity' => Schema::now()]);
    }

    public static function close($id, $reason)
    {
        self::update($id, ['session_status' => 'closed', 'end_reason' => substr((string) $reason, 0, 40), 'ended_at' => Schema::now()]);
    }

    /** @return int sessões vivas (opcionalmente por usuário/equipamento) */
    public static function liveCount($userId = null, $routerId = null)
    {
        global $wpdb;
        $where = ["session_status IN ('starting','active')"];
        $args  = [];
        if ($userId !== null) {
            $where[] = 'user_id = %d';
            $args[]  = (int) $userId;
        }
        if ($routerId !== null) {
            $where[] = 'router_id = %d';
            $args[]  = (int) $routerId;
        }
        $sql = 'SELECT COUNT(*) FROM ' . self::t() . ' WHERE ' . implode(' AND ', $where); // phpcs:ignore WordPress.DB.PreparedSQL
        return (int) $wpdb->get_var($args ? $wpdb->prepare($sql, $args) : $sql); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** @return array[] linhas de sessão com nome do equipamento e do usuário */
    public static function listDetailed($userId = null, $liveOnly = true, $limit = 100)
    {
        global $wpdb;
        $where = [];
        $args  = [];
        if ($liveOnly) {
            $where[] = "s.session_status IN ('starting','active')";
        }
        if ($userId !== null) {
            $where[] = 's.user_id = %d';
            $args[]  = (int) $userId;
        }
        $args[] = (int) $limit;
        $sql    = 'SELECT s.*, r.name AS router_name, r.ip_address AS router_ip, u.display_name AS user_name, u.user_login AS user_login
                   FROM ' . self::t() . ' s
                   LEFT JOIN ' . Schema::table('routers') . ' r ON r.id = s.router_id
                   LEFT JOIN ' . $wpdb->users . ' u ON u.ID = s.user_id'
                   . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY s.started_at DESC LIMIT %d'; // phpcs:ignore WordPress.DB.PreparedSQL
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    public static function deleteOlderThan($days)
    {
        global $wpdb;
        $cut = gmdate('Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::t() . " WHERE session_status NOT IN ('starting','active') AND created_at < %s", $cut)); // phpcs:ignore WordPress.DB.PreparedSQL
    }
}
