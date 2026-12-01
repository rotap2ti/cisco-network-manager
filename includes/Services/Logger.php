<?php
/**
 * Registro de auditoria. Nunca recebe senhas: comandos devem vir mascarados (Redactor).
 */

namespace CiscoNM\Services;

use CiscoNM\Database\LogRepository;
use CiscoNM\Support\IpGuard;
use CiscoNM\Support\Redactor;

final class Logger
{
    /**
     * @param string $operation session.open, session.close, terminal.command, query, auth.failure, ...
     * @param array  $ctx user_id, router_id, session_id, command, status, execution_time, result_summary, created_at
     */
    public static function log($operation, array $ctx = [])
    {
        $web = PHP_SAPI !== 'cli' && function_exists('get_current_user_id');
        $ctx += [
            'user_id'   => $web ? get_current_user_id() : 0,
            'client_ip' => $web ? IpGuard::clientIp() : '',
        ];
        if (isset($ctx['command'])) {
            $ctx['command'] = Redactor::command($ctx['command']);
        }
        if (isset($ctx['result_summary'])) {
            $ctx['result_summary'] = Redactor::truncate(wp_strip_all_tags(Redactor::command((string) $ctx['result_summary'])), 255);
        }
        if (isset($ctx['error_message'])) {
            $ctx['error_message'] = Redactor::truncate(wp_strip_all_tags(Redactor::command((string) $ctx['error_message'])), 255);
        }
        $ctx['operation'] = $operation;
        return LogRepository::insert($ctx);
    }
}
