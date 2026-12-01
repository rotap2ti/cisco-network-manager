<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'info';
$name = __('Informações', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show version', 'version'], ['show inventory', 'inventory'], ['show clock', null], ['show users', null]];
