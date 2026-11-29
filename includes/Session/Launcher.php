<?php
/**
 * Inicia o worker de sessão como processo destacado (PHP CLI).
 *
 * - O processo é criado via /bin/sh em segundo plano (setsid/nohup quando houver),
 *   para que o proc_open do PHP não fique aguardando o término do worker.
 * - A configuração (com credenciais) segue por um pipe (fd 3 -> stdin do worker):
 *   nunca vai para argv, variáveis de ambiente ou disco.
 * - O ambiente do worker é mínimo (não herda variáveis do WordPress/servidor web).
 *
 * Sem dependência do WordPress.
 */

namespace CiscoNM\Session;

final class Launcher
{
    /**
     * @param string $php       Binário do PHP CLI (com ssh2 habilitado).
     * @param string $worker    Caminho de bin/session-worker.php
     * @param array  $bootstrap Configuração enviada ao worker.
     * @param string $error     (saída) motivo da falha ao iniciar.
     * @return bool
     */
    public static function start($php, $worker, array $bootstrap, &$error = '')
    {
        if (!function_exists('proc_open')) {
            $error = 'A função proc_open está desabilitada no PHP (disable_functions).';
            return false;
        }
        if (!is_executable('/bin/sh')) {
            $error = '/bin/sh não está disponível (somente Linux/Unix são suportados).';
            return false;
        }

        $script = 'if command -v setsid >/dev/null 2>&1; then L=setsid; elif command -v nohup >/dev/null 2>&1; then L=nohup; else L=; fi; '
            . '$L "$@" <&3 >/dev/null 2>&1 3<&- &';
        $cmd = ['/bin/sh', '-c', $script, 'sh', $php, '-d', 'display_errors=0', '-d', 'max_execution_time=0', $worker];
        $env = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => sys_get_temp_dir(),
            'LANG' => 'C.UTF-8',
        ];
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
            3 => ['pipe', 'r'],
        ];

        $pipes = [];
        $proc  = @proc_open($cmd, $descriptors, $pipes, sys_get_temp_dir(), $env);
        if (!is_resource($proc)) {
            $error = 'proc_open falhou ao iniciar o worker.';
            return false;
        }
        $json    = json_encode($bootstrap, JSON_UNESCAPED_UNICODE);
        $written = @fwrite($pipes[3], (string) $json);
        fclose($pipes[3]);
        proc_close($proc); // aguarda apenas o /bin/sh, que sai logo após iniciar o worker em segundo plano

        if ($written === false || $written < strlen((string) $json)) {
            $error = 'Falha ao enviar a configuração ao worker.';
            return false;
        }
        return true;
    }

    /**
     * Executa o binário informado e verifica se é um PHP CLI com ssh2.
     *
     * @return array{ok:bool,ssh2:bool,version:string,sapi:string,error:string}
     */
    public static function probe($php)
    {
        $r = ['ok' => false, 'ssh2' => false, 'version' => '', 'sapi' => '', 'error' => ''];
        if (!function_exists('proc_open')) {
            $r['error'] = 'proc_open desabilitado.';
            return $r;
        }
        if ($php === '' || !is_file($php) || !is_executable($php)) {
            $r['error'] = 'Binário do PHP CLI não encontrado ou não executável.';
            return $r;
        }
        $code = 'echo PHP_SAPI, ":", PHP_VERSION, ":", (int) extension_loaded("ssh2");';
        $proc = @proc_open(
            [$php, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
            ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => sys_get_temp_dir()]
        );
        if (!is_resource($proc)) {
            $r['error'] = 'Não foi possível executar o binário informado.';
            return $r;
        }
        stream_set_timeout($pipes[1], 8);
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $parts = explode(':', $out);
        if (count($parts) !== 3) {
            $r['error'] = 'Saída inesperada ao executar o binário.';
            return $r;
        }
        $r['sapi']    = $parts[0];
        $r['version'] = $parts[1];
        $r['ssh2']    = $parts[2] === '1';
        $r['ok']      = $parts[0] === 'cli';
        if (!$r['ok']) {
            $r['error'] = 'O binário não é o PHP CLI (SAPI: ' . $parts[0] . ').';
        }
        return $r;
    }
}
