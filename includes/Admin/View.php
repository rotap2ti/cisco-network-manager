<?php
/**
 * Auxiliares de renderização do admin: templates, URLs, mensagens "flash" e dados de formulário.
 * Os nomes de template são constantes internas (nunca vêm da requisição).
 */

namespace CiscoNM\Admin;

final class View
{
    /** Campos que jamais são guardados para repovoar um formulário. */
    const SECRET_FIELDS = ['password', 'private_key', 'key_passphrase', 'enable_password', 'public_key'];

    public static function render($template, array $vars = [])
    {
        $file = CNM_DIR . 'templates/' . $template . '.php';
        if (!is_file($file)) {
            return;
        }
        extract($vars, EXTR_SKIP);
        include $file;
    }

    public static function url($page, array $args = [])
    {
        return add_query_arg(array_merge(['page' => $page], $args), admin_url('admin.php'));
    }

    public static function postUrl()
    {
        return admin_url('admin-post.php');
    }

    /** Campos ocultos de um formulário admin-post: action + nonce. */
    public static function formFields($action, $nonceAction = null)
    {
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        wp_nonce_field($nonceAction ?: $action);
    }

    // --------------------------------------------------------------- flash

    public static function flash($type, $message)
    {
        $key  = 'cnm_flash_' . get_current_user_id();
        $list = get_transient($key);
        $list = is_array($list) ? $list : [];
        $list[] = ['type' => $type === 'error' ? 'error' : ($type === 'warning' ? 'warning' : 'success'), 'message' => (string) $message];
        set_transient($key, array_slice($list, -5), 120);
    }

    public static function takeFlash()
    {
        $key  = 'cnm_flash_' . get_current_user_id();
        $list = get_transient($key);
        if ($list !== false) {
            delete_transient($key);
        }
        return is_array($list) ? $list : [];
    }

    /** Guarda os campos NÃO secretos de um formulário rejeitado, para repovoar na próxima exibição. */
    public static function rememberForm($name, array $data)
    {
        $data = array_diff_key($data, array_flip(self::SECRET_FIELDS));
        $safe = [];
        foreach ($data as $k => $v) {
            if (is_scalar($v) && strlen((string) $k) < 40) {
                $safe[(string) $k] = mb_substr((string) $v, 0, 2000);
            }
        }
        set_transient('cnm_form_' . $name . '_' . get_current_user_id(), $safe, 300);
    }

    public static function takeForm($name)
    {
        $key  = 'cnm_form_' . $name . '_' . get_current_user_id();
        $data = get_transient($key);
        if ($data !== false) {
            delete_transient($key);
        }
        return is_array($data) ? $data : [];
    }

    /** Data/hora UTC do banco -> horário local do site. */
    public static function localTime($utc)
    {
        if (!$utc) {
            return '—';
        }
        $ts = strtotime($utc . ' UTC');
        return $ts ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts) : '—';
    }

    /** Duração legível em segundos. */
    public static function duration($seconds)
    {
        $seconds = max(0, (int) $seconds);
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        return $h > 0 ? sprintf('%dh %02dmin', $h, $m) : ($m > 0 ? sprintf('%dmin %02ds', $m, $s) : sprintf('%ds', $s));
    }
}
