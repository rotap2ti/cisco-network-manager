<?php
/**
 * Capabilities do plugin e mapeamento para os perfis da política de comandos.
 */

namespace CiscoNM\Support;

final class Capabilities
{
    const VIEW            = 'cnm_view';
    const TERMINAL        = 'cnm_terminal';
    const TERMINAL_CONFIG = 'cnm_terminal_config';
    const TERMINAL_ADMIN  = 'cnm_terminal_admin';
    const VIEW_CONFIG     = 'cnm_view_config';
    const MANAGE_DEVICES  = 'cnm_manage_devices';
    const MANAGE_SESSIONS = 'cnm_manage_sessions';
    const VIEW_LOGS       = 'cnm_view_logs';
    const MANAGE_SETTINGS = 'cnm_manage_settings';

    /**
     * Nomes das capabilities, SEM tradução: pode ser chamado antes do "init" (ativação, atualização em
     * plugins_loaded). Chamar __() antes do "init" dispara aviso no WordPress 6.7+.
     *
     * @return string[]
     */
    public static function slugs()
    {
        return [
            self::VIEW, self::TERMINAL, self::TERMINAL_CONFIG, self::TERMINAL_ADMIN, self::VIEW_CONFIG,
            self::MANAGE_DEVICES, self::MANAGE_SESSIONS, self::VIEW_LOGS, self::MANAGE_SETTINGS,
        ];
    }

    /** @return array<string,string> capability => descrição (traduzida: só depois do "init") */
    public static function all()
    {
        return [
            self::VIEW            => __('Ver painel, equipamentos, monitoramento e consultas', 'cisco-network-manager'),
            self::TERMINAL        => __('Abrir terminal (somente leitura: show, ping, traceroute)', 'cisco-network-manager'),
            self::TERMINAL_CONFIG => __('Terminal: executar comandos de configuração', 'cisco-network-manager'),
            self::TERMINAL_ADMIN  => __('Terminal: comandos administrativos (reload, copy, delete, ...)', 'cisco-network-manager'),
            self::VIEW_CONFIG     => __('Ver configuração completa (running/startup-config)', 'cisco-network-manager'),
            self::MANAGE_DEVICES  => __('Cadastrar/editar equipamentos e credenciais', 'cisco-network-manager'),
            self::MANAGE_SESSIONS => __('Ver e encerrar sessões de outros usuários', 'cisco-network-manager'),
            self::VIEW_LOGS       => __('Ver logs de auditoria', 'cisco-network-manager'),
            self::MANAGE_SETTINGS => __('Alterar configurações do plugin', 'cisco-network-manager'),
        ];
    }

    /** Concede todas as capabilities ao papel administrador (ativação). */
    public static function install()
    {
        $role = get_role('administrator');
        if ($role) {
            foreach (self::slugs() as $cap) {
                $role->add_cap($cap);
            }
        }
    }

    public static function uninstall()
    {
        foreach (wp_roles()->role_objects as $role) {
            foreach (self::slugs() as $cap) {
                $role->remove_cap($cap);
            }
        }
    }

    /**
     * Perfis de comando do usuário (entrada da CommandPolicy).
     * "admin" implica "config" e "view_config".
     */
    public static function terminalPerms($userId)
    {
        $can   = static function ($cap) use ($userId) {
            return user_can($userId, $cap);
        };
        $admin = $can(self::TERMINAL_ADMIN);
        return [
            'admin'       => $admin,
            'config'      => $admin || $can(self::TERMINAL_CONFIG),
            'view_config' => $admin || $can(self::VIEW_CONFIG),
        ];
    }
}
