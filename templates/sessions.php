<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\SessionRepository;
use CiscoNM\Services\SessionManager;
use CiscoNM\Support\Capabilities as C;
use CiscoNM\Support\Settings;

SessionManager::reap(); // sincroniza o estado com os workers antes de exibir

$all     = current_user_can(C::MANAGE_SESSIONS);
$uid     = get_current_user_id();
$rows    = SessionManager::listFor($uid, $all, false);
$live    = [];
$history = [];
foreach ($rows as $s) {
    if (in_array($s['session_status'], SessionRepository::LIVE, true)) {
        $live[] = $s;
    } elseif (count($history) < 25) {
        $history[] = $s;
    }
}
$reasons = [
    'user' => __('Encerrada pelo usuário', 'cisco-network-manager'), 'idle_timeout' => __('Inatividade', 'cisco-network-manager'),
    'abandoned' => __('Navegador deixou de responder', 'cisco-network-manager'), 'max_lifetime' => __('Duração máxima', 'cisco-network-manager'),
    'admin_kill' => __('Encerrada por administrador', 'cisco-network-manager'), 'worker_gone' => __('Processo da sessão terminou', 'cisco-network-manager'),
    'device_deleted' => __('Equipamento excluído', 'cisco-network-manager'), 'plugin_deactivated' => __('Plugin desativado', 'cisco-network-manager'),
    'permission_revoked' => __('Permissão revogada', 'cisco-network-manager'), 'remote_closed' => __('Encerrada pelo equipamento', 'cisco-network-manager'),
    'start_timeout' => __('Falha ao iniciar', 'cisco-network-manager'),
];
$renderTable = static function (array $list, $isLive) use ($all, $reasons, $uid) {
    ?>
    <table class="widefat striped cnm-table">
        <thead><tr>
            <?php if ($all) : ?><th><?php esc_html_e('Usuário', 'cisco-network-manager'); ?></th><?php endif; ?>
            <th><?php esc_html_e('Equipamento', 'cisco-network-manager'); ?></th>
            <th><?php esc_html_e('Início', 'cisco-network-manager'); ?></th>
            <th><?php echo $isLive ? esc_html__('Duração', 'cisco-network-manager') : esc_html__('Fim', 'cisco-network-manager'); ?></th>
            <th><?php esc_html_e('Última atividade', 'cisco-network-manager'); ?></th>
            <th><?php echo $isLive ? esc_html__('IP do cliente', 'cisco-network-manager') : esc_html__('Motivo', 'cisco-network-manager'); ?></th>
            <?php if ($isLive) : ?><th><?php esc_html_e('Ações', 'cisco-network-manager'); ?></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php if (!$list) : ?>
            <tr><td colspan="7"><?php esc_html_e('Nenhuma sessão.', 'cisco-network-manager'); ?></td></tr>
        <?php endif; ?>
        <?php foreach ($list as $s) :
            $started = strtotime($s['started_at'] . ' UTC');
            $ended   = !empty($s['ended_at']) ? strtotime($s['ended_at'] . ' UTC') : time();
            ?>
            <tr>
                <?php if ($all) : ?><td><?php echo esc_html($s['user_name'] !== null ? $s['user_name'] : '#' . (int) $s['user_id']); ?></td><?php endif; ?>
                <td><?php echo esc_html($s['router_name'] !== null ? $s['router_name'] : '#' . (int) $s['router_id']); ?></td>
                <td><?php echo esc_html(View::localTime($s['started_at'])); ?></td>
                <td><?php echo $isLive ? esc_html(View::duration($ended - $started)) : esc_html(View::localTime($s['ended_at'])); ?></td>
                <td><?php echo esc_html(View::localTime($s['last_activity'])); ?></td>
                <td><?php
                    if ($isLive) {
                        echo '<code>' . esc_html($s['client_ip']) . '</code>';
                    } else {
                        $r = (string) $s['end_reason'];
                        echo esc_html(isset($reasons[$r]) ? $reasons[$r] : ($r !== '' ? $r : '—'));
                    }
                ?></td>
                <?php if ($isLive) : ?>
                <td>
                    <?php if ((int) $s['user_id'] === $uid || $all) : ?>
                        <form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-inline" data-confirm="<?php echo esc_attr__('Encerrar esta sessão?', 'cisco-network-manager'); ?>">
                            <?php View::formFields('cnm_kill_session', 'cnm_kill_session_' . (int) $s['id']); ?>
                            <input type="hidden" name="session_id" value="<?php echo esc_attr((int) $s['id']); ?>">
                            <button type="submit" class="button button-link-delete"><?php esc_html_e('Encerrar', 'cisco-network-manager'); ?></button>
                        </form>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
};
$settings = Settings::all();
?>
<h2><?php esc_html_e('Sessões ativas', 'cisco-network-manager'); ?> (<?php echo esc_html(count($live)); ?>)</h2>
<?php $renderTable($live, true); ?>

<p class="description">
    <?php
    printf(
        /* translators: 1: minutos de inatividade, 2: horas de duração máxima, 3: limite por usuário, 4: limite por equipamento */
        esc_html__('Uma sessão é encerrada após %1$d min de inatividade, %2$s h de duração máxima ou %3$d s sem o navegador consultá-la. Limites: %4$d por usuário, %5$d por equipamento, %6$d no total.', 'cisco-network-manager'),
        (int) round($settings['idle_timeout'] / 60),
        esc_html(rtrim(rtrim(number_format($settings['max_lifetime'] / 3600, 1), '0'), '.')),
        (int) $settings['abandon_timeout'],
        (int) $settings['max_sessions_per_user'],
        (int) $settings['max_sessions_per_router'],
        (int) $settings['max_sessions_total']
    );
    ?>
</p>

<h2><?php esc_html_e('Histórico recente', 'cisco-network-manager'); ?></h2>
<?php $renderTable($history, false); ?>
