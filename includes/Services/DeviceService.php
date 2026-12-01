<?php
/**
 * Cadastro de equipamentos, credenciais protegidas, teste de conexão e confiança da chave de host.
 */

namespace CiscoNM\Services;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Parsers\CiscoParser;
use CiscoNM\Ssh\CliSession;
use CiscoNM\Ssh\Connection;
use CiscoNM\Ssh\SshException;
use CiscoNM\Support\Crypto;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\RateLimiter;
use CiscoNM\Support\Runtime;

final class DeviceService
{
    const OS_LIST   = ['IOS', 'IOS-XE', 'CME'];
    const TYPE_LIST = ['router', 'switch', 'cme', 'other'];
    const TYPE_LABELS = ['router' => 'Roteador', 'switch' => 'Switch', 'cme' => 'CME', 'other' => 'Outros'];

    /** Catálogo de modelos recebido para o seletor; o ano é apenas informativo. */
    public static function modelCatalog()
    {
        return [
            'router' => self::parseModelLines(<<<'CATALOG'
Cisco AGS / AGS+|1986–1988
Cisco IGS|1988–1989
Cisco 400 Series|1990
Cisco 700 Series|1992
Cisco 1000 Series|1993
Cisco 1600 Series|1996
Cisco 1700 Series|1999
Cisco 2500 Series|1993
Cisco 2600 Series|1998
Cisco 3600 Series|1996
Cisco 3700 Series|2002
Cisco 3800 Series|2004
Cisco 1800 ISR|2004
Cisco 2800 ISR|2004
Cisco 3800 ISR|2004
Cisco 7200 Series|1996
Cisco 7300 Series|2003
Cisco 7400 Series|1999
Cisco 7500 Series|1995
Cisco 7600 Series|2002
Cisco 10000 Series|2001
Cisco 12000 Series|1999
Cisco 1400 Series|1999
Cisco 1900 ISR|2009
Cisco 2900 ISR|2009
Cisco 3900 ISR|2009
Cisco 800 Series|1998
Cisco 800 ISR|2013
Cisco 900 ISR|2015
Cisco 1100 ISR|2017
Cisco 4000 ISR|2013
Cisco 4200 ISR|2014
Cisco 4300 ISR|2014
Cisco 4400 ISR|2013
Cisco ASR 1000|2008
Cisco ASR 900|2011
Cisco ASR 920|2014
Cisco ASR 9000|2008
Cisco ASR 901|2011
Cisco ASR 1001|2012
Cisco ASR 1002|2008
Cisco ASR 1004|2008
Cisco ASR 1006|2008
Cisco ASR 1009|2015
Cisco ASR 1013|2015
Cisco NCS 500|2015
Cisco NCS 540|2018
Cisco NCS 560|2018
Cisco NCS 5500|2015
Cisco NCS 5700|2019
Cisco NCS 6000|2013
Cisco CRS-1|2004
Cisco CRS-3|2010
Cisco CRS-X|2013
Cisco Catalyst 8200|2020
Cisco Catalyst 8300|2020
Cisco Catalyst 8500|2020
Cisco Catalyst 8500L|2021
Cisco 8000 Series|2020
Cisco 8100 Secure Router|2023
Cisco 8200 Secure Router|2023
Cisco 8300 Secure Router|2023
Cisco 8400 Secure Router|2023
Cisco 8500 Secure Router|2023
Cisco 8600 Secure Router|2023
Cisco IR1100|2019
Cisco IR1800|2021
Cisco IR8300|2022
Cisco IR8100|2022
Cisco ESR6300|2019
Cisco Meraki MX|2012
CATALOG),
            'switch' => self::parseModelLines(<<<'CATALOG'
Cisco Catalyst 1600|1995
Cisco Catalyst 1700|1996
Cisco Catalyst 1900|1996
Cisco Catalyst 2100|1997
Cisco Catalyst 2200|1997
Cisco Catalyst 2900|1998
Cisco Catalyst 2900 XL|1998
Cisco Catalyst 2900 LRE|2001
Cisco Catalyst 2940|2003
Cisco Catalyst 2950|2001
Cisco Catalyst 2955|2003
Cisco Catalyst 2960|2006
Cisco Catalyst 2960-S|2010
Cisco Catalyst 2960-C|2010
Cisco Catalyst 2960-X|2013
Cisco Catalyst 2960-XR|2014
Cisco Catalyst 2960-L|2016
Cisco Catalyst 2960-Plus|2011
Cisco Catalyst 2970|2004
Cisco Catalyst 2975|2008
Cisco Catalyst 3560|2003
Cisco Catalyst 3560-E|2007
Cisco Catalyst 3560-X|2010
Cisco Catalyst 3560-C|2011
Cisco Catalyst 3560-CX|2015
Cisco Catalyst 3560-F|2009
Cisco Catalyst 3650|2013
Cisco Catalyst 3750|2003
Cisco Catalyst 3750-E|2007
Cisco Catalyst 3750-X|2010
Cisco Catalyst 3750 Metro|2005
Cisco Catalyst 3850|2013
Cisco Catalyst 4500|1999
Cisco Catalyst 4500-E|2006
Cisco Catalyst 4500-X|2011
Cisco Catalyst 4900|2004
Cisco Catalyst 5000|1993
Cisco Catalyst 5500|1996
Cisco Catalyst 6000|1999
Cisco Catalyst 6500|1999
Cisco Catalyst 6500-E|2007
Cisco Catalyst 6800|2013
Cisco Catalyst 6807-XL|2014
Cisco Catalyst 6900|2010
Cisco Catalyst 8500|1998
Cisco Catalyst 9200|2018
Cisco Catalyst 9200L|2018
Cisco Catalyst 9200CX|2022
Cisco Catalyst 9300|2017
Cisco Catalyst 9300L|2018
Cisco Catalyst 9300X|2021
Cisco Catalyst 9400|2017
Cisco Catalyst 9400X|2022
Cisco Catalyst 9500|2017
Cisco Catalyst 9500X|2022
Cisco Catalyst 9600|2019
Cisco Catalyst 9600X|2022
Cisco Catalyst 9350 Smart Switch|2025
Cisco Catalyst 9550 Smart Switch|2025
Cisco Catalyst 9610 Smart Switch|2025
Cisco Nexus 1000V|2009
Cisco Nexus 2000|2009
Cisco Nexus 3000|2010
Cisco Nexus 4000|2008
Cisco Nexus 5000|2008
Cisco Nexus 6000|2013
Cisco Nexus 7000|2008
Cisco Nexus 9000|2013
Cisco MDS 9000|2002
Cisco Business 100 Series|2019
Cisco Business 200 Series|2019
Cisco Business 250 Series|2020
Cisco Business 350 Series|2020
Cisco Catalyst 1000|2019
Cisco Catalyst 1200|2024
Cisco Catalyst 1300|2024
Cisco Catalyst 1300X|2025
Cisco IE 2000|2008
Cisco IE 3000|2006
Cisco IE 4000|2014
Cisco IE 4010|2015
Cisco IE 5000|2015
Cisco IE 3100|2022
Cisco IE 3200|2019
Cisco IE 3300|2019
Cisco IE 3400|2019
Cisco IE 3500|2023
Cisco IE 9300|2023
Cisco Meraki MS|2012
CATALOG),
            'cme' => [],
            'other' => [],
        ];
    }

    private static function parseModelLines($lines)
    {
        $models = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($lines)) as $line) {
            if ($line === '') continue;
            $parts = explode('|', $line, 2);
            if (count($parts) === 2) $models[$parts[0]] = $parts[1];
        }
        return $models;
    }

    /**
     * Valida/sanitiza o formulário e produz a linha para gravação (segredos já criptografados).
     * Campos de segredo vazios na edição mantêm o valor atual.
     *
     * @param array      $in       Dados brutos (ex.: $_POST já "unslashed")
     * @param array|null $existing Linha atual (edição)
     * @return array|\WP_Error
     */
    public static function prepare(array $in, $existing = null)
    {
        $errors = [];
        $text   = static function ($key, $max) use ($in) {
            return mb_substr(sanitize_text_field(isset($in[$key]) ? (string) $in[$key] : ''), 0, $max);
        };

        $name = $text('name', 100);
        if ($name === '') {
            $errors[] = __('Informe o nome do equipamento.', 'cisco-network-manager');
        }
        $ipInput = trim(isset($in['ip_address']) ? (string) $in['ip_address'] : '');
        $addressPort = null;
        $ip = self::normalizeHost($ipInput, $addressPort);
        if ($ip === '') {
            $errors[] = __('Endereço IP ou hostname inválido.', 'cisco-network-manager');
        } elseif (!IpGuard::targetAllowed($ip)) {
            $errors[] = __('Este IP está fora das faixas de destino permitidas (Configurações).', 'cisco-network-manager');
        }
        $port = $addressPort !== null ? $addressPort : (isset($in['port']) && $in['port'] !== '' ? (int) $in['port'] : 22);
        if ($port < 1 || $port > 65535) {
            $errors[] = __('Porta SSH inválida.', 'cisco-network-manager');
        }
        $username = $text('username', 100);
        if ($username === '') {
            $errors[] = __('Informe o usuário SSH.', 'cisco-network-manager');
        }
        $hostname = $text('hostname', 100);
        if ($hostname !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $hostname)) {
            $errors[] = __('Hostname inválido (use letras, números, ponto, hífen e sublinhado).', 'cisco-network-manager');
        }

        $authType = isset($in['auth_type']) && $in['auth_type'] === 'key' ? 'key' : 'password';
        $os       = isset($in['operating_system']) && in_array($in['operating_system'], self::OS_LIST, true) ? $in['operating_system'] : 'IOS';
        $type     = isset($in['device_type']) && in_array($in['device_type'], self::TYPE_LIST, true) ? $in['device_type'] : 'router';
        $model    = $text('model', 100);
        $catalog  = self::modelCatalog();
        $legacyModel = $existing && $existing['device_type'] === $type && $existing['model'] === $model;
        if ($model !== '' && !empty($catalog[$type]) && !isset($catalog[$type][$model]) && !$legacyModel) {
            $errors[] = __('Selecione um modelo disponível para o tipo de equipamento escolhido.', 'cisco-network-manager');
        }

        $row = [
            'name' => $name, 'hostname' => $hostname, 'ip_address' => $ip, 'port' => $port, 'vendor' => 'Cisco',
            'username' => $username, 'auth_type' => $authType, 'device_type' => $type, 'model' => $model,
            'operating_system' => $os,
            'ssh_compat' => isset($in['ssh_compat']) && $in['ssh_compat'] === 'legacy' ? 'legacy' : 'auto',
            'status' => isset($in['status']) && $in['status'] === 'inactive' ? 'inactive' : 'active',
            'monitor_enabled' => empty($in['monitor_enabled']) ? 0 : 1,
            'notes' => mb_substr(sanitize_textarea_field(isset($in['notes']) ? (string) $in['notes'] : ''), 0, 2000),
        ];

        // Segredos: só são regravados quando enviados.
        $password = isset($in['password']) ? (string) $in['password'] : '';
        $key      = isset($in['private_key']) ? trim((string) $in['private_key']) : '';
        $enable   = isset($in['enable_password']) ? (string) $in['enable_password'] : '';

        try {
            if ($password !== '') {
                $row['password_encrypted'] = Crypto::encrypt($password);
            }
            if ($key !== '') {
                if (!preg_match('/^-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $key)) {
                    $errors[] = __('A chave privada deve estar em formato PEM/OpenSSH (-----BEGIN ... PRIVATE KEY-----).', 'cisco-network-manager');
                } else {
                    $row['private_key_encrypted'] = Crypto::encrypt(wp_json_encode([
                        'private'    => $key,
                        'public'     => trim(isset($in['public_key']) ? (string) $in['public_key'] : ''),
                        'passphrase' => isset($in['key_passphrase']) ? (string) $in['key_passphrase'] : '',
                    ]));
                }
            }
            if ($enable !== '') {
                $row['enable_password_encrypted'] = Crypto::encrypt($enable);
            } elseif (!empty($in['clear_enable'])) {
                $row['enable_password_encrypted'] = null;
            }
        } catch (\Throwable $e) {
            $errors[] = __('Não foi possível proteger as credenciais: ', 'cisco-network-manager') . $e->getMessage();
        }

        $hasPassword = isset($row['password_encrypted']) || ($existing && $existing['password_encrypted'] !== null && $existing['password_encrypted'] !== '');
        $hasKey      = isset($row['private_key_encrypted']) || ($existing && $existing['private_key_encrypted'] !== null && $existing['private_key_encrypted'] !== '');
        if ($authType === 'password' && !$hasPassword) {
            $errors[] = __('Informe a senha SSH.', 'cisco-network-manager');
        }
        if ($authType === 'key' && !$hasKey) {
            $errors[] = __('Informe a chave privada.', 'cisco-network-manager');
        }

        // Mudou o destino? A identidade (chave de host) precisa ser confiada de novo.
        if ($existing && ($existing['ip_address'] !== $ip || (int) $existing['port'] !== $port)) {
            $row['host_fingerprint'] = '';
        }

        if ($errors) {
            return new \WP_Error('cnm_invalid_device', implode(' ', $errors), ['status' => 400]);
        }
        return $row;
    }

    /** Normaliza URL/host para o nome usado por SSH; porta explícita no endereço prevalece. */
    private static function normalizeHost($input, &$port)
    {
        $port = null;
        $host = trim((string) $input);
        if (preg_match('/[\\x00-\\x20\\\\?#]/', $host)) { return ''; }
        $host = preg_replace('#^https?://#i', '', $host);
        $host = rtrim($host, '/');
        if ($host === '' || strpos($host, '/') !== false) { return ''; }
        if (preg_match('/^\\[([0-9a-f:]+)\\](?::([0-9]{1,5}))?$/i', $host, $m)) {
            $host = $m[1];
            if (isset($m[2]) && $m[2] !== '') { $port = (int) $m[2]; }
        } elseif (preg_match('/^(.+):([0-9]{1,5})$/', $host, $m) && strpos($m[1], ':') === false) {
            $host = $m[1]; $port = (int) $m[2];
        }
        if (IpGuard::isValidIp($host)) { return $host; }
        if (strlen($host) > 191 || !preg_match('/^(?=.{1,191}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/', $host)) { return ''; }
        return strtolower($host);
    }

    /** @return int|\WP_Error id do equipamento */
    public static function save(array $in, $id = 0)
    {
        $existing = $id ? RouterRepository::find($id) : null;
        if ($id && !$existing) {
            return new \WP_Error('cnm_not_found', __('Equipamento não encontrado.', 'cisco-network-manager'), ['status' => 404]);
        }
        $row = self::prepare($in, $existing);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($existing) {
            RouterRepository::update($id, $row);
            Logger::log('device.update', ['router_id' => $id, 'result_summary' => $row['name']]);
            return (int) $id;
        }
        $newId = RouterRepository::insert($row);
        if (!$newId) {
            return new \WP_Error('cnm_db', __('Falha ao gravar no banco de dados.', 'cisco-network-manager'), ['status' => 500]);
        }
        Logger::log('device.create', ['router_id' => $newId, 'result_summary' => $row['name']]);
        return $newId;
    }

    public static function delete($id)
    {
        $router = RouterRepository::find($id);
        if (!$router) {
            return false;
        }
        foreach (\CiscoNM\Database\SessionRepository::listDetailed(null, true, 500) as $s) {
            if ((int) $s['router_id'] === (int) $id) {
                SessionManager::close($s, 'device_deleted');
            }
        }
        RouterRepository::delete($id);
        Logger::log('device.delete', ['router_id' => $id, 'result_summary' => $router['name']]);
        return true;
    }

    /**
     * Configuração de conexão com segredos DESCRIPTOGRAFADOS. Uso interno: nunca devolver ao navegador.
     *
     * @throws \RuntimeException se as credenciais não puderem ser lidas
     */
    public static function connectionConfig(array $router)
    {
        self::assertTargetAllowed($router);
        $cfg = [
            'host' => $router['ip_address'], 'port' => (int) $router['port'], 'username' => $router['username'],
            'auth_type' => $router['auth_type'], 'password' => '', 'private_key' => '', 'public_key' => '', 'passphrase' => '',
            'enable_secret' => '', 'expected_fingerprint' => $router['host_fingerprint'], 'compat' => $router['ssh_compat'],
        ];
        try {
            if ($router['auth_type'] === 'key') {
                if (empty($router['private_key_encrypted'])) {
                    throw new CredentialsException('Chave privada não cadastrada.');
                }
                $bundle = json_decode(Crypto::decrypt((string) $router['private_key_encrypted']), true);
                if (!is_array($bundle) || empty($bundle['private'])) {
                    throw new CredentialsException('Chave privada armazenada em formato inválido.');
                }
                $cfg['private_key'] = (string) $bundle['private'];
                $cfg['public_key']  = (string) ($bundle['public'] ?? '');
                $cfg['passphrase']  = (string) ($bundle['passphrase'] ?? '');
            } else {
                if (empty($router['password_encrypted'])) {
                    throw new CredentialsException('Senha SSH não cadastrada.');
                }
                $cfg['password'] = Crypto::decrypt((string) $router['password_encrypted']);
            }
            if (!empty($router['enable_password_encrypted'])) {
                $cfg['enable_secret'] = Crypto::decrypt((string) $router['enable_password_encrypted']);
            }
        } catch (CredentialsException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CredentialsException('Não foi possível descriptografar as credenciais. A chave mestra pode estar ausente, inválida ou diferente da usada no cadastro.', 0, $e);
        }
        return $cfg;
    }

    /**
     * A lista de destinos autorizados (Configurações > Segurança) pode ter sido restringida depois do
     * cadastro: ela é revalidada em TODA conexão, não só ao salvar o equipamento.
     */
    public static function targetAllowed(array $router)
    {
        return IpGuard::targetAllowed((string) $router['ip_address']);
    }

    /** @throws SshException */
    private static function assertTargetAllowed(array $router)
    {
        if (!self::targetAllowed($router)) {
            throw new SshException(
                'O endereço deste equipamento não está na lista de destinos autorizados (Configurações > Segurança).',
                'target_denied'
            );
        }
    }

    /** Parte da configuração SEM credenciais (para ler o fingerprint sem autenticar). */
    private static function bareConfig(array $router)
    {
        self::assertTargetAllowed($router);
        return ['host' => $router['ip_address'], 'port' => (int) $router['port'], 'compat' => $router['ssh_compat'], 'connect_timeout' => 8];
    }

    /**
     * Testa a conexão. Ordem: fingerprint (sem credenciais) -> confiança -> autenticação -> CLI.
     *
     * @return array status: ok | untrusted | host_key_mismatch | unreachable | auth_failed | locked | error
     */
    public static function test($id)
    {
        $router = RouterRepository::find($id);
        if (!$router) {
            return ['status' => 'error', 'message' => __('Equipamento não encontrado.', 'cisco-network-manager')];
        }
        Logger::log('device.test.attempt', ['router_id' => $id, 'protocol' => 'SSH', 'status' => 'pending', 'result_summary' => 'teste de conexão iniciado']);
        $wait = RateLimiter::authLockRemaining($id);
        if ($wait > 0) {
            return ['status' => 'locked', 'retry_after' => $wait, 'message' => sprintf(__('Autenticação bloqueada temporariamente (%d s) após falhas consecutivas.', 'cisco-network-manager'), $wait)];
        }

        try {
            $presented = (new Connection(self::bareConfig($router)))->fetchFingerprint();
        } catch (SshException $e) {
            if ($e->reason() !== 'target_denied') {
                RouterRepository::markCheck($id, false); // destino negado pela política: o equipamento nem foi contatado
            }
            Logger::log('device.test', ['router_id' => $id, 'status' => 'error', 'result_summary' => $e->getMessage()]);
            return ['status' => $e->reason() === 'unreachable' ? 'unreachable' : 'error', 'message' => $e->getMessage()];
        }

        if ($router['host_fingerprint'] === '') {
            return ['status' => 'untrusted', 'fingerprint' => Connection::formatFingerprint($presented), 'raw' => $presented,
                'message' => __('A chave de host deste equipamento ainda não foi confiada. Confirme o fingerprint abaixo (compare com o equipamento por um canal seguro).', 'cisco-network-manager')];
        }
        if (!hash_equals($router['host_fingerprint'], $presented)) {
            RouterRepository::markCheck($id, true);
            Logger::log('hostkey.mismatch', ['router_id' => $id, 'status' => 'blocked', 'result_summary' => 'Esperado ' . Connection::formatFingerprint($router['host_fingerprint']) . ' / apresentado ' . Connection::formatFingerprint($presented)]);
            return ['status' => 'host_key_mismatch', 'fingerprint' => Connection::formatFingerprint($presented), 'expected' => Connection::formatFingerprint($router['host_fingerprint']),
                'message' => __('A chave de host MUDOU. Conexão recusada (possível MITM ou equipamento substituído).', 'cisco-network-manager')];
        }

        $start = microtime(true);
        try {
            $cfg  = self::connectionConfig($router);
            $conn = new Connection($cfg + ['runtime_dir' => self::runtimeDirOrEmpty()]);
            $conn->connect();
            $cli = new CliSession($conn, $cfg['enable_secret']);
            $cli->setAuditContext(['user_id' => get_current_user_id(), 'router_id' => $id, 'protocol' => 'ssh', 'category' => 'connection_test']);
            $cli->start();
            $info = CiscoParser::version($cli->run('show version', 25));
            $prompt = $cli->prompt();
            $priv   = $cli->isPrivileged();
            $cli->close();
        } catch (SshException $e) {
            if ($e->reason() === 'auth_failed') {
                RateLimiter::recordAuthFailure($id);
                Logger::log('auth.failure', ['router_id' => $id, 'status' => 'failed', 'result_summary' => 'Teste de conexão']);
                return ['status' => 'auth_failed', 'message' => $e->getMessage()];
            }
            Logger::log('device.test', ['router_id' => $id, 'status' => 'error', 'result_summary' => $e->getMessage()]);
            return ['status' => 'error', 'message' => $e->getMessage()];
        } catch (CredentialsException $e) {
            return ['status' => 'error', 'message' => __('Não foi possível descriptografar as credenciais. Confira a chave de criptografia usada quando foram cadastradas; se ela foi perdida, será necessário informar as credenciais novamente.', 'cisco-network-manager')];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => __('Falha ao preparar o teste de conexão com o equipamento.', 'cisco-network-manager')];
        }

        RateLimiter::clearAuth($id);
        RouterRepository::markCheck($id, true);
        Logger::log('device.test', ['router_id' => $id, 'status' => 'ok', 'execution_time' => (int) round((microtime(true) - $start) * 1000), 'result_summary' => 'Prompt ' . $prompt]);
        return ['status' => 'ok', 'prompt' => $prompt, 'privileged' => $priv, 'info' => $info, 'fingerprint' => Connection::formatFingerprint($presented)];
    }

    /**
     * Passa a confiar no fingerprint. Relê o fingerprint AO VIVO e só grava se for idêntico ao
     * informado pelo administrador (evita confiar em valor antigo/forjado).
     *
     * @return array|\WP_Error
     */
    public static function trust($id, $fingerprint)
    {
        $router = RouterRepository::find($id);
        if (!$router) {
            return new \WP_Error('cnm_not_found', __('Equipamento não encontrado.', 'cisco-network-manager'), ['status' => 404]);
        }
        $wanted = Connection::normalizeFingerprint($fingerprint);
        if ($wanted === '') {
            return new \WP_Error('cnm_bad_fp', __('Fingerprint inválido.', 'cisco-network-manager'), ['status' => 400]);
        }
        try {
            $live = (new Connection(self::bareConfig($router)))->fetchFingerprint();
        } catch (SshException $e) {
            return new \WP_Error('cnm_unreachable', $e->getMessage(), ['status' => 502]);
        }
        if (!hash_equals($wanted, $live)) {
            return new \WP_Error('cnm_fp_changed', __('O fingerprint apresentado agora é diferente do informado. Nada foi alterado.', 'cisco-network-manager'), ['status' => 409]);
        }
        $previous = (string) $router['host_fingerprint'];
        RouterRepository::update($id, ['host_fingerprint' => $live]);
        Logger::log('hostkey.trust', [
            'router_id' => $id, 'status' => 'ok',
            'result_summary' => Connection::formatFingerprint($live) . ($previous !== '' && $previous !== $live ? ' (substitui ' . Connection::formatFingerprint($previous) . ')' : ''),
        ]);
        return ['fingerprint' => Connection::formatFingerprint($live)];
    }

    private static function runtimeDirOrEmpty()
    {
        try {
            return Runtime::dir();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
