<?php
/**
 * Consultas pré-definidas (informações, interfaces, rotas, CPU/memória, vizinhos, VLANs...).
 *
 * O navegador escolhe apenas um "kind" da lista fechada abaixo: nenhum comando livre é aceito
 * aqui (o terminal é o caminho para comandos livres). Cada consulta abre UMA conexão curta,
 * executa os comandos e devolve a saída REAL do equipamento + uma versão interpretada.
 */

namespace CiscoNM\Services;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Parsers\CiscoParser as P;
use CiscoNM\Ssh\CliSession;
use CiscoNM\Ssh\Connection;
use CiscoNM\Ssh\SshException;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\Lock;
use CiscoNM\Support\RateLimiter;
use CiscoNM\Support\Runtime;

final class QueryService
{
    const MAX_OUTPUT = 524288; // por comando enviado ao navegador

    /**
     * kind => [label, cap, commands[ [comando, parser|null] ]]
     * Comandos que o equipamento não reconhece são marcados como "não suportados".
     */
    public static function kinds()
    {
        return [
            'info' => ['label' => 'Informações', 'cap' => Capabilities::VIEW, 'commands' => [
                ['show version', 'version'], ['show inventory', 'inventory'], ['show clock', null], ['show users', null],
            ]],
            'running_config' => ['label' => 'Configuração atual', 'cap' => Capabilities::VIEW_CONFIG, 'commands' => [['show running-config', null]]],
            'startup_config' => ['label' => 'Configuração de inicialização', 'cap' => Capabilities::VIEW_CONFIG, 'commands' => [['show startup-config', null]]],
            'interfaces' => ['label' => 'Interfaces', 'cap' => Capabilities::VIEW, 'commands' => [
                ['show ip interface brief', 'interfacesBrief'], ['show interfaces description', 'interfacesDescription'], ['show interfaces status', 'interfacesStatus'],
            ]],
            'interfaces_detail' => ['label' => 'Interfaces (detalhado)', 'cap' => Capabilities::VIEW, 'commands' => [['show interfaces', null]]],
            'routes' => ['label' => 'Rotas', 'cap' => Capabilities::VIEW, 'commands' => [
                ['show ip route', 'routes'], ['show ip route summary', null], ['show ip protocols', null],
            ]],
            'resources' => ['label' => 'CPU e memória', 'cap' => Capabilities::VIEW, 'commands' => [
                ['show processes cpu', 'cpu'], ['show processes memory', 'memory'], ['show memory statistics', 'memory'],
            ]],
            'neighbors' => ['label' => 'Vizinhos', 'cap' => Capabilities::VIEW, 'commands' => [
                ['show cdp neighbors detail', 'cdpDetail'], ['show lldp neighbors detail', 'lldpDetail'],
            ]],
            'vlans' => ['label' => 'VLANs', 'cap' => Capabilities::VIEW, 'device_types' => ['switch'], 'commands' => [['show vlan brief', 'vlanBrief']]],
        ];
    }

    /**
     * @return array|\WP_Error
     */
    public static function run($routerId, $kind, $userId)
    {
        $kinds = self::kinds();
        if (!isset($kinds[$kind])) {
            return new \WP_Error('cnm_kind', __('Consulta desconhecida.', 'cisco-network-manager'), ['status' => 400]);
        }
        $def = $kinds[$kind];
        if (!user_can($userId, $def['cap'])) {
            return new \WP_Error('cnm_forbidden', __('Você não tem permissão para esta consulta.', 'cisco-network-manager'), ['status' => 403]);
        }
        $router = RouterRepository::find($routerId);
        if (!$router || $router['status'] !== 'active') {
            return new \WP_Error('cnm_router', __('Equipamento não encontrado ou inativo.', 'cisco-network-manager'), ['status' => 404]);
        }
        if (!empty($def['device_types']) && !in_array($router['device_type'], $def['device_types'], true)) {
            return new \WP_Error('cnm_incompatible', __('Esta consulta não é compatível com o tipo do equipamento.', 'cisco-network-manager'), ['status' => 400]);
        }
        if ($router['host_fingerprint'] === '') {
            return new \WP_Error('cnm_untrusted', __('A chave de host ainda não foi confiada (Equipamentos > Testar conexão).', 'cisco-network-manager'), ['status' => 409]);
        }
        if (!DeviceService::targetAllowed($router)) {
            return new \WP_Error('cnm_target', __('O endereço deste equipamento não está na lista de destinos autorizados (Configurações > Segurança).', 'cisco-network-manager'), ['status' => 403]);
        }
        $wait = RateLimiter::authLockRemaining($routerId);
        if ($wait > 0) {
            return new \WP_Error('cnm_locked', sprintf(__('Equipamento bloqueado temporariamente (%d s).', 'cisco-network-manager'), $wait), ['status' => 429]);
        }
        if (!Lock::acquire('router_' . (int) $routerId, 90)) {
            return new \WP_Error('cnm_busy', __('Já existe uma consulta em andamento neste equipamento. Tente novamente em instantes.', 'cisco-network-manager'), ['status' => 409]);
        }

        $start   = microtime(true);
        $results = [];
        $priv    = false;
        try {
            @set_time_limit(120);
            $cfg  = DeviceService::connectionConfig($router);
            $conn = new Connection($cfg + ['runtime_dir' => self::runtimeDir()]);
            $conn->connect();
            $cli = new CliSession($conn, $cfg['enable_secret']);
            $cli->start();
            $priv = $cli->isPrivileged();

            foreach ($def['commands'] as $c) {
                $results[] = self::runCommand($cli, $c[0], $c[1]);
            }
            $cli->close();
        } catch (SshException $e) {
            Lock::release('router_' . (int) $routerId);
            if ($e->reason() === 'auth_failed') {
                RateLimiter::recordAuthFailure($routerId);
                Logger::log('auth.failure', ['user_id' => $userId, 'router_id' => $routerId, 'status' => 'failed', 'result_summary' => 'Consulta ' . $kind]);
            } elseif ($e->reason() === 'host_key_mismatch') {
                Logger::log('hostkey.mismatch', ['user_id' => $userId, 'router_id' => $routerId, 'status' => 'blocked', 'result_summary' => $e->getMessage()]);
            }
            RouterRepository::markCheck($routerId, $e->reason() !== 'unreachable');
            Logger::log('query', ['user_id' => $userId, 'router_id' => $routerId, 'status' => 'error', 'result_summary' => $kind . ': ' . $e->getMessage()]);
            return new \WP_Error('cnm_ssh_' . $e->reason(), $e->getMessage(), ['status' => $e->reason() === 'auth_failed' ? 401 : 502, 'reason' => $e->reason(), 'fingerprint' => Connection::formatFingerprint($e->fingerprint())]);
        } catch (CredentialsException $e) {
            Lock::release('router_' . (int) $routerId);
            return new \WP_Error('cnm_creds', __('Não foi possível descriptografar as credenciais. Confira a chave de criptografia usada quando foram cadastradas; se ela foi perdida, será necessário informar as credenciais novamente.', 'cisco-network-manager'), ['status' => 500]);
        } catch (\Throwable $e) {
            Lock::release('router_' . (int) $routerId);
            return new \WP_Error('cnm_query_error', __('Falha ao executar a consulta. Verifique os requisitos do servidor e a conexão com o equipamento.', 'cisco-network-manager'), ['status' => 500]);
        }
        Lock::release('router_' . (int) $routerId);

        RateLimiter::clearAuth($routerId);
        RouterRepository::markCheck($routerId, true);
        Logger::log('query', [
            'user_id' => $userId, 'router_id' => $routerId, 'status' => 'ok', 'execution_time' => (int) round((microtime(true) - $start) * 1000),
            'command' => implode('; ', array_map(static function ($c) { return $c[0]; }, $def['commands'])), 'result_summary' => $kind,
        ]);

        return ['kind' => $kind, 'label' => $def['label'], 'privileged' => $priv, 'collected_at' => gmdate('c'), 'results' => $results];
    }

    private static function runCommand(CliSession $cli, $command, $parser)
    {
        $res = ['command' => $command, 'supported' => true, 'output' => '', 'parsed' => null, 'truncated' => false, 'error' => null];
        try {
            $out = $cli->run($command, 40);
        } catch (SshException $e) {
            if ($e->reason() === 'closed') {
                throw $e;
            }
            $res['error']     = $e->getMessage();
            $res['supported'] = false;
            return $res;
        }
        if (self::isUnsupported($out)) {
            $res['supported'] = false;
            $res['output']    = $out;
            return $res;
        }
        if (strlen($out) > self::MAX_OUTPUT) {
            $out              = substr($out, 0, self::MAX_OUTPUT);
            $res['truncated'] = true;
        }
        $res['output'] = self::utf8($out);
        if ($parser !== null) {
            $res['parsed'] = call_user_func(['\\CiscoNM\\Parsers\\CiscoParser', $parser], $out);
        }
        return $res;
    }

    /** O equipamento recusou o comando (modelo/versão sem suporte ou sem privilégio). */
    public static function isUnsupported($output)
    {
        return (bool) preg_match('/^\s*% (?:Invalid input|Unknown command|Incomplete command|Ambiguous command|Unrecognized command)|Invalid input detected|Command authorization failed|% Authorization failed/mi', (string) $output);
    }

    private static function utf8($text)
    {
        return function_exists('mb_convert_encoding') ? mb_convert_encoding($text, 'UTF-8', 'UTF-8') : $text;
    }

    private static function runtimeDir()
    {
        try {
            return Runtime::dir();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
