<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'routes';
$name = __('Rotas', 'cisco-network-manager');
$devices = ['router', 'cme'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show ip route', 'routes'], ['show ip route summary', null], ['show ip protocols', null]];
