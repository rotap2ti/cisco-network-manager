<?php
/**
 * Plugin Name:       Cisco Network Manager
 * Author:             Rota Paralela
 * Author URI:         https://rotaparalela.com.br/
 * Description:       Gerencia roteadores e switches Cisco (IOS, IOS-XE, CME, Catalyst) por SSH direto, usando somente a extensão PHP ssh2: terminal web interativo com sessão persistente, consultas, monitoramento, auditoria e controle de acesso.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cisco-network-manager
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

define('CNM_VERSION', '1.0.0');
define('CNM_FILE', __FILE__);
define('CNM_DIR', plugin_dir_path(__FILE__));
define('CNM_URL', plugin_dir_url(__FILE__));

// Este arquivo usa apenas sintaxe antiga de propósito: em PHP < 7.4 ele precisa conseguir exibir o aviso.
if (version_compare(PHP_VERSION, '7.4', '<')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>Cisco Network Manager</strong>: '
            . esc_html(sprintf('requer PHP 7.4 ou superior (versão atual: %s).', PHP_VERSION)) . '</p></div>';
    });
    return;
}

require_once CNM_DIR . 'includes/Autoloader.php';
\CiscoNM\Autoloader::register(CNM_DIR . 'includes/');

\CiscoNM\Plugin::boot();
