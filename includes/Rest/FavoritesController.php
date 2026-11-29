<?php
/**
 * REST: comandos favoritos (somente leitura; criação/remoção pela tela de Favoritos com nonce).
 * Um favorito é apenas texto: ao usá-lo, a linha segue pelo terminal e passa pela política de comandos.
 */

namespace CiscoNM\Rest;

use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Support\Capabilities;

final class FavoritesController extends BaseController
{
    public function register()
    {
        register_rest_route(self::NS, '/favorites', [
            'methods' => 'GET', 'callback' => [$this, 'index'], 'permission_callback' => $this->can(Capabilities::TERMINAL),
        ]);
    }

    public function index()
    {
        $rows = array_map(static function ($f) {
            return ['id' => (int) $f['id'], 'name' => $f['name'], 'command' => $f['command'], 'device_type' => $f['device_type'] ?? '', 'description' => $f['description'], 'shared' => (int) $f['user_id'] === 0];
        }, FavoriteRepository::forUser(get_current_user_id()));
        return $this->json(['favorites' => $rows]);
    }
}
