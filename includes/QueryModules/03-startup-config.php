<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'startup_config';
$name = __('Configuração de inicialização', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW_CONFIG;
$commands = [['show startup-config', null]];
