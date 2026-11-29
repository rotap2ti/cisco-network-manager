<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Support\Capabilities as C;

$uid       = get_current_user_id();
$favorites = FavoriteRepository::forUser($uid);
$canShare  = current_user_can(C::MANAGE_SETTINGS);
?>
<p class="description"><?php esc_html_e('Favoritos são apenas texto: ao usá-los no terminal, a linha passa pela mesma política de comandos e pela mesma auditoria de qualquer comando digitado. Não guarde senhas ou segredos aqui.', 'cisco-network-manager'); ?></p>

<table class="widefat striped cnm-table">
    <thead><tr>
        <th><?php esc_html_e('Nome', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Comando', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Descrição', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Tipo', 'cisco-network-manager'); ?></th>
        <th><?php esc_html_e('Ações', 'cisco-network-manager'); ?></th>
    </tr></thead>
    <tbody>
    <?php if (!$favorites) : ?>
        <tr><td colspan="5"><?php esc_html_e('Nenhum favorito.', 'cisco-network-manager'); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($favorites as $f) :
        $shared    = (int) $f['user_id'] === 0;
        $deletable = $shared ? $canShare : (int) $f['user_id'] === $uid;
        ?>
        <tr>
            <td><strong><?php echo esc_html($f['name']); ?></strong></td>
            <td><code><?php echo esc_html($f['command']); ?></code></td>
            <td><?php echo esc_html($f['description']); ?></td>
            <td><?php echo $shared ? esc_html__('Compartilhado', 'cisco-network-manager') : esc_html__('Pessoal', 'cisco-network-manager'); ?></td>
            <td>
                <?php if ($deletable) : ?>
                    <form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-inline" data-confirm="<?php echo esc_attr__('Excluir este item? Esta ação não pode ser desfeita.', 'cisco-network-manager'); ?>">
                        <?php View::formFields('cnm_delete_favorite', 'cnm_delete_favorite_' . (int) $f['id']); ?>
                        <input type="hidden" name="id" value="<?php echo esc_attr((int) $f['id']); ?>">
                        <button type="submit" class="button button-link-delete"><?php esc_html_e('Excluir', 'cisco-network-manager'); ?></button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<h2><?php esc_html_e('Novo favorito', 'cisco-network-manager'); ?></h2>
<form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-form" autocomplete="off">
    <?php View::formFields('cnm_save_favorite'); ?>
    <table class="form-table" role="presentation">
        <tr><th scope="row"><label for="cnm-fav-name"><?php esc_html_e('Nome', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-fav-name" name="name" class="regular-text" maxlength="100" required></td></tr>
        <tr><th scope="row"><label for="cnm-fav-cmd"><?php esc_html_e('Comando', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-fav-cmd" name="command" class="large-text code" maxlength="500" required spellcheck="false" placeholder="show ip interface brief"></td></tr>
        <tr><th scope="row"><label for="cnm-fav-desc"><?php esc_html_e('Descrição', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-fav-desc" name="description" class="large-text" maxlength="255"></td></tr>
        <?php if ($canShare) : ?>
        <tr><th scope="row"><?php esc_html_e('Compartilhar', 'cisco-network-manager'); ?></th>
            <td><label><input type="checkbox" name="shared" value="1"> <?php esc_html_e('Visível para todos os usuários do terminal', 'cisco-network-manager'); ?></label></td></tr>
        <?php endif; ?>
    </table>
    <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Salvar favorito', 'cisco-network-manager'); ?></button></p>
</form>
