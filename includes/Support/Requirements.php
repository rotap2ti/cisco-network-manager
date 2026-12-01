<?php
/**
 * Verificação dos requisitos do servidor e instruções de instalação do ssh2.
 */

namespace CiscoNM\Support;

use CiscoNM\Session\Launcher;

final class Requirements
{
    const CLI_CACHE = 'cnm_php_cli';

    /** @return array{path:string,probe:array} PHP CLI a ser usado pelos workers. */
    public static function phpCli()
    {
        $custom = trim((string) Settings::get('php_binary'));
        $cached = get_transient(self::CLI_CACHE);
        if (is_array($cached) && isset($cached['custom']) && $cached['custom'] === $custom) {
            return $cached['value'];
        }

        $best = null;
        foreach ($custom !== '' ? [$custom] : self::candidates() as $candidate) {
            $probe = Launcher::probe($candidate);
            if ($probe['ok'] && $probe['ssh2']) {
                $best = ['path' => $candidate, 'probe' => $probe];
                break;
            }
            if ($probe['ok'] && $best === null) {
                $best = ['path' => $candidate, 'probe' => $probe];
            }
        }
        if ($best === null) {
            $best = ['path' => $custom, 'probe' => ['ok' => false, 'ssh2' => false, 'version' => '', 'sapi' => '', 'error' => 'PHP CLI não encontrado. Informe o caminho em Configurações.']];
        }
        set_transient(self::CLI_CACHE, ['custom' => $custom, 'value' => $best], 10 * MINUTE_IN_SECONDS);
        return $best;
    }

    public static function clearCache()
    {
        delete_transient(self::CLI_CACHE);
    }

    private static function candidates()
    {
        $v  = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $nv = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
        $c  = [];
        if (defined('PHP_BINDIR')) {
            $c[] = PHP_BINDIR . '/php';
        }
        array_push($c, '/usr/bin/php', '/usr/local/bin/php', "/usr/bin/php{$v}", "/usr/local/bin/php{$v}", "/opt/remi/php{$nv}/root/usr/bin/php", "/opt/cpanel/ea-php{$nv}/root/usr/bin/php");
        if (PHP_BINARY !== '' && preg_match('#/php(\d+(\.\d+)?)?$#', PHP_BINARY)) {
            $c[] = PHP_BINARY;
        }
        return array_values(array_unique($c));
    }

    /**
     * @return array<int,array{id:string,label:string,ok:bool,level:string,detail:string}>
     */
    public static function checks()
    {
        $out = [];
        $add = static function ($id, $label, $ok, $level, $detail = '') use (&$out) {
            $out[] = ['id' => $id, 'label' => $label, 'ok' => (bool) $ok, 'level' => $level, 'detail' => $detail];
        };

        $add('os', __('Sistema operacional Unix/Linux', 'cisco-network-manager'), PHP_OS_FAMILY !== 'Windows', 'error',
            __('Os workers usam sockets Unix e /bin/sh. Windows não é suportado.', 'cisco-network-manager'));
        $add('ssh2_web', __('Extensão PHP SSH2 (PHP do servidor web)', 'cisco-network-manager'), extension_loaded('ssh2'), 'error',
            extension_loaded('ssh2') ? 'ssh2 ' . phpversion('ssh2') : __('Necessária para testar conexões e executar consultas.', 'cisco-network-manager'));

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $procOk   = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
        $add('proc_open', __('Função proc_open habilitada', 'cisco-network-manager'), $procOk, 'error',
            __('Necessária para iniciar o worker de sessão persistente (PHP CLI).', 'cisco-network-manager'));

        $cli = $procOk ? self::phpCli() : ['path' => '', 'probe' => ['ok' => false, 'ssh2' => false, 'version' => '', 'error' => '']];
        $add('php_cli', __('PHP CLI localizado', 'cisco-network-manager'), $cli['probe']['ok'], 'error',
            $cli['probe']['ok'] ? $cli['path'] . ' (PHP ' . $cli['probe']['version'] . ')' : $cli['probe']['error']);
        $add('ssh2_cli', __('Extensão SSH2 no PHP CLI', 'cisco-network-manager'), $cli['probe']['ok'] && $cli['probe']['ssh2'], 'error',
            __('O worker roda no PHP CLI, que pode ter um php.ini diferente do PHP-FPM/Apache.', 'cisco-network-manager'));

        $add('sodium', __('Extensão sodium (criptografia das credenciais)', 'cisco-network-manager'), Crypto::available(), 'error');
        $add('openssl', __('Extensão openssl (derivar chave pública de chaves RSA/ECDSA)', 'cisco-network-manager'), extension_loaded('openssl'), 'warning');
        $add('mbstring', __('Extensão mbstring', 'cisco-network-manager'), extension_loaded('mbstring'), 'warning');

        $bootstrap = self::composerPackageVersion('twbs/bootstrap');
        $bootstrapOk = $bootstrap !== '' && version_compare($bootstrap, '5.2.3', '>=') && version_compare($bootstrap, '6.0.0', '<');
        $add('composer_bootstrap', __('Composer: Bootstrap 5', 'cisco-network-manager'), $bootstrapOk, 'warning',
            $bootstrapOk ? 'twbs/bootstrap ' . $bootstrap : ($bootstrap !== '' ? 'Versão detectada: ' . $bootstrap . '. Requer ^5.2.3.' : 'Pacote ausente. Execute composer require twbs/bootstrap:^5.2.3 no diretório pai do plugin.'));

        $bootstrapTable = self::composerPackageVersion('wenzhixin/bootstrap-table');
        $bootstrapTableOk = $bootstrapTable !== '' && version_compare($bootstrapTable, '1.28.0', '>=') && version_compare($bootstrapTable, '2.0.0', '<');
        $add('composer_bootstrap_table', __('Composer: Bootstrap Table', 'cisco-network-manager'), $bootstrapTableOk, 'warning',
            $bootstrapTableOk ? 'wenzhixin/bootstrap-table ' . $bootstrapTable : ($bootstrapTable !== '' ? 'Versão detectada: ' . $bootstrapTable . '. Requer ^1.28.' : 'Pacote ausente. Execute composer require wenzhixin/bootstrap-table:^1.28 no diretório pai do plugin.'));

        $src = Crypto::available() ? Crypto::keySource() : 'missing';
        $add('crypto_key', __('Chave de criptografia fora do banco de dados', 'cisco-network-manager'), $src !== 'missing' && $src !== 'invalid', 'error',
            $src === 'constant' ? __('Definida por CNM_ENCRYPTION_KEY (wp-config.php).', 'cisco-network-manager')
                : ($src === 'invalid' ? __('A chave configurada não é válida. Use base64 de exatamente 32 bytes em CNM_ENCRYPTION_KEY ou no arquivo de chave.', 'cisco-network-manager')
                    : ($src === 'missing' ? __('Ausente. Ao ativar o plugin, ele tenta gerar uma chave em wp-content/cnm-secrets/encryption-key.php. Se falhar, verifique as permissões ou defina CNM_ENCRYPTION_KEY no wp-config.php.', 'cisco-network-manager')
                        : __('Arquivo em wp-content/cnm-secrets (o .htaccess só protege o Apache: no nginx bloqueie esse caminho). Recomenda-se CNM_ENCRYPTION_KEY em wp-config.php (fora do diretório web).', 'cisco-network-manager'))));

        $rt = Runtime::check();
        $add('runtime', __('Diretório de execução seguro (0700)', 'cisco-network-manager'), $rt['ok'], 'error', $rt['message']);
        $add('https', __('Acesso via HTTPS', 'cisco-network-manager'), is_ssl(), 'warning',
            __('Comandos e dados trafegam entre o navegador e o WordPress; use HTTPS.', 'cisco-network-manager'));
        $add('wp_cron', __('WP-Cron ativo (monitoramento agendado)', 'cisco-network-manager'), !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON), 'warning',
            __('Se desativado, agende "wp cron event run --due-now" no cron do sistema.', 'cisco-network-manager'));

        return $out;
    }

    /** Resolve versões sem carregar o autoloader do projeto pai. */
    private static function composerPackageVersion($name)
    {
        $file = dirname(CNM_DIR) . '/vendor/composer/installed.json';
        if (!is_readable($file)) return '';
        $data = json_decode((string) file_get_contents($file), true);
        $packages = isset($data['packages']) && is_array($data['packages']) ? $data['packages'] : $data;
        if (!is_array($packages)) return '';
        foreach ($packages as $package) {
            if (is_array($package) && isset($package['name'], $package['version']) && $package['name'] === $name) {
                return ltrim((string) $package['version'], 'v');
            }
        }
        return '';
    }

    /** Falhas que impedem o uso do terminal/consultas. */
    public static function blockingErrors()
    {
        return array_values(array_filter(self::checks(), static function ($c) {
            return !$c['ok'] && $c['level'] === 'error';
        }));
    }

    /** Instruções para habilitar a extensão ssh2. */
    public static function sshHelp()
    {
        return [
            'Debian/Ubuntu' => 'sudo apt install php-ssh2   # ou php8.3-ssh2' . "\n" . 'sudo systemctl restart php8.3-fpm apache2   # ajuste ao seu serviço',
            'RHEL/Alma/Rocky (Remi/EPEL)' => 'sudo dnf install php-pecl-ssh2' . "\n" . 'sudo systemctl restart php-fpm httpd',
            'PECL (qualquer Linux)' => 'sudo apt install libssh2-1-dev php-dev   # ou: dnf install libssh2-devel php-devel' . "\n"
                . 'sudo pecl install ssh2-1.3.1' . "\n" . 'echo "extension=ssh2.so" | sudo tee /etc/php/8.3/mods-available/ssh2.ini' . "\n" . 'sudo phpenmod ssh2',
            'Docker (imagem php:fpm)' => 'apt-get update && apt-get install -y libssh2-1-dev' . "\n" . 'pecl install ssh2-1.3.1 && docker-php-ext-enable ssh2',
            'cPanel/CloudLinux' => 'Select PHP Version > Extensions > marque "ssh2".',
            'Importante' => 'Habilite a extensão no PHP do servidor web (FPM/Apache) E no PHP CLI (php -m | grep ssh2).',
        ];
    }
}
