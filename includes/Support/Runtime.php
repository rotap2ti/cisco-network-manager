<?php
/**
 * Diretório de execução dos workers (sockets Unix, arquivos de estado e auditoria).
 *
 * - Fora do diretório web por padrão (temp do sistema), modo 0700, dono = usuário do PHP.
 * - O nome padrão deriva da chave de criptografia: não é previsível por terceiros
 *   (evita pré-criação do diretório por outro usuário local).
 * - Nada aqui é exposto à internet: sockets Unix não são endpoints de rede.
 */

namespace CiscoNM\Support;

final class Runtime
{
    /** Limite prático de sun_path (108 em Linux; 104 em BSD/macOS) com folga. */
    const MAX_SOCK_PATH = 100;

    /** @throws \RuntimeException se o diretório não puder ser usado com segurança */
    public static function dir()
    {
        $custom = trim((string) Settings::get('runtime_dir'));
        if ($custom === '' && defined('CNM_RUNTIME_DIR')) {
            $custom = (string) CNM_RUNTIME_DIR;
        }
        $dir = $custom !== '' ? rtrim($custom, '/') : rtrim(sys_get_temp_dir(), '/') . '/cnm-' . self::siteTag();
        self::secure($dir);
        return $dir;
    }

    /** @return array{ok:bool,path:string,message:string} */
    public static function check()
    {
        try {
            $dir  = self::dir();
            $test = $dir . '/s999999-' . str_repeat('0', 12) . '.sock';
            if (strlen($test) > self::MAX_SOCK_PATH) {
                return ['ok' => false, 'path' => $dir, 'message' => 'Caminho do socket longo demais (' . strlen($test) . ' > ' . self::MAX_SOCK_PATH . '). Defina um diretório de execução mais curto.'];
            }
            return ['ok' => true, 'path' => $dir, 'message' => $dir];
        } catch (\Throwable $e) {
            return ['ok' => false, 'path' => '', 'message' => $e->getMessage()];
        }
    }

    /** @return array{sock:string,state:string,audit:string} */
    public static function paths($sessionId, $tokenHash)
    {
        $tag  = substr(Crypto::derive('sock|' . (int) $sessionId . '|' . $tokenHash), 0, 12);
        $base = self::dir() . '/s' . (int) $sessionId . '-' . $tag;
        return ['sock' => $base . '.sock', 'state' => $base . '.state', 'audit' => $base . '.audit'];
    }

    /** Segredo do IPC: derivado da chave mestra; não é armazenado em lugar algum. */
    public static function ipcSecret($sessionId, $tokenHash)
    {
        return Crypto::derive('ipc|' . (int) $sessionId . '|' . $tokenHash);
    }

    /** Remove arquivos órfãos antigos (workers que morreram sem limpar). */
    public static function purge($olderThanSeconds = 86400)
    {
        try {
            $dir = self::dir();
        } catch (\Throwable $e) {
            return;
        }
        foreach ((array) glob($dir . '/s*-*') as $file) {
            if (is_file($file) && (time() - (int) @filemtime($file)) > $olderThanSeconds) {
                @unlink($file);
            }
        }
    }

    private static function siteTag()
    {
        try {
            $seed = Crypto::derive('runtime-dir');
        } catch (\Throwable $e) {
            $seed = hash('sha256', ABSPATH . (defined('DB_NAME') ? DB_NAME : ''));
        }
        return substr($seed, 0, 12);
    }

    private static function secure($dir)
    {
        if (is_link($dir)) {
            throw new \RuntimeException('O diretório de execução não pode ser um link simbólico: ' . $dir);
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar o diretório de execução: ' . $dir);
        }
        if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) {
            throw new \RuntimeException('O diretório de execução pertence a outro usuário: ' . $dir);
        }
        if ((@fileperms($dir) & 0777) !== 0700) {
            @chmod($dir, 0700);
            clearstatcache(true, $dir);
            if ((@fileperms($dir) & 0777) & 0077) {
                throw new \RuntimeException('O diretório de execução precisa ter permissão 0700: ' . $dir);
            }
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException('O diretório de execução não é gravável: ' . $dir);
        }
    }
}
