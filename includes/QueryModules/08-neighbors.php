<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'neighbors';
$name = __('Vizinhos', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show cdp neighbors detail', 'cdpDetail'], ['show lldp neighbors detail', 'lldpDetail']];
