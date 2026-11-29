<?php
/**
 * Restrição de endereços IP: clientes (quem acessa o plugin) e destinos (equipamentos).
 * Listas vazias = sem restrição.
 */

namespace CiscoNM\Support;

final class IpGuard
{
    public static function isValidIp($ip)
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * IP do cliente. Só considera X-Forwarded-For quando REMOTE_ADDR é um proxy confiável
     * (configuração "trusted_proxies"); caso contrário o cabeçalho é ignorado (forjável).
     */
    public static function clientIp()
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $proxies = self::list(Settings::get('trusted_proxies'));
        if ($remote !== '' && $proxies && self::inList($remote, $proxies) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $chain = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
            for ($i = count($chain) - 1; $i >= 0; $i--) {
                if (self::isValidIp($chain[$i]) && !self::inList($chain[$i], $proxies)) {
                    return $chain[$i];
                }
            }
        }
        return self::isValidIp($remote) ? $remote : '';
    }

    public static function clientAllowed()
    {
        $allowed = self::list(Settings::get('allowed_client_ips'));
        return !$allowed || self::inList(self::clientIp(), $allowed);
    }

    public static function targetAllowed($ip)
    {
        $allowed = self::list(Settings::get('allowed_target_cidrs'));
        return !$allowed || self::inList($ip, $allowed);
    }

    /** Linhas/vírgulas de texto livre => lista normalizada e válida de IP/CIDR. */
    public static function parseList($text)
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY) as $item) {
            if (self::validEntry($item)) {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    private static function list($stored)
    {
        return self::parseList($stored);
    }

    private static function validEntry($entry)
    {
        $parts = explode('/', $entry, 2);
        if (!self::isValidIp($parts[0])) {
            return false;
        }
        if (isset($parts[1])) {
            $max = strpos($parts[0], ':') !== false ? 128 : 32;
            return ctype_digit($parts[1]) && (int) $parts[1] <= $max;
        }
        return true;
    }

    /** @param string[] $cidrs */
    public static function inList($ip, array $cidrs)
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    private static function inCidr($ip, $cidr)
    {
        $parts = explode('/', $cidr, 2);
        $a     = @inet_pton($ip);
        $b     = @inet_pton($parts[0]);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : strlen($a) * 8;
        $full = intdiv($bits, 8);
        if ($full > 0 && strncmp($a, $b, $full) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$full]) & $mask) === (ord($b[$full]) & $mask);
    }
}
