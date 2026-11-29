<?php
/**
 * Mutex simples (por equipamento) usando add_option, que é atômico no banco.
 */

namespace CiscoNM\Support;

final class Lock
{
    public static function acquire($key, $ttl = 60)
    {
        $name = 'cnm_lock_' . preg_replace('/[^a-z0-9_]/i', '_', $key);
        if (add_option($name, time() + $ttl, '', 'no')) {
            return true;
        }
        wp_cache_delete($name, 'options');
        if ((int) get_option($name, 0) < time()) {
            update_option($name, time() + $ttl, false);
            return true;
        }
        return false;
    }

    public static function release($key)
    {
        delete_option('cnm_lock_' . preg_replace('/[^a-z0-9_]/i', '_', $key));
    }
}
