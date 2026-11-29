<?php
/**
 * Ponto de entrada do worker de sessão SSH (somente PHP CLI).
 *
 * Iniciado pelo plugin (Launcher). Recebe a configuração em JSON pelo stdin
 * (credenciais NÃO vão na linha de comando nem em variáveis de ambiente).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CNM_WORKER', true);
@set_time_limit(0);
@ini_set('display_errors', '0');
@ini_set('memory_limit', '128M');
@ini_set('default_socket_timeout', '30');
ignore_user_abort(true);

require dirname(__DIR__) . '/includes/Autoloader.php';
\CiscoNM\Autoloader::register(dirname(__DIR__) . '/includes');

stream_set_timeout(STDIN, 10);
$input = stream_get_contents(STDIN);
$cfg   = json_decode((string) $input, true);
unset($input);

$required = ['session_id', 'run_dir', 'sock_path', 'ipc_secret', 'audit_file', 'host', 'port', 'username', 'auth_type', 'cols', 'rows'];
if (!is_array($cfg)) {
    exit(2);
}
foreach ($required as $key) {
    if (!isset($cfg[$key])) {
        exit(2);
    }
}
$cfg += [
    'ring_bytes' => 524288, 'idle_timeout' => 900, 'abandon_timeout' => 120, 'max_lifetime' => 28800, 'perms' => [],
];

exit(\CiscoNM\Session\Worker::main($cfg));
