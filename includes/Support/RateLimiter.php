<?php
/**
 * Limitação de tentativas (força bruta) e de taxa, baseada em transients.
 */

namespace CiscoNM\Support;

final class RateLimiter
{
    private static function key($bucket)
    {
        return 'cnm_rl_' . md5($bucket);
    }

    private static function load($bucket)
    {
        $v = get_transient(self::key($bucket));
        return is_array($v) ? $v : ['count' => 0, 'first' => time(), 'locked_until' => 0];
    }

    // ------------------------------------------------ falhas de autenticação SSH

    /** Segundos restantes de bloqueio para o equipamento (0 = liberado). */
    public static function authLockRemaining($routerId)
    {
        $s = self::load('auth:' . (int) $routerId);
        return max(0, (int) $s['locked_until'] - time());
    }

    /** Registra uma falha; bloqueia o equipamento ao atingir o limite configurado. */
    public static function recordAuthFailure($routerId)
    {
        $bucket = 'auth:' . (int) $routerId;
        $window = (int) Settings::get('auth_window');
        $s      = self::load($bucket);
        if ((time() - (int) $s['first']) > $window) {
            $s = ['count' => 0, 'first' => time(), 'locked_until' => 0];
        }
        $s['count']++;
        if ($s['count'] >= (int) Settings::get('auth_max_failures')) {
            $s['locked_until'] = time() + (int) Settings::get('auth_lockout');
            $s['count']        = 0;
            $s['first']        = time();
        }
        set_transient(self::key($bucket), $s, max($window, (int) Settings::get('auth_lockout')) + 60);
        return $s;
    }

    public static function clearAuth($routerId)
    {
        delete_transient(self::key('auth:' . (int) $routerId));
    }

    // ---------------------------------------------------------- taxa genérica

    /** @return bool true se a ação é permitida (e contabiliza); false se excedeu $max em $seconds. */
    public static function throttle($bucket, $max, $seconds)
    {
        $s = self::load('t:' . $bucket);
        if ((time() - (int) $s['first']) > $seconds) {
            $s = ['count' => 0, 'first' => time(), 'locked_until' => 0];
        }
        if ($s['count'] >= $max) {
            return false;
        }
        $s['count']++;
        set_transient(self::key('t:' . $bucket), $s, $seconds + 5);
        return true;
    }
}
