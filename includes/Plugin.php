<?php
/**
 * Bootstrap do plugin: hooks, agendamentos (WP-Cron), rotas REST e administração.
 */

namespace CiscoNM;

use CiscoNM\Database\Schema;
use CiscoNM\Services\Monitor;
use CiscoNM\Services\SessionManager;
use CiscoNM\Ssh\Connection;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\Settings;

final class Plugin
{
    const CRON_MONITOR          = 'cnm_cron_monitor';
    const CRON_HOUSEKEEPING     = 'cnm_cron_housekeeping';
    const SCHEDULE_HOUSEKEEPING = 'cnm_five_minutes';

    public static function boot()
    {
        register_activation_hook(CNM_FILE, [Activator::class, 'activate']);
        register_deactivation_hook(CNM_FILE, [Deactivator::class, 'deactivate']);

        add_filter('cron_schedules', [__CLASS__, 'cronSchedules']);
        add_action('init', [__CLASS__, 'loadTextdomain'], 1);
        add_action('plugins_loaded', [__CLASS__, 'init']);
    }

    public static function loadTextdomain()
    {
        load_plugin_textdomain('cisco-network-manager', false, dirname(plugin_basename(CNM_FILE)) . '/languages');
    }

    public static function init()
    {
        Schema::maybeUpgrade();
        Database\CommandAuditRepository::migrateLegacyCommands();
        if (get_option('cnm_version') !== CNM_VERSION) {
            Capabilities::install();
            update_option('cnm_version', CNM_VERSION, false);
        }

        add_action(self::CRON_MONITOR, [__CLASS__, 'runMonitor']);
        add_action(self::CRON_HOUSEKEEPING, [__CLASS__, 'runHousekeeping']);
        if (is_admin() || wp_doing_cron()) {
            self::scheduleEvents(false);
        }

        add_action('rest_api_init', [__CLASS__, 'registerRest']);
        if (is_admin()) {
            Admin\Admin::boot();
        }
    }

    // ---------------------------------------------------------------- REST

    public static function registerRest()
    {
        $controllers = [
            new Rest\DevicesController(),
            new Rest\SessionsController(),
            new Rest\QueryController(),
            new Rest\MonitoringController(),
            new Rest\FavoritesController(),
            new Rest\AuditController(),
        ];
        foreach ($controllers as $controller) {
            $controller->register();
        }
    }

    // ---------------------------------------------------------------- cron

    /** Nome do agendamento do monitoramento (embute o intervalo: mudar a configuração reagenda). */
    public static function monitorSchedule()
    {
        return 'cnm_monitor_' . max(1, (int) Settings::get('monitor_interval'));
    }

    public static function cronSchedules($schedules)
    {
        // Sem __() aqui: este filtro pode rodar antes do carregamento das traduções.
        $minutes = max(1, (int) Settings::get('monitor_interval'));
        $schedules[self::monitorSchedule()]    = ['interval' => $minutes * 60, 'display' => 'Cisco NM: monitoring every ' . $minutes . ' min'];
        $schedules[self::SCHEDULE_HOUSEKEEPING] = ['interval' => 300, 'display' => 'Cisco NM: housekeeping every 5 min'];
        return $schedules;
    }

    public static function scheduleEvents($force = false)
    {
        $monitor = wp_get_scheduled_event(self::CRON_MONITOR);
        if ($force || !$monitor || $monitor->schedule !== self::monitorSchedule()) {
            wp_clear_scheduled_hook(self::CRON_MONITOR);
            wp_schedule_event(time() + 60, self::monitorSchedule(), self::CRON_MONITOR);
        }
        $house = wp_get_scheduled_event(self::CRON_HOUSEKEEPING);
        if ($force || !$house || $house->schedule !== self::SCHEDULE_HOUSEKEEPING) {
            wp_clear_scheduled_hook(self::CRON_HOUSEKEEPING);
            wp_schedule_event(time() + 120, self::SCHEDULE_HOUSEKEEPING, self::CRON_HOUSEKEEPING);
        }
    }

    public static function clearEvents()
    {
        wp_clear_scheduled_hook(self::CRON_MONITOR);
        wp_clear_scheduled_hook(self::CRON_HOUSEKEEPING);
    }

    public static function runMonitor()
    {
        if (!Connection::available()) {
            return;
        }
        try {
            Monitor::cron();
        } catch (\Throwable $e) {
            error_log('[cisco-network-manager] monitor: ' . get_class($e)); // sem mensagem: pode conter dados do equipamento
        }
    }

    public static function runHousekeeping()
    {
        try {
            SessionManager::housekeeping();
        } catch (\Throwable $e) {
            error_log('[cisco-network-manager] housekeeping: ' . get_class($e));
        }
    }
}
