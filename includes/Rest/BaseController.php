<?php
/**
 * Base dos controladores REST (namespace cisco-nm/v1).
 *
 * Autenticação por cookie do WordPress + nonce X-WP-Nonce (proteção CSRF nativa do REST),
 * verificação de capability e de restrição de IP em TODA rota.
 */

namespace CiscoNM\Rest;

use CiscoNM\Support\IpGuard;

abstract class BaseController
{
    const NS = 'cisco-nm/v1';

    abstract public function register();

    /** permission_callback para uma capability. */
    protected function can($cap)
    {
        return function () use ($cap) {
            if (!is_user_logged_in()) {
                return new \WP_Error('cnm_auth', __('Autenticação necessária.', 'cisco-network-manager'), ['status' => 401]);
            }
            if (!IpGuard::clientAllowed()) {
                return new \WP_Error('cnm_ip', __('Seu endereço IP não está autorizado a usar este plugin.', 'cisco-network-manager'), ['status' => 403]);
            }
            if (!current_user_can($cap)) {
                return new \WP_Error('cnm_forbidden', __('Você não tem permissão para esta operação.', 'cisco-network-manager'), ['status' => 403]);
            }
            return true;
        };
    }

    /** Resposta JSON sem cache (dados sensíveis e dinâmicos). */
    protected function json($data, $status = 200)
    {
        if ($data instanceof \WP_Error) {
            return $data;
        }
        $response = new \WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, max-age=0');
        $response->header('Pragma', 'no-cache');
        return $response;
    }

    protected function idArg()
    {
        return ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint', 'validate_callback' => static function ($v) { return is_numeric($v) && (int) $v > 0; }];
    }
}
