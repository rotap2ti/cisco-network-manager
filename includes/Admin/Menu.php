<?php
/**
 * Menu de administração e despacho das páginas (capability + restrição de IP em toda página).
 */

namespace CiscoNM\Admin;

use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\IpGuard;

final class Menu
{
    const PARENT = 'cnm';

    /** @return array<string,array{title:string,cap:string,tpl:string}> slug => definição */
    public static function pages()
    {
        return [
            'cnm'            => ['title' => __('Painel', 'cisco-network-manager'), 'cap' => C::VIEW, 'tpl' => 'dashboard'],
            'cnm-devices'    => ['title' => __('Equipamentos', 'cisco-network-manager'), 'cap' => C::VIEW, 'tpl' => 'devices'],
            'cnm-terminal'   => ['title' => __('Terminal', 'cisco-network-manager'), 'cap' => C::TERMINAL, 'tpl' => 'terminal'],
            'cnm-tools'      => ['title' => __('Consultas', 'cisco-network-manager'), 'cap' => C::VIEW, 'tpl' => 'tools'],
            'cnm-monitoring' => ['title' => __('Monitoramento', 'cisco-network-manager'), 'cap' => C::VIEW, 'tpl' => 'monitoring'],
            'cnm-sessions'   => ['title' => __('Sessões', 'cisco-network-manager'), 'cap' => C::TERMINAL, 'tpl' => 'sessions'],
            'cnm-favorites'  => ['title' => __('Favoritos', 'cisco-network-manager'), 'cap' => C::TERMINAL, 'tpl' => 'favorites'],
            'cnm-logs'       => ['title' => __('Logs', 'cisco-network-manager'), 'cap' => C::VIEW_LOGS, 'tpl' => 'logs'],
            'cnm-audit'      => ['title' => __('Auditoria', 'cisco-network-manager'), 'cap' => C::VIEW_LOGS, 'tpl' => 'audit'],
            'cnm-settings'   => ['title' => __('Configurações', 'cisco-network-manager'), 'cap' => C::MANAGE_SETTINGS, 'tpl' => 'settings'],
        ];
    }

    public static function register()
    {
        $pages = self::pages();
        add_menu_page(
            __('Cisco Network Manager', 'cisco-network-manager'), __('Cisco NM', 'cisco-network-manager'),
            C::VIEW, self::PARENT, [__CLASS__, 'dispatch'], 'dashicons-networking', 58
        );
        foreach ($pages as $slug => $def) {
            add_submenu_page(self::PARENT, $def['title'] . ' — Cisco NM', $def['title'], $def['cap'], $slug, [__CLASS__, 'dispatch']);
        }
    }

    /** Callback de todas as páginas. */
    public static function dispatch()
    {
        $slug  = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : self::PARENT; // phpcs:ignore WordPress.Security.NonceVerification
        $pages = self::pages();
        if (!isset($pages[$slug])) {
            wp_die(esc_html__('Página inválida.', 'cisco-network-manager'), 404);
        }
        $def = $pages[$slug];
        if (!current_user_can($def['cap'])) {
            if ($slug === 'cnm-audit' || $slug === 'cnm-logs') \CiscoNM\Services\Logger::log('logs.audit_access_denied', ['status' => 'denied', 'result_summary' => 'capability insuficiente']);
            wp_die(esc_html__('Você não tem permissão para acessar esta página.', 'cisco-network-manager'), 403);
        }
        if (!IpGuard::clientAllowed()) {
            if ($slug === 'cnm-audit' || $slug === 'cnm-logs') \CiscoNM\Services\Logger::log('logs.audit_access_denied', ['status' => 'denied', 'result_summary' => 'IP não autorizado']);
            wp_die(esc_html__('Seu endereço IP não está autorizado a usar o Cisco Network Manager.', 'cisco-network-manager'), 403);
        }
        echo '<div class="wrap cnm-wrap">';
        View::render('partials/header', ['slug' => $slug, 'title' => $def['title'], 'pages' => $pages]);
        View::render($def['tpl'], ['slug' => $slug]);
        echo '</div>';
    }

    public static function isPluginScreen()
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        return isset(self::pages()[$page]);
    }

    public static function currentSlug()
    {
        return isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
    }
}
