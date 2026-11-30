<?php
/**
 * Criptografia das credenciais (libsodium, XSalsa20-Poly1305 / secretbox).
 *
 * A chave de 32 bytes NUNCA fica no banco de dados. Ordem de busca:
 *  1. constante CNM_ENCRYPTION_KEY (base64) em wp-config.php  [recomendado]
 *  2. arquivo indicado por CNM_KEY_FILE
 *  3. arquivo gerado na ativação: wp-content/cnm-secrets/encryption-key.php (0600)
 *
 * Formato do texto cifrado: "v1:" . base64(nonce . caixa).
 */

namespace CiscoNM\Support;

final class Crypto
{
    private static $key = null;

    public static function available()
    {
        return function_exists('sodium_crypto_secretbox') && function_exists('random_bytes');
    }

    /** Descreve de onde vem a chave (para a tela de requisitos). */
    public static function keySource()
    {
        if (defined('CNM_ENCRYPTION_KEY') && CNM_ENCRYPTION_KEY !== '') {
            return self::isValidKey(CNM_ENCRYPTION_KEY) ? 'constant' : 'invalid';
        }
        if (defined('CNM_KEY_FILE') && is_readable(CNM_KEY_FILE)) {
            return self::isValidKey(self::readKeyFile(CNM_KEY_FILE)) ? 'file' : 'invalid';
        }
        if (is_readable(self::defaultKeyFile())) {
            return self::isValidKey(self::readKeyFile(self::defaultKeyFile())) ? 'generated' : 'invalid';
        }
        return 'missing';
    }

    private static function isValidKey($b64)
    {
        $raw = base64_decode(trim((string) $b64), true);
        return $raw !== false && strlen($raw) === 32;
    }

    public static function defaultKeyFile()
    {
        return WP_CONTENT_DIR . '/cnm-secrets/encryption-key.php';
    }

    /** Gera a chave (se não existir) no arquivo padrão. Chamado na ativação. */
    public static function ensureKey()
    {
        if (self::keySource() !== 'missing') {
            return true;
        }
        $file = self::defaultKeyFile();
        $dir  = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        $b64  = base64_encode(random_bytes(32));
        $code = "<?php\n// Chave de criptografia do Cisco Network Manager. NÃO compartilhe nem versione este arquivo.\nreturn '" . $b64 . "';\n";
        $old  = umask(0077);
        $ok   = @file_put_contents($file, $code) !== false;
        umask($old);
        if ($ok) {
            @chmod($file, 0600);
        }
        return $ok;
    }

    private static function key()
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $b64 = '';
        if (defined('CNM_ENCRYPTION_KEY') && CNM_ENCRYPTION_KEY !== '') {
            $b64 = (string) CNM_ENCRYPTION_KEY;
        } elseif (defined('CNM_KEY_FILE') && is_readable(CNM_KEY_FILE)) {
            $b64 = self::readKeyFile(CNM_KEY_FILE);
        } elseif (is_readable(self::defaultKeyFile())) {
            $b64 = self::readKeyFile(self::defaultKeyFile());
        }
        $raw = base64_decode(trim($b64), true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('Chave de criptografia ausente ou inválida (32 bytes em base64).');
        }
        self::$key = $raw;
        return self::$key;
    }

    private static function readKeyFile($file)
    {
        $value = include $file;
        return is_string($value) ? trim($value) : trim((string) @file_get_contents($file));
    }

    public static function encrypt($plain)
    {
        $plain = (string) $plain;
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    /** @return string Texto claro ('' se vazio). Lança exceção se adulterado/chave incorreta. */
    public static function decrypt($cipher)
    {
        $cipher = (string) $cipher;
        if ($cipher === '') {
            return '';
        }
        if (strpos($cipher, 'v1:') !== 0) {
            throw new \RuntimeException('Formato de credencial desconhecido.');
        }
        $raw = base64_decode(substr($cipher, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Credencial corrompida.');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        if ($plain === false) {
            throw new \RuntimeException('Não foi possível descriptografar a credencial (chave incorreta ou dados adulterados).');
        }
        return $plain;
    }

    /** Deriva um segredo independente a partir da chave mestra (HMAC). */
    public static function derive($context)
    {
        return hash_hmac('sha256', (string) $context, self::key());
    }
}
