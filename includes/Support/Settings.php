<?php
/**
 * Configurações do plugin (uma única option com valores sanitizados).
 */

namespace CiscoNM\Support;

final class Settings
{
    const OPTION = 'cnm_settings';

    /** @var array|null */
    private static $cache = null;

    public static function defaults()
    {
        return [
            'max_sessions_per_user'   => 3,
            'max_sessions_per_router' => 3,
            'max_sessions_total'      => 25,
            'idle_timeout'            => 900,
            'max_lifetime'            => 28800,
            'abandon_timeout'         => 120,
            'poll_wait'               => 8,
            'ring_bytes'              => 524288,
            'term_cols'               => 120,
            'term_rows'               => 40,
            'php_binary'              => '',
            'runtime_dir'             => '',
            'monitor_interval'        => 5,
            'monitor_retention_days'  => 30,
            'log_retention_days'      => 90,
            'auth_max_failures'       => 5,
            'auth_window'             => 900,
            'auth_lockout'            => 900,
            'allowed_client_ips'      => '',
            'allowed_target_cidrs'    => '',
            'trusted_proxies'         => '',
            'remove_data_on_uninstall' => 0,
        ];
    }

    public static function all()
    {
        if (self::$cache === null) {
            $stored      = get_option(self::OPTION, []);
            self::$cache = self::sanitize(is_array($stored) ? $stored : []) ;
        }
        return self::$cache;
    }

    public static function get($key)
    {
        $all = self::all();
        return isset($all[$key]) ? $all[$key] : null;
    }

    public static function update(array $input)
    {
        $clean       = self::sanitize($input);
        self::$cache = $clean;
        update_option(self::OPTION, $clean, false);
        return $clean;
    }

    public static function flush()
    {
        self::$cache = null;
    }

    /** Valida limites e normaliza listas de IP/CIDR. */
    public static function sanitize(array $in)
    {
        $d   = self::defaults();
        $int = static function ($key, $min, $max) use ($in, $d) {
            $v = isset($in[$key]) ? (int) $in[$key] : $d[$key];
            return max($min, min($max, $v));
        };
        return [
            'max_sessions_per_user'   => $int('max_sessions_per_user', 1, 20),
            'max_sessions_per_router' => $int('max_sessions_per_router', 1, 10),
            'max_sessions_total'      => $int('max_sessions_total', 1, 200),
            'idle_timeout'            => $int('idle_timeout', 60, 86400),
            'max_lifetime'            => $int('max_lifetime', 300, 172800),
            'abandon_timeout'         => $int('abandon_timeout', 30, 900),
            'poll_wait'               => $int('poll_wait', 2, 20),
            'ring_bytes'              => $int('ring_bytes', 65536, 4194304),
            'term_cols'               => $int('term_cols', 80, 250),
            'term_rows'               => $int('term_rows', 24, 80),
            'php_binary'              => self::phpBinary(isset($in['php_binary']) ? $in['php_binary'] : ''),
            'runtime_dir'             => self::path(isset($in['runtime_dir']) ? $in['runtime_dir'] : ''),
            'monitor_interval'        => $int('monitor_interval', 1, 1440),
            'monitor_retention_days'  => $int('monitor_retention_days', 1, 365),
            'log_retention_days'      => $int('log_retention_days', 7, 730),
            'auth_max_failures'       => $int('auth_max_failures', 1, 20),
            'auth_window'             => $int('auth_window', 60, 86400),
            'auth_lockout'            => $int('auth_lockout', 60, 86400),
            'allowed_client_ips'      => implode("\n", IpGuard::parseList(isset($in['allowed_client_ips']) ? $in['allowed_client_ips'] : '')),
            'allowed_target_cidrs'    => implode("\n", IpGuard::parseList(isset($in['allowed_target_cidrs']) ? $in['allowed_target_cidrs'] : '')),
            'trusted_proxies'         => implode("\n", IpGuard::parseList(isset($in['trusted_proxies']) ? $in['trusted_proxies'] : '')),
            'remove_data_on_uninstall' => empty($in['remove_data_on_uninstall']) ? 0 : 1,
        ];
    }

    /** Caminho do PHP CLI: só aceita um executável cujo nome comece com "php" (php, php8.3, php-cli...). */
    private static function phpBinary($value)
    {
        $path = self::path($value);
        return $path !== '' && preg_match('/^php[\w.\-]*$/i', basename($path)) === 1 ? $path : '';
    }

    private static function path($value)
    {
        $value = trim((string) $value);
        return preg_match('/^[\w\/\.\-\s]*$/', $value) === 1 ? $value : '';
    }
}
