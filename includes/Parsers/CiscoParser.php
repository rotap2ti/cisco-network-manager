<?php
/**
 * Interpretação da saída (texto) de comandos Cisco IOS/IOS-XE.
 *
 * Todos os métodos são tolerantes: o que não for reconhecido simplesmente não
 * aparece na lista; a saída bruta sempre continua disponível na interface.
 * Nem todos os modelos/versões fornecem os mesmos campos (valores ausentes = null).
 *
 * Sem dependência do WordPress.
 */

namespace CiscoNM\Parsers;

final class CiscoParser
{
    private const ROUTE_CODES = [
        'L' => 'Local', 'C' => 'Conectada', 'S' => 'Estática', 'R' => 'RIP', 'M' => 'Mobile', 'B' => 'BGP',
        'D' => 'EIGRP', 'O' => 'OSPF', 'i' => 'IS-IS', 'U' => 'Usuário', 'o' => 'ODR', 'P' => 'PfR', 'H' => 'NHRP',
    ];

    private static function lines($text)
    {
        return preg_split('/\r\n|\r|\n/', (string) $text);
    }

    // ------------------------------------------------------------ interfaces

    /** show ip interface brief */
    public static function interfacesBrief($text)
    {
        $rows = [];
        foreach (self::lines($text) as $l) {
            if (preg_match('/^(\S+)\s+(\S+)\s+(YES|NO)\s+(\S+)\s+(administratively down|standby mode|up|down|deleted|\S+)\s+(\S+)\s*$/i', $l, $m)) {
                $rows[] = [
                    'name' => $m[1], 'ip' => $m[2], 'ok' => strtoupper($m[3]), 'method' => $m[4],
                    'status' => $m[5], 'protocol' => $m[6],
                ];
            }
        }
        return $rows;
    }

    /** show interfaces status (switches) */
    public static function interfacesStatus($text)
    {
        return self::fixedTable($text, ['Port', 'Name', 'Status', 'Vlan', 'Duplex', 'Speed', 'Type'], '/^\s*Port\s+Name\s+Status\s+Vlan/i');
    }

    /** show interfaces description */
    public static function interfacesDescription($text)
    {
        return self::fixedTable($text, ['Interface', 'Status', 'Protocol', 'Description'], '/^\s*Interface\s+Status\s+Protocol\s+Description/i');
    }

    /**
     * Tabela de colunas fixas: os deslocamentos vêm da linha de cabeçalho.
     *
     * @param string[] $columns Nomes das colunas na ordem do cabeçalho.
     */
    private static function fixedTable($text, array $columns, $headerRe)
    {
        $lines  = self::lines($text);
        $offset = null;
        $rows   = [];
        foreach ($lines as $l) {
            if ($offset === null) {
                if (preg_match($headerRe, $l)) {
                    $offset = [];
                    foreach ($columns as $c) {
                        $p = stripos($l, $c);
                        if ($p === false) {
                            return [];
                        }
                        $offset[$c] = $p;
                    }
                }
                continue;
            }
            if (trim($l) === '' || preg_match('/^[-\s]+$/', $l)) {
                continue;
            }
            $row  = [];
            $keys = array_keys($offset);
            foreach ($keys as $i => $c) {
                $start = $offset[$c];
                $end   = isset($keys[$i + 1]) ? $offset[$keys[$i + 1]] : null;
                $cell  = $end === null ? substr($l, $start) : substr($l, $start, $end - $start);
                $row[strtolower($c)] = trim((string) $cell);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    // ----------------------------------------------------------------- VLANs

    /** show vlan brief */
    public static function vlanBrief($text)
    {
        $vlans = [];
        $last  = null;
        foreach (self::lines($text) as $l) {
            if (preg_match('/^(\d{1,4})\s+(\S.*?)\s+(active|act\/unsup|act\/lshut|suspended|sus\/lshut|unsup)(?:\s+(\S.*))?$/', $l, $m)) {
                $vlans[] = ['id' => (int) $m[1], 'name' => trim($m[2]), 'status' => $m[3], 'ports' => self::splitPorts(isset($m[4]) ? $m[4] : '')];
                $last    = count($vlans) - 1;
            } elseif ($last !== null && preg_match('/^\s{8,}(\S.*)$/', $l, $m)) {
                $vlans[$last]['ports'] = array_merge($vlans[$last]['ports'], self::splitPorts($m[1]));
            }
        }
        return $vlans;
    }

    private static function splitPorts($s)
    {
        $out = [];
        foreach (explode(',', (string) $s) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    // -------------------------------------------------------------- vizinhos

    /** show cdp neighbors detail */
    public static function cdpDetail($text)
    {
        $rows = [];
        foreach (preg_split('/^-{5,}\s*$/m', (string) $text) as $block) {
            if (!preg_match('/Device ID:\s*(.+)/i', $block, $id)) {
                continue;
            }
            $row = ['device' => trim($id[1]), 'ip' => null, 'platform' => null, 'capabilities' => null, 'local_port' => null, 'remote_port' => null];
            if (preg_match('/IP(?:v4)? address:\s*(\S+)/i', $block, $m)) {
                $row['ip'] = $m[1];
            }
            if (preg_match('/Platform:\s*(.*?),\s*Capabilities:\s*(.*)/i', $block, $m)) {
                $row['platform']     = trim($m[1]);
                $row['capabilities'] = trim($m[2]);
            }
            if (preg_match('/Interface:\s*([^,\s]+),\s*Port ID \(outgoing port\):\s*(\S+)/i', $block, $m)) {
                $row['local_port']  = $m[1];
                $row['remote_port'] = $m[2];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** show cdp neighbors (tabela) */
    public static function cdpBrief($text)
    {
        $rows    = [];
        $pending = null;
        $started = false;
        $port    = '[A-Za-z]+\s?\d[\d\/\.:]*';
        foreach (self::lines($text) as $l) {
            if (!$started) {
                $started = (bool) preg_match('/^Device ID\s+Local Intrfce/i', $l);
                continue;
            }
            if (trim($l) === '') {
                continue;
            }
            if (preg_match('/^(\S+)\s*$/', $l, $m)) {
                $pending = $m[1]; // nome longo quebrado em linha própria
                continue;
            }
            $wrapped = $l[0] === ' ' || $l[0] === "\t";
            $re      = '/^\s*' . ($wrapped ? '()' : '(?:(\S+)\s+)?') . '(' . $port . ')\s+(\d+)\s+([A-Za-z](?: [A-Za-z])*)\s+(\S+)\s+(' . $port . ')\s*$/';
            if (preg_match($re, $l, $m)) {
                $name = $m[1] !== '' ? $m[1] : $pending;
                $rows[] = [
                    'device' => $name, 'ip' => null, 'platform' => $m[5], 'capabilities' => $m[4],
                    'local_port' => $m[2], 'remote_port' => $m[6],
                ];
                $pending = null;
            }
        }
        return $rows;
    }

    /** show lldp neighbors detail */
    public static function lldpDetail($text)
    {
        $rows = [];
        foreach (preg_split('/^-{5,}\s*$/m', (string) $text) as $block) {
            if (!preg_match('/Local Intf:\s*(\S+)/i', $block, $local)) {
                continue;
            }
            $row = ['device' => null, 'ip' => null, 'platform' => null, 'capabilities' => null, 'local_port' => $local[1], 'remote_port' => null];
            if (preg_match('/System Name:\s*(.+)/i', $block, $m)) {
                $row['device'] = trim($m[1]);
            }
            if (preg_match('/Chassis id:\s*(\S+)/i', $block, $m)) {
                $row['device'] = $row['device'] ?: $m[1];
            }
            if (preg_match('/Port id:\s*(\S+)/i', $block, $m)) {
                $row['remote_port'] = $m[1];
            }
            if (preg_match('/System Description:\s*\r?\n?\s*(.+)/i', $block, $m)) {
                $row['platform'] = trim($m[1]);
            }
            if (preg_match('/System Capabilities:\s*(.+)/i', $block, $m)) {
                $row['capabilities'] = trim($m[1]);
            }
            if (preg_match('/Management Addresses?:\s*\r?\n?\s*IP:\s*(\S+)/i', $block, $m)) {
                $row['ip'] = $m[1];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** show lldp neighbors (tabela) */
    public static function lldpBrief($text)
    {
        $rows    = [];
        $started = false;
        foreach (self::lines($text) as $l) {
            if (!$started) {
                $started = (bool) preg_match('/^Device ID\s+Local Intf/i', $l);
                continue;
            }
            if (preg_match('/^(\S+)\s+(\S+)\s+(\d+)\s+(\S+)\s+(\S+)\s*$/', $l, $m)) {
                $rows[] = ['device' => $m[1], 'ip' => null, 'platform' => null, 'capabilities' => $m[4], 'local_port' => $m[2], 'remote_port' => $m[5]];
            }
        }
        return $rows;
    }

    // ---------------------------------------------------------------- rotas

    /** show ip route */
    public static function routes($text)
    {
        $routes     = [];
        $parentMask = null;
        $current    = null;
        foreach (self::lines($text) as $l) {
            if (preg_match('/^\s+(\d{1,3}(?:\.\d{1,3}){3})(?:\/(\d{1,2}))?\s+is\s+(?:variably\s+)?subnetted/i', $l, $m)) {
                $parentMask = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
                continue;
            }
            if (preg_match('/^((?:[A-Za-z*+%][A-Za-z0-9*+%]*\s+){1,3})(\d{1,3}(?:\.\d{1,3}){3})(?:\/(\d{1,2}))?\s*(.*)$/', $l, $m)) {
                $codeParts = preg_split('/\s+/', trim($m[1]));
                $prefix    = $m[3] !== '' ? (int) $m[3] : $parentMask;
                $current   = ['code' => implode(' ', $codeParts), 'network' => $m[2], 'prefix' => $prefix];
                $entry     = self::routeEntry($current, $m[4]);
                if ($entry !== null) {
                    $routes[] = $entry;
                }
                continue;
            }
            if ($current !== null && preg_match('/^\s+(\[\d+\/\d+\].*)$/', $l, $m)) {
                $entry = self::routeEntry($current, $m[1]);
                if ($entry !== null) {
                    $routes[] = $entry;
                }
            }
        }
        return $routes;
    }

    private static function routeEntry(array $base, $rest)
    {
        $entry = $base + ['type' => null, 'mask' => null, 'ad' => null, 'metric' => null, 'next_hop' => null, 'age' => null, 'interface' => null];
        $first = $base['code'][0];
        $entry['type'] = isset(self::ROUTE_CODES[$first]) ? self::ROUTE_CODES[$first] : $base['code'];
        if ($base['prefix'] !== null && $base['prefix'] >= 0 && $base['prefix'] <= 32) {
            $bits          = $base['prefix'] === 0 ? 0 : (0xFFFFFFFF << (32 - $base['prefix'])) & 0xFFFFFFFF;
            $entry['mask'] = long2ip($bits);
        }
        if (preg_match('/\[(\d+)\/(\d+)\]/', $rest, $m)) {
            $entry['ad']     = (int) $m[1];
            $entry['metric'] = (int) $m[2];
        }
        if (preg_match('/is directly connected,\s*(\S+)/i', $rest, $m)) {
            $entry['interface'] = $m[1];
            return $entry;
        }
        if (preg_match('/via\s+(\d{1,3}(?:\.\d{1,3}){3})(?:,\s*([0-9:dhwy]+))?(?:,\s*(\S+))?/i', $rest, $m)) {
            $entry['next_hop'] = $m[1];
            $entry['age']      = isset($m[2]) && $m[2] !== '' ? $m[2] : null;
            $entry['interface'] = isset($m[3]) && $m[3] !== '' ? $m[3] : null;
            return $entry;
        }
        return null;
    }

    // ------------------------------------------------------- CPU e memória

    /** show processes cpu */
    public static function cpu($text)
    {
        if (preg_match('/CPU utilization for five seconds:\s*(\d+)%(?:\/(\d+)%)?;\s*one minute:\s*(\d+)%;\s*five minutes:\s*(\d+)%/i', (string) $text, $m)) {
            return ['five_sec' => (int) $m[1], 'interrupt' => $m[2] !== '' ? (int) $m[2] : null, 'one_min' => (int) $m[3], 'five_min' => (int) $m[4]];
        }
        return null;
    }

    /** show processes memory | show memory statistics | show processes memory platform */
    public static function memory($text)
    {
        $text = (string) $text;
        $tot = $used = $free = null;
        if (preg_match('/Processor Pool Total:\s*(\d+)\s+Used:\s*(\d+)\s+Free:\s*(\d+)/i', $text, $m)) {
            list(, $tot, $used, $free) = $m;
        } elseif (preg_match('/^\s*Processor\s+[0-9A-Fa-f]+\s+(\d+)\s+(\d+)\s+(\d+)/m', $text, $m)) {
            list(, $tot, $used, $free) = $m;
        } elseif (preg_match('/System memory:\s*(\d+)K total,\s*(\d+)K used,\s*(\d+)K free/i', $text, $m)) {
            $tot = $m[1] * 1024; $used = $m[2] * 1024; $free = $m[3] * 1024;
        }
        if ($tot === null || (float) $tot <= 0) {
            return null;
        }
        return ['total' => (float) $tot, 'used' => (float) $used, 'free' => (float) $free, 'percent' => round(((float) $used / (float) $tot) * 100, 1)];
    }

    // ------------------------------------------------------------ equipamento

    /** show version */
    public static function version($text)
    {
        $text = (string) $text;
        $o    = ['hostname' => null, 'uptime' => null, 'uptime_seconds' => null, 'version' => null, 'os' => null, 'model' => null,
                 'serial' => null, 'memory' => null, 'image' => null, 'config_register' => null, 'reload_reason' => null];
        if (preg_match('/^(\S+) uptime is (.+)$/mi', $text, $m)) {
            $o['hostname'] = $m[1];
            $o['uptime']   = trim($m[2]);
            $o['uptime_seconds'] = self::uptimeToSeconds($m[2]);
        }
        if (preg_match('/Cisco IOS XE Software,\s*Version\s+(\S+)/i', $text, $m)) {
            $o['os'] = 'IOS-XE';
            $o['version'] = rtrim($m[1], ',');
        } elseif (preg_match('/Cisco IOS Software[^\n]*?Version\s+([^,\s]+)/i', $text, $m)) {
            $o['os'] = 'IOS';
            $o['version'] = $m[1];
        }
        if (preg_match('/^cisco\s+(\S+)\s+\(.*?\)\s+(?:processor|with)/mi', $text, $m)) {
            $o['model'] = $m[1];
        } elseif (preg_match('/^Model [Nn]umber\s*:\s*(\S+)/m', $text, $m)) {
            $o['model'] = $m[1];
        }
        if (preg_match('/Processor board ID\s+(\S+)/i', $text, $m)) {
            $o['serial'] = $m[1];
        }
        if (preg_match('/with\s+(\S+)\s+bytes of (?:physical )?memory/i', $text, $m)) {
            $o['memory'] = $m[1];
        }
        if (preg_match('/System image file is "([^"]+)"/i', $text, $m)) {
            $o['image'] = $m[1];
        }
        if (preg_match('/Configuration register is\s+(\S+)/i', $text, $m)) {
            $o['config_register'] = $m[1];
        }
        if (preg_match('/(?:Last reload reason:|System returned to ROM by)\s*(.+)/i', $text, $m)) {
            $o['reload_reason'] = trim($m[1]);
        }
        return $o;
    }

    /** "2 weeks, 3 days, 4 hours, 5 minutes" => segundos */
    public static function uptimeToSeconds($text)
    {
        $units = ['year' => 31536000, 'week' => 604800, 'day' => 86400, 'hour' => 3600, 'minute' => 60];
        $total = 0;
        $found = false;
        foreach ($units as $unit => $secs) {
            if (preg_match('/(\d+)\s+' . $unit . 's?/i', (string) $text, $m)) {
                $total += (int) $m[1] * $secs;
                $found = true;
            }
        }
        return $found ? $total : null;
    }

    /** show inventory */
    public static function inventory($text)
    {
        $items = [];
        if (preg_match_all('/NAME:\s*"([^"]*)",\s*DESCR:\s*"([^"]*)"\s*\r?\n\s*PID:\s*([^,\r\n]*),\s*VID:\s*([^,\r\n]*),\s*SN:\s*(\S*)/', (string) $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $items[] = ['name' => $m[1], 'description' => $m[2], 'pid' => trim($m[3]), 'vid' => trim($m[4]), 'serial' => $m[5]];
            }
        }
        return $items;
    }

    /** Resumo de interfaces (para o monitoramento): contagens por status. */
    public static function interfaceSummary(array $rows)
    {
        $s = ['total' => count($rows), 'up' => 0, 'down' => 0, 'admin_down' => 0];
        foreach ($rows as $r) {
            $status = strtolower($r['status']);
            if (strpos($status, 'administratively') === 0) {
                $s['admin_down']++;
            } elseif ($status === 'up' && strtolower($r['protocol']) === 'up') {
                $s['up']++;
            } else {
                $s['down']++;
            }
        }
        return $s;
    }
}
