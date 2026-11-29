<?php
/**
 * Acesso à tabela cisco_routers. Todas as consultas usam $wpdb->prepare().
 */

namespace CiscoNM\Database;

final class RouterRepository
{
    /** Colunas que o chamador pode gravar. */
    private const WRITABLE = [
        'name', 'hostname', 'ip_address', 'port', 'vendor', 'username', 'auth_type', 'password_encrypted',
        'private_key_encrypted', 'enable_password_encrypted', 'device_type', 'model', 'operating_system',
        'ssh_compat', 'host_fingerprint', 'status', 'monitor_enabled', 'notes',
    ];

    private static function t()
    {
        return Schema::table('routers');
    }

    /** @return array|null */
    public static function find($id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::t() . ' WHERE id = %d', (int) $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return $row ?: null;
    }

    /** @return array[] */
    public static function all($status = null)
    {
        global $wpdb;
        if ($status !== null) {
            $sql = $wpdb->prepare('SELECT * FROM ' . self::t() . ' WHERE status = %s ORDER BY name ASC', $status); // phpcs:ignore WordPress.DB.PreparedSQL
        } else {
            $sql = 'SELECT * FROM ' . self::t() . ' ORDER BY name ASC'; // phpcs:ignore WordPress.DB.PreparedSQL
        }
        return (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    public static function insert(array $data)
    {
        global $wpdb;
        $row = array_intersect_key($data, array_flip(self::WRITABLE));
        $row['created_at'] = Schema::now();
        $row['updated_at'] = Schema::now();
        return $wpdb->insert(self::t(), $row) ? (int) $wpdb->insert_id : 0;
    }

    public static function update($id, array $data)
    {
        global $wpdb;
        $row = array_intersect_key($data, array_flip(self::WRITABLE));
        $row['updated_at'] = Schema::now();
        return $wpdb->update(self::t(), $row, ['id' => (int) $id]) !== false;
    }

    public static function delete($id)
    {
        global $wpdb;
        return $wpdb->delete(self::t(), ['id' => (int) $id]) !== false;
    }

    public static function markCheck($id, $ok)
    {
        global $wpdb;
        $wpdb->update(self::t(), ['last_check_at' => Schema::now(), 'last_check_ok' => $ok ? 1 : 0], ['id' => (int) $id]);
    }

    /** Equipamentos ativos com monitoramento, os verificados há mais tempo primeiro. */
    public static function dueForMonitoring($limit = 50)
    {
        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT * FROM " . self::t() . " WHERE status = 'active' AND monitor_enabled = 1 AND host_fingerprint <> '' ORDER BY last_check_at IS NULL DESC, last_check_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
            (int) $limit
        );
        return (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** @return array{total:int,active:int,online:int,offline:int,unknown:int} */
    public static function stats()
    {
        global $wpdb;
        $r = $wpdb->get_row(
            'SELECT COUNT(*) AS total, SUM(status = \'active\') AS active,
                    SUM(status = \'active\' AND last_check_ok = 1) AS online,
                    SUM(status = \'active\' AND last_check_ok = 0) AS offline,
                    SUM(status = \'active\' AND last_check_ok IS NULL) AS unknown
             FROM ' . self::t(), // phpcs:ignore WordPress.DB.PreparedSQL
            ARRAY_A
        );
        return [
            'total'   => (int) ($r['total'] ?? 0), 'active' => (int) ($r['active'] ?? 0), 'online' => (int) ($r['online'] ?? 0),
            'offline' => (int) ($r['offline'] ?? 0), 'unknown' => (int) ($r['unknown'] ?? 0),
        ];
    }

    /** Versão segura para a interface/API: nunca inclui segredos. */
    public static function publicView(array $r)
    {
        return [
            'id' => (int) $r['id'], 'name' => $r['name'], 'hostname' => $r['hostname'], 'ip_address' => $r['ip_address'],
            'port' => (int) $r['port'], 'vendor' => $r['vendor'], 'username' => $r['username'], 'auth_type' => $r['auth_type'],
            'device_type' => $r['device_type'], 'model' => $r['model'], 'operating_system' => $r['operating_system'],
            'ssh_compat' => $r['ssh_compat'], 'status' => $r['status'], 'monitor_enabled' => (bool) $r['monitor_enabled'],
            'trusted' => $r['host_fingerprint'] !== '', 'fingerprint' => $r['host_fingerprint'],
            'has_password' => $r['password_encrypted'] !== null && $r['password_encrypted'] !== '',
            'has_private_key' => $r['private_key_encrypted'] !== null && $r['private_key_encrypted'] !== '',
            'has_enable' => $r['enable_password_encrypted'] !== null && $r['enable_password_encrypted'] !== '',
            'last_check_at' => $r['last_check_at'], 'last_check_ok' => $r['last_check_ok'] === null ? null : (bool) $r['last_check_ok'],
            'notes' => (string) $r['notes'],
        ];
    }
}
