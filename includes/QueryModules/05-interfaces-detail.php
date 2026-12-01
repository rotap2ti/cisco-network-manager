<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'interfaces_detail';
$name = __('Interfaces (detalhado)', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show interfaces', null]];
