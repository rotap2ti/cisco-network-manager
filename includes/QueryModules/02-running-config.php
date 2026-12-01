<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'running_config';
$name = __('Configuração atual', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW_CONFIG;
$commands = [['show running-config', null]];
