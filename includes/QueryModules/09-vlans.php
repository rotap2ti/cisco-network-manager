<?php
if (!defined('ABSPATH')) { exit; }

$kind = 'vlans';
$name = __('VLANs', 'cisco-network-manager');
$devices = ['switch'];
$cap = \CiscoNM\Support\Capabilities::VIEW;
$commands = [['show vlan brief', 'vlanBrief']];
