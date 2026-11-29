<?php
/**
 * REST: consultas pré-definidas (kind de uma lista fechada; nenhum comando livre).
 */

namespace CiscoNM\Rest;

use CiscoNM\Services\QueryService;
use CiscoNM\Support\Capabilities;

final class QueryController extends BaseController
{
    public function register()
    {
        register_rest_route(self::NS, '/devices/(?P<id>\d+)/query/(?P<kind>[a-z_]+)', [
            'methods' => 'GET', 'callback' => [$this, 'run'], 'permission_callback' => $this->can(Capabilities::VIEW),
            'args' => ['id' => $this->idArg(), 'kind' => ['type' => 'string', 'required' => true, 'enum' => array_keys(QueryService::kinds())]],
        ]);
    }

    public function run(\WP_REST_Request $req)
    {
        return $this->json(QueryService::run((int) $req['id'], (string) $req['kind'], get_current_user_id()));
    }
}
