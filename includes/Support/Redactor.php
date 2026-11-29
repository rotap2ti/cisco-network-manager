<?php
/**
 * Remove segredos de comandos antes de gravar em logs/auditoria.
 *
 * Sem dependência do WordPress (usado também pelo worker CLI).
 */

namespace CiscoNM\Support;

final class Redactor
{
    /** Palavras da CLI Cisco cujo argumento seguinte é um segredo. */
    private const SECRET_WORDS = [
        'password', 'secret', 'key', 'key-string', 'community', 'authentication-key', 'pre-shared-key',
        'passphrase', 'md5', 'sha', 'sha1', 'sha256', 'token', 'auth', 'priv', 'encrypted', 'psk',
    ];

    /** Tokens que antecedem o segredo (tipo de criptografia, nível, algoritmo). */
    private const SKIP_WORDS = ['level', 'md5', 'sha', 'sha1', 'sha256', 'aes', '3des', 'des', '128', '192', '256'];

    /**
     * Mascara valores sensíveis de uma linha de comando.
     * Ex.: "enable secret 5 $1$abc" => "enable secret 5 ***".
     */
    public static function command($command)
    {
        $tokens = preg_split('/\s+/', trim((string) $command), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return '[comando omitido: falha ao mascarar segredos]';
        }

        $out = [];
        $n   = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $out[] = $tokens[$i];
            if (!in_array(strtolower($tokens[$i]), self::SECRET_WORDS, true)) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n - 1 && self::isSkip($tokens[$j])) {
                $out[] = $tokens[$j];
                $j++;
            }
            if ($j < $n) {
                $out[] = '***';
                $j++;
            }
            $i = $j - 1;
        }

        return self::truncate(implode(' ', $out), 500);
    }

    private static function isSkip($token)
    {
        return preg_match('/^\d{1,2}$/', $token) === 1 || in_array(strtolower($token), self::SKIP_WORDS, true);
    }

    /** Trunca de forma segura para UTF-8. */
    public static function truncate($text, $max)
    {
        $text = (string) $text;
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max - 1, 'UTF-8') . '…' : $text;
        }
        return strlen($text) > $max ? substr($text, 0, $max - 3) . '...' : $text;
    }
}
