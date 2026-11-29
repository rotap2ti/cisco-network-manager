<?php
/**
 * Política de comandos aplicada às linhas digitadas no terminal.
 *
 * IMPORTANTE: é uma camada de defesa adicional no lado do WordPress. A
 * autorização definitiva deve existir no equipamento (privilege level,
 * parser view, AAA/TACACS+). Ver README, seção "Política de comandos".
 *
 * Perfis (derivados das capabilities do usuário WordPress):
 *  - somente leitura: show, ping, traceroute, navegação básica;
 *  - config:          + configure terminal, comandos de configuração,
 *                       "write memory" e alguns "clear";
 *  - admin:           sem restrição (tudo é auditado).
 * O acesso a "show running-config" & similares exige 'view_config'.
 *
 * Sem dependência do WordPress (roda dentro do worker CLI).
 */

namespace CiscoNM\Ssh;

final class CommandPolicy
{
    const MODE_USER   = 'user';
    const MODE_PRIV   = 'priv';
    const MODE_CONFIG = 'config';
    const MODE_ROMMON = 'rommon';
    const MODE_OTHER  = 'other';

    const MAX_LINE = 500;

    /** Subcomandos de "show" que expõem configuração/segredos (palavra => prefixo mínimo). */
    private const SENSITIVE_SHOW = [
        'running-config' => 2,
        'startup-config' => 3,
        'configuration'  => 4,
        'archive'        => 3,
        'tech-support'   => 3,
        'snmp'           => 2,
        'crypto'         => 2,
    ];

    /** Comandos de configuração que só o perfil admin pode usar (palavra => prefixo mínimo). */
    private const CONFIG_DENY = [
        'alias'     => 3, 'archive'  => 3, 'crypto'  => 2, 'username' => 3,
        'enable'    => 3, 'aaa'      => 3, 'tacacs'  => 3, 'radius'   => 3,
        'privilege' => 3, 'parser'   => 3, 'event'   => 2, 'kron'     => 3,
        'tclsh'     => 3, 'menu'     => 3, 'macro'   => 4, 'boot'     => 3,
        'license'   => 3, 'line'     => 2,
    ];

    /** Filtros de saída permitidos após "|" (os demais gravam arquivos/rede). */
    private const SAFE_FILTERS = ['begin', 'include', 'exclude', 'section', 'count'];

    /** Subcomandos de "terminal" permitidos. */
    private const TERMINAL_SUB = ['length', 'width', 'monitor', 'no', 'history'];

    /** Subcomandos de "clear" permitidos ao perfil config (palavra => prefixo mínimo). */
    private const CLEAR_OK = ['counters' => 3, 'arp-cache' => 3, 'arp' => 3, 'mac' => 3, 'logging' => 3];

    /** @var array{config?:bool,admin?:bool,view_config?:bool} */
    private $perms;

    public function __construct(array $perms)
    {
        $this->perms = $perms;
    }

    /** Converte o prompt atual (ex.: "R1(config-if)#") em um modo da CLI. */
    public static function modeFromPrompt($prompt)
    {
        $prompt = trim((string) $prompt);
        if (preg_match('/^rommon\s+\d+\s*>$/i', $prompt)) {
            return self::MODE_ROMMON;
        }
        if (preg_match('/\((?:config|conf|cfg)[^()\s]*\)#$/i', $prompt)) {
            return self::MODE_CONFIG;
        }
        if (preg_match('/\([^()\s]+\)[#>]$/', $prompt)) {
            return self::MODE_OTHER; // ex.: (diag), (boot)
        }
        if (substr($prompt, -1) === '#') {
            return self::MODE_PRIV;
        }
        if (substr($prompt, -1) === '>') {
            return self::MODE_USER;
        }
        return self::MODE_OTHER;
    }

    /**
     * Valida e classifica uma linha de comando.
     *
     * @return array{allowed:bool,category:string,reason:string}
     */
    public function evaluate($line, $mode)
    {
        $line = trim((string) $line);
        if ($line === '') {
            return $this->ok('nav');
        }
        if (!self::isCleanLine($line)) {
            return $this->deny('invalid', 'A linha contém caracteres de controle, "?" ou excede o tamanho máximo. Use a tecla ? para ajuda.');
        }
        $line = preg_replace('/\s+/', ' ', $line);
        $kind = ($mode === self::MODE_CONFIG) ? 'config'
            : (($mode === self::MODE_USER || $mode === self::MODE_PRIV) ? 'exec' : 'other');

        if (!empty($this->perms['admin'])) {
            return $this->ok($this->classify($line, $kind));
        }
        if ($kind === 'other') {
            return $this->deny('mode', 'Modo da CLI (ROMMON/diagnóstico) disponível apenas para o perfil administrativo.');
        }
        return $kind === 'config' ? $this->evaluateConfig($line) : $this->evaluateExec($line);
    }

    /** A linha não pode conter controles (injeção de CR/LF/ESC), "?" nem UTF-8 inválido. */
    public static function isCleanLine($line)
    {
        if (strlen($line) > self::MAX_LINE) {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F?]/', $line)) {
            return false;
        }
        return preg_match('//u', $line) === 1;
    }

    // ------------------------------------------------------------------ exec

    private function evaluateExec($line)
    {
        $segments = explode('|', $line);
        $base     = trim((string) array_shift($segments));
        foreach ($segments as $seg) {
            $word = strtolower(strtok(ltrim($seg), ' ') ?: '');
            if (!$this->isSafeFilter($word)) {
                return $this->deny('pipe', 'Filtro de saída não permitido para o seu perfil (redirect/append/tee gravam em arquivos ou na rede).');
            }
        }

        $t = explode(' ', strtolower($base));
        $w = $t[0];
        $canConfig = !empty($this->perms['config']);

        if ($this->m($w, 'show', 2)) {
            if ($this->isSensitiveShow($t) && empty($this->perms['view_config'])) {
                return $this->deny('sensitive', 'Exibir configuração/segredos exige a permissão "Ver configuração completa".');
            }
            return $this->ok($this->isSensitiveShow($t) ? 'sensitive' : 'read');
        }
        if ($this->m($w, 'ping', 2) || $this->m($w, 'traceroute', 3)) {
            return $this->ok('read');
        }
        if ($this->m($w, 'enable', 2) || $this->m($w, 'disable', 3) || $this->m($w, 'exit', 2) || $this->m($w, 'logout', 3)) {
            return $this->ok('nav');
        }
        if ($this->m($w, 'terminal', 3)) {
            $sub = $t[1] ?? '';
            foreach (self::TERMINAL_SUB as $allowed) {
                if ($sub !== '' && strpos($allowed, $sub) === 0) {
                    return $this->ok('nav');
                }
            }
            return $this->deny('not_allowed', 'Subcomando de "terminal" não permitido.');
        }

        if ($canConfig) {
            if ($this->m($w, 'configure', 4) && isset($t[1]) && strpos('terminal', $t[1]) === 0 && count($t) === 2) {
                return $this->ok('config');
            }
            if ($this->m($w, 'write', 2) && (count($t) === 1 || (count($t) === 2 && strpos('memory', $t[1]) === 0))) {
                return $this->ok('config');
            }
            if ($this->m($w, 'copy', 2) && count($t) === 3 && $this->m($t[1], 'running-config', 3) && $this->m($t[2], 'startup-config', 3)) {
                return $this->ok('config');
            }
            if ($this->m($w, 'clear', 3) && isset($t[1])) {
                $sub = ($t[1] === 'ip' && isset($t[2])) ? $t[2] : $t[1];
                foreach (self::CLEAR_OK as $word => $min) {
                    if ($this->m($sub, $word, $min)) {
                        return $this->ok('config');
                    }
                }
            }
            return $this->deny('admin', 'Comando administrativo/destrutivo: exige a permissão "Comandos administrativos".');
        }

        return $this->deny('not_allowed', 'Comando não permitido no perfil somente leitura (apenas show, ping, traceroute e navegação).');
    }

    // ---------------------------------------------------------------- config

    private function evaluateConfig($line)
    {
        $t = explode(' ', strtolower($line));
        $w = $t[0];

        if ($this->m($w, 'exit', 2) || $w === 'end') {
            return $this->ok('nav');
        }
        if ($w === 'do') {
            $rest = trim(substr($line, 2));
            return $rest === '' ? $this->ok('nav') : $this->evaluateExec($rest);
        }
        if (empty($this->perms['config'])) {
            return $this->deny('config', 'Alterar configuração exige a permissão "Executar configuração".');
        }
        if ($w === 'no') {
            array_shift($t);
            $w = $t[0] ?? '';
        }
        foreach (self::CONFIG_DENY as $word => $min) {
            if ($this->m($w, $word, $min)) {
                return $this->deny('admin', 'Comando de configuração sensível (acesso, AAA, criptografia, scripts): exige "Comandos administrativos".');
            }
        }
        if ($this->m($w, 'ip', 2) && $this->m($t[1] ?? '', 'ssh', 2)) {
            return $this->deny('admin', 'Configuração de SSH exige "Comandos administrativos".');
        }
        return $this->ok('config');
    }

    // --------------------------------------------------------------- helpers

    private function classify($line, $kind)
    {
        $t = explode(' ', strtolower($line));
        $w = $t[0];
        if ($kind === 'config') {
            if ($this->m($w, 'exit', 2) || $w === 'end') {
                return 'nav';
            }
            if ($w === 'do') {
                $rest = trim(substr($line, 2));
                return $rest === '' ? 'nav' : $this->classify($rest, 'exec');
            }
            return 'config';
        }
        $base = strtolower(trim(explode('|', $line)[0]));
        $t    = explode(' ', $base);
        if ($this->m($t[0], 'show', 2)) {
            return $this->isSensitiveShow($t) ? 'sensitive' : 'read';
        }
        if ($this->m($t[0], 'ping', 2) || $this->m($t[0], 'traceroute', 3)) {
            return 'read';
        }
        if ($this->m($t[0], 'enable', 2) || $this->m($t[0], 'disable', 3) || $this->m($t[0], 'exit', 2)
            || $this->m($t[0], 'logout', 3) || $this->m($t[0], 'terminal', 3)) {
            return 'nav';
        }
        if ($this->m($t[0], 'configure', 4)) {
            return 'config';
        }
        return 'admin';
    }

    private function isSensitiveShow(array $t)
    {
        $s = $t[1] ?? '';
        if ($s === '') {
            return false;
        }
        if (strpos($s, ':') !== false) {
            return true; // sistemas de arquivos: flash:, nvram:, ...
        }
        foreach (self::SENSITIVE_SHOW as $word => $min) {
            if ($this->m($s, $word, $min)) {
                return true;
            }
        }
        return $this->m($s, 'vtp', 2) && isset($t[2]) && strpos('password', $t[2]) === 0;
    }

    private function isSafeFilter($word)
    {
        if ($word === '') {
            return false;
        }
        foreach (self::SAFE_FILTERS as $safe) {
            if (strpos($safe, $word) === 0) {
                return true;
            }
        }
        return false;
    }

    /** $token é uma abreviação (>= $min caracteres) de $word? */
    private function m($token, $word, $min)
    {
        $token = (string) $token;
        return strlen($token) >= $min && strpos($word, $token) === 0;
    }

    private function ok($category)
    {
        return ['allowed' => true, 'category' => $category, 'reason' => ''];
    }

    private function deny($category, $reason)
    {
        return ['allowed' => false, 'category' => $category, 'reason' => $reason];
    }
}
