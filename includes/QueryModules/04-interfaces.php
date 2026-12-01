<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'interfaces';
$name = __('Interfaces', 'cisco-network-manager');
$devices = ['router', 'switch', 'cme', 'other'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show ip interface brief', 'interfacesBrief'], ['show interfaces description', 'interfacesDescription'], ['show interfaces status', 'interfacesStatus']];
