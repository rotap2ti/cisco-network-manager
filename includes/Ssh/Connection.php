<?php
/**
 * Conexão SSH usando exclusivamente a extensão PHP SSH2.
 *
 * Ordem de segurança: conectar -> VERIFICAR a chave de host -> só então autenticar.
 * Credenciais nunca são enviadas a um host cuja identidade não foi verificada.
 *
 * Sem dependência do WordPress (usado também pelo worker CLI).
 */

namespace CiscoNM\Ssh;

final class Connection
{
    /** @var array */
    private $cfg;
    /** @var resource|null */
    private $conn = null;

    /**
     * @param array $cfg host, port, username, auth_type (password|key), password, private_key,
     *                   public_key, passphrase, expected_fingerprint, compat (auto|legacy),
     *                   connect_timeout, runtime_dir
     */
    public function __construct(array $cfg)
    {
        $this->cfg = $cfg + [
            'port' => 22, 'username' => '', 'auth_type' => 'password', 'password' => '', 'private_key' => '',
            'public_key' => '', 'passphrase' => '', 'expected_fingerprint' => '', 'compat' => 'auto',
            'connect_timeout' => 8, 'runtime_dir' => '',
        ];
    }

    public static function available()
    {
        return extension_loaded('ssh2') && function_exists('ssh2_shell');
    }

    /** SHA1 hex maiúsculo -> "SHA1:AA:BB:..." (exibição). */
    public static function formatFingerprint($hex)
    {
        $hex = self::normalizeFingerprint($hex);
        return $hex === '' ? '' : 'SHA1:' . implode(':', str_split($hex, 2));
    }

    /** Aceita "SHA1:aa:bb", "aa:bb..." ou hex puro; retorna hex maiúsculo de 40 caracteres ou ''. */
    public static function normalizeFingerprint($value)
    {
        $value = strtoupper((string) preg_replace('/^\s*SHA1:/i', '', (string) $value));
        $value = preg_replace('/[^0-9A-F]/', '', $value);
        return strlen($value) === 40 ? $value : '';
    }

    /**
     * Abre a conexão TCP/SSH e lê o fingerprint SEM enviar credenciais.
     *
     * @return string SHA1 hex maiúsculo
     */
    public function fetchFingerprint()
    {
        $this->open();
        $fp = $this->presentedFingerprint();
        $this->close();
        return $fp;
    }

    /** Conecta, valida a chave de host e autentica. */
    public function connect()
    {
        $this->open();
        $presented = $this->presentedFingerprint();
        $expected  = self::normalizeFingerprint($this->cfg['expected_fingerprint']);

        if ($expected === '') {
            $this->close();
            throw new SshException(
                'A identidade (chave de host) do equipamento ainda não foi confiada. Teste a conexão e confirme o fingerprint.',
                'host_key_unknown',
                $presented
            );
        }
        if (!hash_equals($expected, $presented)) {
            $this->close();
            throw new SshException(
                'A chave de host do equipamento mudou (' . self::formatFingerprint($presented) . '). Conexão recusada: possível ataque man-in-the-middle ou equipamento substituído.',
                'host_key_mismatch',
                $presented
            );
        }
        $this->authenticate();
    }

    /** @return resource Stream do shell interativo (não bloqueante). */
    public function openShell($cols = 120, $rows = 40)
    {
        $this->requireConnected();
        $shell = @ssh2_shell($this->conn, 'xterm', null, (int) $cols, (int) $rows, SSH2_TERM_UNIT_CHARS);
        if (!$shell) {
            throw new SshException('Não foi possível abrir o terminal SSH (ssh2_shell).', 'shell_failed');
        }
        stream_set_blocking($shell, false);
        return $shell;
    }

    /** Executa um único comando via canal exec (sem pty). */
    public function exec($command, $timeout = 20)
    {
        $this->requireConnected();
        $stream = @ssh2_exec($this->conn, $command);
        if (!$stream) {
            throw new SshException('Falha ao executar o comando (ssh2_exec).', 'shell_failed');
        }
        $err = ssh2_fetch_stream($stream, SSH2_STREAM_STDERR);
        stream_set_blocking($stream, true);
        stream_set_blocking($err, true);
        stream_set_timeout($stream, (int) $timeout);
        $out = (string) stream_get_contents($stream);
        $out .= (string) stream_get_contents($err);
        fclose($err);
        fclose($stream);
        return $out;
    }

    public function close()
    {
        if ($this->conn !== null && function_exists('ssh2_disconnect')) {
            @ssh2_disconnect($this->conn);
        }
        $this->conn = null;
    }

    // ------------------------------------------------------------------ interno

    private function open()
    {
        if (!self::available()) {
            throw new SshException('A extensão PHP SSH2 não está instalada/habilitada.', 'extension_missing');
        }
        $host    = (string) $this->cfg['host'];
        $port    = (int) $this->cfg['port'];
        $timeout = max(2, (int) $this->cfg['connect_timeout']);

        // Sonda TCP: falha rápido e com mensagem clara (ssh2_connect não tem timeout de conexão).
        $target = strpos($host, ':') !== false ? "[{$host}]" : $host;
        $errno  = 0;
        $errstr = '';
        $probe  = @stream_socket_client("tcp://{$target}:{$port}", $errno, $errstr, $timeout);
        if (!$probe) {
            throw new SshException("Equipamento inacessível em {$host}:{$port} ({$errstr}).", 'unreachable');
        }
        fclose($probe);

        $previous = ini_set('default_socket_timeout', (string) $timeout);
        $methods  = $this->cfg['compat'] === 'legacy' ? $this->legacyMethods() : [];
        $conn     = @ssh2_connect($host, $port, $methods);
        if ($previous !== false) {
            ini_set('default_socket_timeout', $previous);
        }
        if (!$conn) {
            $last = error_get_last();
            throw new SshException(
                'Falha no handshake SSH com ' . $host . ':' . $port . ($last ? ' (' . $last['message'] . ')' : '')
                . '. Se o equipamento for antigo, use o perfil de compatibilidade "legacy".',
                'connect_failed'
            );
        }
        $this->conn = $conn;
    }

    private function presentedFingerprint()
    {
        $this->requireConnected();
        $fp = @ssh2_fingerprint($this->conn, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX);
        $fp = self::normalizeFingerprint(is_string($fp) ? $fp : '');
        if ($fp === '') {
            $this->close();
            throw new SshException('Não foi possível obter o fingerprint da chave de host.', 'connect_failed');
        }
        return $fp;
    }

    private function authenticate()
    {
        $user = (string) $this->cfg['username'];
        if ($user === '') {
            throw new SshException('Usuário SSH não informado.', 'auth_failed');
        }

        if ($this->cfg['auth_type'] === 'key') {
            $ok = $this->authenticateWithKey($user);
        } else {
            $ok = @ssh2_auth_password($this->conn, $user, (string) $this->cfg['password']);
        }

        if (!$ok) {
            $this->close();
            throw new SshException('Falha na autenticação SSH (usuário ou credencial inválidos).', 'auth_failed');
        }
    }

    private function authenticateWithKey($user)
    {
        $private = (string) $this->cfg['private_key'];
        $pass    = (string) $this->cfg['passphrase'];
        $public  = trim((string) $this->cfg['public_key']);
        if ($private === '') {
            throw new SshException('Chave privada não cadastrada.', 'key_invalid');
        }
        if ($public === '') {
            $public = $this->derivePublicKey($private, $pass);
        }

        // A extensão exige arquivos; ficam em disco apenas durante a autenticação.
        $dir  = $this->cfg['runtime_dir'] !== '' && is_dir($this->cfg['runtime_dir']) ? $this->cfg['runtime_dir'] : sys_get_temp_dir();
        $old  = umask(0077);
        $priv = tempnam($dir, 'cnmk');
        $pub  = tempnam($dir, 'cnmp');
        umask($old);
        if ($priv === false || $pub === false) {
            throw new SshException('Não foi possível criar arquivos temporários para a chave.', 'key_invalid');
        }
        try {
            file_put_contents($priv, rtrim($private) . "\n");
            file_put_contents($pub, $public . "\n");
            chmod($priv, 0600);
            return $pass !== ''
                ? @ssh2_auth_pubkey_file($this->conn, $user, $pub, $priv, $pass)
                : @ssh2_auth_pubkey_file($this->conn, $user, $pub, $priv);
        } finally {
            @unlink($priv);
            @unlink($pub);
        }
    }

    /** Deriva a chave pública OpenSSH (RSA/ECDSA) a partir da privada PEM. */
    private function derivePublicKey($privatePem, $passphrase)
    {
        $res = @openssl_pkey_get_private($privatePem, $passphrase);
        if (!$res) {
            throw new SshException(
                'Não foi possível ler a chave privada (formato/senha). Informe também a chave pública (obrigatório para Ed25519/formato OpenSSH).',
                'key_invalid'
            );
        }
        $d  = openssl_pkey_get_details($res);
        $ss = static function ($s) { return pack('N', strlen($s)) . $s; };
        $mp = static function ($bin) use ($ss) { return $ss(($bin !== '' && (ord($bin[0]) & 0x80) ? "\0" : '') . $bin); };

        if (isset($d['rsa'])) {
            $blob = $ss('ssh-rsa') . $mp($d['rsa']['e']) . $mp($d['rsa']['n']);
            return 'ssh-rsa ' . base64_encode($blob) . ' cnm';
        }
        if (isset($d['ec']['curve_name'])) {
            $map = ['prime256v1' => ['nistp256', 32], 'secp384r1' => ['nistp384', 48], 'secp521r1' => ['nistp521', 66]];
            if (isset($map[$d['ec']['curve_name']])) {
                list($id, $size) = $map[$d['ec']['curve_name']];
                $q    = "\x04" . str_pad($d['ec']['x'], $size, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], $size, "\0", STR_PAD_LEFT);
                $name = 'ecdsa-sha2-' . $id;
                return $name . ' ' . base64_encode($ss($name) . $ss($id) . $ss($q)) . ' cnm';
            }
        }
        throw new SshException('Tipo de chave não suportado para derivar a chave pública. Informe a chave pública manualmente.', 'key_invalid');
    }

    private function legacyMethods()
    {
        $ciphers = 'aes128-ctr,aes256-ctr,aes128-cbc,aes192-cbc,aes256-cbc,3des-cbc';
        $macs    = 'hmac-sha2-256,hmac-sha1';
        $dir     = ['crypt' => $ciphers, 'comp' => 'none', 'mac' => $macs];
        return [
            'kex'              => 'diffie-hellman-group14-sha1,diffie-hellman-group-exchange-sha1,diffie-hellman-group1-sha1',
            'hostkey'          => 'ssh-rsa,ssh-dss',
            'client_to_server' => $dir,
            'server_to_client' => $dir,
        ];
    }

    private function requireConnected()
    {
        if ($this->conn === null) {
            throw new SshException('Conexão SSH não está aberta.', 'closed');
        }
    }
}
