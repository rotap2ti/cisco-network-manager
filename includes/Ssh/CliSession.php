<?php
/**
 * Sessão CLI de curta duração, ciente do prompt do IOS.
 *
 * Usada por consultas (informações, interfaces, rotas...) e pelo monitoramento:
 * abre UMA conexão, entra em modo privilegiado (se houver senha de enable),
 * desativa a paginação e executa vários comandos aguardando o prompt voltar.
 *
 * O conteúdo retornado vem do equipamento; nada é simulado.
 *
 * Sem dependência do WordPress.
 */

namespace CiscoNM\Ssh;

final class CliSession
{
    const MAX_OUTPUT = 2097152; // 2 MB por comando

    /** @var Connection */
    private $conn;
    /** @var resource|null */
    private $shell = null;
    /** @var LineEmulator */
    private $emu;
    private $enableSecret;
    private $prompt = '';
    private $truncated = false;
    private $loginBuf = '';

    public function __construct(Connection $conn, $enableSecret = '')
    {
        $this->conn         = $conn;
        $this->enableSecret = (string) $enableSecret;
        $this->emu          = new LineEmulator();
    }

    /**
     * Abre o shell, aguarda o prompt e faz enable (se configurado).
     * Consultas desativam a paginação; o terminal interativo mantém o comportamento padrão do IOS.
     */
    public function start($cols = 200, $rows = 50, $disablePaging = true)
    {
        $this->shell    = $this->conn->openShell($cols, $rows);
        $this->loginBuf = $this->waitFor(['prompt'], 20, '');

        if (substr($this->prompt, -1) === '>' && $this->enableSecret !== '') {
            $this->write("enable\r");
            $this->loginBuf .= $this->waitFor(['secret', 'prompt'], 10, '');
            if (PromptDetector::kind($this->emu->lastLine()) === 'secret') {
                $this->write($this->enableSecret . "\r");
                $this->loginBuf .= $this->waitFor(['prompt'], 10, '');
            }
        }
        if ($disablePaging) {
            $this->run('terminal length 0', 10);
        }
        $this->loginBuf = substr($this->loginBuf, -65536);
    }

    /** @return resource|null Stream do shell (para o worker assumir o controle). */
    public function shell()
    {
        return $this->shell;
    }

    /** Bytes recebidos durante o login (banner/MOTD e prompt), para exibição no terminal. */
    public function loginOutput()
    {
        return $this->loginBuf;
    }

    public function prompt()
    {
        return $this->prompt;
    }

    public function isPrivileged()
    {
        return substr($this->prompt, -1) === '#';
    }

    public function wasTruncated()
    {
        return $this->truncated;
    }

    /** Executa um comando e devolve a saída (sem eco do comando e sem o prompt final). */
    public function run($command, $timeout = 25)
    {
        $this->truncated = false;
        $this->emu->reset();
        $this->write($command . "\r");
        $raw = $this->waitFor(['prompt'], $timeout, $command, true);

        $text  = PromptDetector::clean($raw);
        $lines = explode("\n", $text);
        // remove o eco do comando (1ª linha) e o prompt final (última linha)
        if ($lines && trim($lines[0]) !== '' && strpos($lines[0], trim($command)) !== false) {
            array_shift($lines);
        }
        if ($lines && PromptDetector::kind(end($lines)) === 'prompt') {
            array_pop($lines);
        }
        return rtrim(implode("\n", $lines));
    }

    public function close()
    {
        if (is_resource($this->shell)) {
            @fwrite($this->shell, "exit\r");
            @fclose($this->shell);
        }
        $this->shell = null;
        $this->conn->close();
    }

    // ------------------------------------------------------------------ interno

    private function write($data)
    {
        if (!is_resource($this->shell) || @fwrite($this->shell, $data) === false) {
            throw new SshException('Sessão SSH encerrada pelo equipamento.', 'closed');
        }
    }

    /**
     * Lê até a última linha ser de um dos tipos esperados e a saída ficar quieta.
     *
     * @return string bytes recebidos
     */
    private function waitFor(array $kinds, $timeout, $command, $autoMore = false)
    {
        $buf      = '';
        $deadline = microtime(true) + $timeout;
        $lastData = microtime(true);
        $quiet    = 0.15;

        while (true) {
            $r = [$this->shell];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 100000) > 0) {
                $chunk = fread($this->shell, 16384);
                if ($chunk !== false && $chunk !== '') {
                    $lastData = microtime(true);
                    $this->emu->feed($chunk);
                    if (strlen($buf) < self::MAX_OUTPUT) {
                        $buf .= $chunk;
                    } else {
                        $this->truncated = true;
                    }
                }
            }
            if (feof($this->shell)) {
                throw new SshException('Sessão SSH encerrada pelo equipamento.', 'closed');
            }

            $line = $this->emu->lastLine();
            $kind = PromptDetector::kind($line);
            if ($kind !== null && (microtime(true) - $lastData) >= $quiet) {
                if ($kind === 'more' && $autoMore) {
                    $this->write(' ');
                    $lastData = microtime(true);
                } elseif (in_array($kind, $kinds, true)) {
                    if ($kind === 'prompt') {
                        $this->prompt = rtrim($line);
                    }
                    return $buf;
                }
            }
            if (microtime(true) > $deadline) {
                throw new SshException('Tempo esgotado aguardando o equipamento' . ($command !== '' ? ' (comando: ' . $command . ')' : '') . '.', 'timeout');
            }
        }
    }
}
