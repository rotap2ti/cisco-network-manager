<?php
/**
 * Cliente do socket Unix do worker (protocolo JSON-por-linha).
 *
 * Sem dependência do WordPress. Nunca lança exceção: falhas viram
 * ['ok' => false, 'error' => 'unreachable'|'timeout'|'bad_response'].
 */

namespace CiscoNM\Session;

final class IpcClient
{
    private $sockPath;
    private $secret;

    public function __construct($sockPath, $secret)
    {
        $this->sockPath = (string) $sockPath;
        $this->secret   = (string) $secret;
    }

    /**
     * @param float $timeout Segundos de espera pela resposta (inclua o tempo de long-poll).
     * @return array
     */
    public function call(array $request, $timeout = 5.0)
    {
        if (!file_exists($this->sockPath)) {
            return ['ok' => false, 'error' => 'unreachable'];
        }
        $errno  = 0;
        $errstr = '';
        $sock   = @stream_socket_client('unix://' . $this->sockPath, $errno, $errstr, 2.0);
        if (!$sock) {
            return ['ok' => false, 'error' => 'unreachable'];
        }

        $request['token'] = $this->secret;
        $payload          = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        stream_set_timeout($sock, 5);
        if (@fwrite($sock, $payload) === false) {
            fclose($sock);
            return ['ok' => false, 'error' => 'unreachable'];
        }

        $buf      = '';
        $deadline = microtime(true) + $timeout;
        stream_set_blocking($sock, false);
        while (microtime(true) < $deadline) {
            $r = [$sock];
            $w = $e = null;
            $left = max(0.0, $deadline - microtime(true));
            if (@stream_select($r, $w, $e, (int) $left, (int) (fmod($left, 1) * 1000000)) > 0) {
                $chunk = fread($sock, 262144);
                if ($chunk !== false && $chunk !== '') {
                    $buf .= $chunk;
                    if (strpos($buf, "\n") !== false) {
                        break;
                    }
                } elseif (feof($sock)) {
                    break;
                }
            }
        }
        fclose($sock);

        if ($buf === '') {
            return ['ok' => false, 'error' => 'timeout'];
        }
        $data = json_decode(trim($buf), true);
        return is_array($data) ? $data : ['ok' => false, 'error' => 'bad_response'];
    }
}
