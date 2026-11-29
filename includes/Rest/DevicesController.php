<?php
/**
 * REST: equipamentos (somente leitura sem segredos), teste de conexão e confiança da chave de host.
 * Cadastro/edição/exclusão usam formulários do admin com nonce (admin-post).
 */

namespace CiscoNM\Rest;

use CiscoNM\Database\RouterRepository;
use CiscoNM\Services\DeviceService;
use CiscoNM\Support\Capabilities;

final class DevicesController extends BaseController
{
    public function register()
    {
        register_rest_route(self::NS, '/devices', [
            'methods' => 'GET', 'callback' => [$this, 'index'], 'permission_callback' => $this->can(Capabilities::VIEW),
        ]);
        register_rest_route(self::NS, '/devices/(?P<id>\d+)/test', [
            'methods' => 'POST', 'callback' => [$this, 'test'], 'permission_callback' => $this->can(Capabilities::MANAGE_DEVICES),
            'args' => ['id' => $this->idArg()],
        ]);
        register_rest_route(self::NS, '/devices/(?P<id>\d+)/trust', [
            'methods' => 'POST', 'callback' => [$this, 'trust'], 'permission_callback' => $this->can(Capabilities::MANAGE_DEVICES),
            'args' => ['id' => $this->idArg(), 'fingerprint' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field']],
        ]);
    }

    public function index()
    {
        $rows = array_map([RouterRepository::class, 'publicView'], RouterRepository::all());
        if (!current_user_can(Capabilities::MANAGE_DEVICES)) {
            foreach ($rows as &$r) {
                unset($r['username'], $r['notes']);
            }
        }
        return $this->json(['devices' => $rows]);
    }

    public function test(\WP_REST_Request $req)
    {
        @set_time_limit(90);
        return $this->json(DeviceService::test((int) $req['id']));
    }

    public function trust(\WP_REST_Request $req)
    {
        return $this->json(DeviceService::trust((int) $req['id'], (string) $req['fingerprint']));
    }
}
