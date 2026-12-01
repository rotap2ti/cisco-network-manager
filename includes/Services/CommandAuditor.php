<?php
/** Central capture for commands only. Governance and access events belong to Logger. */

namespace CiscoNM\Services;

use CiscoNM\Database\CommandAuditRepository;
use CiscoNM\Support\IpGuard;

final class CommandAuditor
{
    /** Persist a command attempt or result. A zero ID means evidence could not be saved. */
    public static function record(array $event)
    {
        $web = PHP_SAPI !== 'cli' && function_exists('get_current_user_id');
        $event += [
            'user_id' => $web ? get_current_user_id() : 0,
            'client_ip' => $web ? IpGuard::clientIp() : '',
            'protocol' => 'ssh',
            'event_type' => 'result',
        ];
        return CommandAuditRepository::insert($event);
    }
}
