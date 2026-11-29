<?php
/**
 * Comandos favoritos. user_id = 0 => compartilhado (criado por quem gerencia equipamentos).
 * Executar um favorito passa pelo mesmo caminho e pela mesma política do terminal.
 */

namespace CiscoNM\Database;

final class FavoriteRepository
{
    private static function t()
    {
        return Schema::table('favorites');
    }

    /** @return array[] favoritos do usuário + compartilhados */
    public static function forUser($userId)
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::t() . ' WHERE user_id IN (0, %d) ORDER BY user_id ASC, name ASC', // phpcs:ignore WordPress.DB.PreparedSQL
            (int) $userId
        ), ARRAY_A);
    }

    public static function find($id)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::t() . ' WHERE id = %d', (int) $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return $row ?: null;
    }

    public static function insert($userId, $name, $command, $description, $deviceType = '')
    {
        global $wpdb;
        $ok = $wpdb->insert(self::t(), [
            'user_id' => (int) $userId, 'name' => $name, 'command' => $command, 'description' => $description, 'device_type' => $deviceType, 'created_at' => Schema::now(),
        ]);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    public static function update($id, $name, $command, $description, $deviceType)
    {
        global $wpdb;
        return $wpdb->update(self::t(), ['name' => $name, 'command' => $command, 'description' => $description, 'device_type' => $deviceType], ['id' => (int) $id]) !== false;
    }

    public static function delete($id)
    {
        global $wpdb;
        return $wpdb->delete(self::t(), ['id' => (int) $id]) !== false;
    }

    /** Favoritos iniciais compartilhados (consultas comuns). */
    public static function seedDefaults()
    {
        global $wpdb;
        if ((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::t()) > 0) { // phpcs:ignore WordPress.DB.PreparedSQL
            return;
        }
        $defaults = [
            ['Interfaces', 'show ip interface brief', 'Resumo das interfaces'],
            ['Rotas', 'show ip route', 'Tabela de roteamento'],
            ['Versão', 'show version', 'Versão do IOS, uptime e hardware'],
            ['CPU', 'show processes cpu', 'Utilização de CPU'],
            ['Memória', 'show processes memory', 'Utilização de memória'],
            ['Vizinhos CDP', 'show cdp neighbors', 'Vizinhos CDP'],
            ['VLANs', 'show vlan brief', 'VLANs (switches)', 'switch'],
        ];
        foreach ($defaults as $d) {
            self::insert(0, $d[0], $d[1], $d[2], isset($d[3]) ? $d[3] : '');
        }
    }
}
