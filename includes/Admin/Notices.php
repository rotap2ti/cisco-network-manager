<?php
/**
 * Avisos administrativos: mensagens "flash" das ações e requisitos do servidor (incl. como habilitar o ssh2).
 */

namespace CiscoNM\Admin;

use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\Requirements;

final class Notices
{
    public static function render()
    {
        $onPlugin  = Menu::isPluginScreen();
        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $onPlugins = $screen && $screen->id === 'plugins';
        if (!$onPlugin && !$onPlugins) {
            return;
        }
        if (!current_user_can(C::VIEW) && !current_user_can(C::MANAGE_SETTINGS)) {
            return;
        }

        if ($onPlugin) {
            foreach (View::takeFlash() as $f) {
                printf(
                    '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                    esc_attr($f['type']),
                    esc_html($f['message'])
                );
            }
        }

        $activationError = get_transient('cnm_activation_error');
        if ($activationError && current_user_can(C::MANAGE_SETTINGS)) {
            printf(
                '<div class="notice notice-error"><p><strong>Cisco Network Manager</strong>: %s</p></div>',
                esc_html($activationError)
            );
        }

        $errors = Requirements::blockingErrors();
        if (!$errors) {
            return;
        }
        $sshMissing = false;
        foreach ($errors as $e) {
            if ($e['id'] === 'ssh2_web' || $e['id'] === 'ssh2_cli') {
                $sshMissing = true;
            }
        }

        echo '<div class="notice notice-error cnm-notice"><p><strong>Cisco Network Manager</strong>: '
            . esc_html__('o servidor não atende a requisitos obrigatórios e o terminal/consultas ficam indisponíveis até a correção:', 'cisco-network-manager') . '</p><ul class="cnm-list">';
        foreach ($errors as $e) {
            echo '<li>' . esc_html($e['label']) . ($e['detail'] !== '' ? ' — <em>' . esc_html($e['detail']) . '</em>' : '') . '</li>';
        }
        echo '</ul>';

        if ($sshMissing) {
            echo '<p>' . esc_html__('Como habilitar a extensão PHP ssh2 (necessária no PHP do servidor web e no PHP CLI):', 'cisco-network-manager') . '</p>';
            foreach (Requirements::sshHelp() as $title => $text) {
                echo '<details class="cnm-help"><summary>' . esc_html($title) . '</summary><pre>' . esc_html($text) . '</pre></details>';
            }
        }
        if (current_user_can(C::MANAGE_SETTINGS)) {
            echo '<p><a class="button" href="' . esc_url(View::url('cnm-settings', ['tab' => 'requirements'])) . '">'
                . esc_html__('Ver requisitos e testar novamente', 'cisco-network-manager') . '</a></p>';
        }
        echo '</div>';
    }
}
