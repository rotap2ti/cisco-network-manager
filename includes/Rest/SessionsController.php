<?php
/**
 * REST: sessões SSH interativas.
 *
 * O token da sessão (256 bits) só é devolvido na abertura; o banco guarda apenas o hash.
 * Todas as rotas com {token} exigem que a sessão pertença ao usuário autenticado.
 */

namespace CiscoNM\Rest;

use CiscoNM\Services\SessionManager;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\Settings;

final class SessionsController extends BaseController
{
    const TOKEN_RE = '(?P<token>[a-f0-9]{64})';

    public function register()
    {
        $perm = $this->can(Capabilities::TERMINAL);

        register_rest_route(self::NS, '/sessions', [
            ['methods' => 'GET', 'callback' => [$this, 'index'], 'permission_callback' => $perm],
            ['methods' => 'POST', 'callback' => [$this, 'open'], 'permission_callback' => $perm, 'args' => [
                'router_id' => $this->idArg(),
                'cols' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'rows' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
            ]],
        ]);
        register_rest_route(self::NS, '/sessions/' . self::TOKEN_RE . '/output', [
            'methods' => 'GET', 'callback' => [$this, 'output'], 'permission_callback' => $perm,
            'args' => [
                'from' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'wait' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
                'stv'  => ['type' => 'integer', 'default' => -1],
            ],
        ]);
        register_rest_route(self::NS, '/sessions/' . self::TOKEN_RE . '/input', [
            'methods' => 'POST', 'callback' => [$this, 'input'], 'permission_callback' => $perm,
            'args' => [
                'type' => ['type' => 'string', 'required' => true, 'enum' => ['line', 'help', 'complete', 'raw', 'interrupt']],
                'line' => ['type' => 'string', 'default' => ''],
                'data' => ['type' => 'string', 'default' => ''],
                'favorite_id' => ['type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint'],
            ],
        ]);
        register_rest_route(self::NS, '/sessions/' . self::TOKEN_RE, [
            'methods' => 'DELETE', 'callback' => [$this, 'close'], 'permission_callback' => $perm,
        ]);
    }

    public function index(\WP_REST_Request $req)
    {
        $all = $req->get_param('all') && current_user_can(Capabilities::MANAGE_SESSIONS);
        $out = [];
        foreach (SessionManager::listFor(get_current_user_id(), $all) as $s) {
            $out[] = SessionManager::publicView($s) + ['user' => $s['user_name'] ?? ''];
        }
        return $this->json(['sessions' => $out]);
    }

    public function open(\WP_REST_Request $req)
    {
        @set_time_limit(60);
        $r = SessionManager::open((int) $req['router_id'], get_current_user_id(), (int) $req['cols'], (int) $req['rows']);
        return $this->json($r, 201);
    }

    public function output(\WP_REST_Request $req)
    {
        $wait = min((int) $req['wait'], (int) Settings::get('poll_wait'));
        return $this->json(SessionManager::read((string) $req['token'], get_current_user_id(), (int) $req['from'], $wait, (int) $req['stv']));
    }

    public function input(\WP_REST_Request $req)
    {
        $payload = ['line' => (string) $req->get_param('line'), 'data' => (string) $req->get_param('data'), 'favorite_id' => (int) $req->get_param('favorite_id')];
        return $this->json(SessionManager::input((string) $req['token'], get_current_user_id(), (string) $req['type'], $payload));
    }

    public function close(\WP_REST_Request $req)
    {
        $r = SessionManager::closeByToken((string) $req['token'], get_current_user_id());
        return is_wp_error($r) ? $r : $this->json(['closed' => true]);
    }
}
