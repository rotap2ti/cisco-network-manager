<?php
/**
 * Autoloader PSR-4 simples para o namespace CiscoNM.
 *
 * Também é usado pelo worker de sessão (PHP CLI), que roda fora do WordPress.
 */

namespace CiscoNM;

final class Autoloader
{
    /**
     * @param string $baseDir Diretório que corresponde ao namespace CiscoNM\ (sem barra final).
     */
    public static function register($baseDir)
    {
        $baseDir = rtrim($baseDir, '/\\');

        spl_autoload_register(static function ($class) use ($baseDir) {
            $prefix = 'CiscoNM\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file     = $baseDir . '/' . $relative . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }
}
