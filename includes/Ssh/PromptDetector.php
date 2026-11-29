<?php
/**
 * Classifica a última linha (sem \n) da saída de um equipamento Cisco.
 *
 * Sem dependência do WordPress.
 */

namespace CiscoNM\Ssh;

final class PromptDetector
{
    /** Ex.: "R1>", "R1#", "SW-1(config-if)#", "CME.lab(config-telephony)#" */
    const PROMPT = '/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,62}(?:\([^()\s]{1,64}\))?[>#]$/';
    const ROMMON = '/^rommon\s+\d+\s*>$/i';

    /**
     * @return string|null prompt | more | secret | dialog | null (comando em execução)
     */
    public static function kind($line)
    {
        $l = rtrim((string) $line);
        if ($l === '') {
            return null;
        }
        if (preg_match(self::PROMPT, $l) === 1 || preg_match(self::ROMMON, $l) === 1) {
            return 'prompt';
        }
        if (preg_match('/--More--\s*$/i', $l) === 1) {
            return 'more';
        }
        if (preg_match('/(?:password|passphrase|secret)\s*:\s*$/i', $l) === 1) {
            return 'secret';
        }
        if (preg_match('/(?:\[confirm\]|\(yes\/no\)\??|\[y\/n\]\??|\]\?|\?|:)\s*$/i', $l) === 1) {
            return 'dialog';
        }
        return null;
    }

    /** Remove sequências ANSI e artefatos do paginador da saída de um comando. */
    public static function clean($text)
    {
        $text = preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|\x1b[()][A-Za-z0-9]|\x1b[=>]/', '', (string) $text);
        $text = preg_replace('/ ?--More-- ?(?:\x08+ +\x08+)?/', '', (string) $text);
        $text = str_replace("\r\n", "\n", (string) $text);
        $text = str_replace("\r", "\n", $text);
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $text);
    }
}
