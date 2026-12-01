<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'resources';
$name = __('CPU e memória', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show processes cpu', 'cpu'], ['show processes memory', 'memory'], ['show memory statistics', 'memory']];
