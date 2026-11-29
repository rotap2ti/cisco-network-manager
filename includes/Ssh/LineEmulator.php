<?php
/**
 * Emulador mínimo da ÚLTIMA linha de um terminal.
 *
 * Interpreta o fluxo de bytes vindo do equipamento (CR, LF, backspace e as
 * sequências CSI mais comuns) e mantém apenas o texto da linha atual. É usado
 * para detectar o prompt do Cisco IOS e perguntas interativas. NÃO é usado
 * para decisões de segurança sobre o que é enviado ao equipamento.
 */

namespace CiscoNM\Ssh;

final class LineEmulator
{
    private const MAX_CELLS = 2048;

    /** @var string[] Células da linha (um caractere UTF-8 por célula). */
    private $cells = [];
    private $col   = 0;
    /** 0 = normal, 1 = ESC, 2 = CSI, 3 = OSC, 4 = ESC + 1 byte (charset) */
    private $state  = 0;
    private $params = '';

    public function reset()
    {
        $this->cells  = [];
        $this->col    = 0;
        $this->state  = 0;
        $this->params = '';
    }

    /** Texto da linha atual; espaços à direita do cursor (células apagadas) são descartados. */
    public function lastLine()
    {
        $n = count($this->cells);
        while ($n > $this->col && $this->cells[$n - 1] === ' ') {
            $n--;
        }
        return implode('', array_slice($this->cells, 0, $n));
    }

    public function feed($bytes)
    {
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $this->byte($bytes[$i], ord($bytes[$i]));
        }
    }

    private function byte($ch, $o)
    {
        switch ($this->state) {
            case 1: // após ESC
                if ($ch === '[') {
                    $this->state  = 2;
                    $this->params = '';
                } elseif ($ch === ']') {
                    $this->state = 3;
                } elseif ($ch === '(' || $ch === ')' || $ch === '#') {
                    $this->state = 4;
                } else {
                    $this->state = 0;
                }
                return;
            case 2: // CSI: parâmetros até um byte final 0x40-0x7E
                if ($o >= 0x40 && $o <= 0x7E) {
                    $this->csi($ch, $this->params);
                    $this->state = 0;
                } elseif (strlen($this->params) < 32) {
                    $this->params .= $ch;
                } else {
                    $this->state = 0;
                }
                return;
            case 3: // OSC: termina em BEL (ou ESC \, tratado como ESC + '\')
                if ($o === 7) {
                    $this->state = 0;
                } elseif ($o === 27) {
                    $this->state = 1;
                }
                return;
            case 4:
                $this->state = 0;
                return;
        }

        if ($o === 27) {
            $this->state = 1;
        } elseif ($ch === "\n") {
            $this->cells = [];
            $this->col   = 0;
        } elseif ($ch === "\r") {
            $this->col = 0;
        } elseif ($o === 8) { // backspace
            if ($this->col > 0) {
                $this->col--;
            }
        } elseif ($o === 9) { // tab
            $target = (intdiv($this->col, 8) + 1) * 8;
            while ($this->col < $target) {
                $this->put(' ');
            }
        } elseif ($o < 32 || $o === 127) {
            return; // BEL e demais controles ignorados
        } elseif ($o >= 0x80 && $o < 0xC0) { // continuação UTF-8
            $idx = $this->col - 1;
            if ($idx >= 0 && isset($this->cells[$idx])) {
                $this->cells[$idx] .= $ch;
            }
        } else {
            $this->put($ch);
        }
    }

    private function put($ch)
    {
        if ($this->col >= self::MAX_CELLS) {
            return;
        }
        while (count($this->cells) < $this->col) {
            $this->cells[] = ' ';
        }
        $this->cells[$this->col] = $ch;
        $this->col++;
    }

    private function csi($final, $params)
    {
        $n = (int) $params;
        switch ($final) {
            case 'K': // apagar linha
                if ($n === 0) {
                    array_splice($this->cells, $this->col);
                } elseif ($n === 1) {
                    for ($i = 0; $i < $this->col && $i < count($this->cells); $i++) {
                        $this->cells[$i] = ' ';
                    }
                } else {
                    $this->cells = [];
                }
                break;
            case 'C':
                $this->col = min(self::MAX_CELLS, $this->col + max(1, $n));
                break;
            case 'D':
                $this->col = max(0, $this->col - max(1, $n));
                break;
            case 'G':
                $this->col = max(0, $n - 1);
                break;
            case 'P': // apagar n caracteres
                array_splice($this->cells, $this->col, max(1, $n));
                break;
        }
    }
}
