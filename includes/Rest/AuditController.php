<?php
/** Live command-audit polling endpoint for the auditor screen. */

namespace CiscoNM\Rest;

use CiscoNM\Database\CommandAuditRepository;
use CiscoNM\Support\Capabilities;

final class AuditController extends BaseController
{
    public function register()
    {
        register_rest_route(self::NS, '/audit/commands', [
            'methods' => 'GET',
            'callback' => [$this, 'commands'],
            'permission_callback' => $this->can(Capabilities::VIEW_LOGS),
            'args' => [
                'after_id' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'user_id' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'router_id' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'session_id' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'event_type' => ['type' => 'string', 'default' => ''],
                'category' => ['type' => 'string', 'default' => ''],
                'status' => ['type' => 'string', 'default' => ''],
                'severity' => ['type' => 'string', 'default' => ''],
                'from' => ['type' => 'string', 'default' => ''],
                'to' => ['type' => 'string', 'default' => ''],
                'q' => ['type' => 'string', 'default' => ''],
            ],
        ]);
    }

    public function commands(\WP_REST_Request $request)
    {
        $filters = [];
        foreach (['after_id', 'user_id', 'router_id', 'session_id'] as $key) {
            if ((int) $request[$key] > 0) $filters[$key] = (int) $request[$key];
        }
        foreach (['event_type', 'category', 'status', 'severity', 'from', 'to', 'q'] as $key) {
            $value = sanitize_text_field((string) $request[$key]);
            if ($value !== '') $filters[$key] = $value;
        }
        $result = CommandAuditRepository::query($filters, 1, 500);
        return $this->json(['rows' => $result['rows']]);
    }
}
