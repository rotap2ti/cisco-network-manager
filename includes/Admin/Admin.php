<?php
/**
 * Ponto de entrada da administração (carregado só em is_admin()).
 */

namespace CiscoNM\Admin;

final class Admin
{
    public static function boot()
    {
        add_action('admin_menu', [Menu::class, 'register']);
        add_action('admin_enqueue_scripts', [Assets::class, 'enqueue']);
        add_action('admin_notices', [Notices::class, 'render']);
        add_filter('plugin_action_links_' . plugin_basename(CNM_FILE), [__CLASS__, 'actionLinks']);
        Actions::register();
    }

    public static function actionLinks($links)
    {
        if (current_user_can(\CiscoNM\Support\Capabilities::MANAGE_SETTINGS)) {
            array_unshift($links, '<a href="' . esc_url(View::url('cnm-settings')) . '">' . esc_html__('Configurações', 'cisco-network-manager') . '</a>');
        }
        return $links;
    }
}
