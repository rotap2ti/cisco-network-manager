<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;
use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Support\Capabilities as C;
use CiscoNM\Services\DeviceService;

$uid       = get_current_user_id();
$favorites = FavoriteRepository::forUser($uid);
$canShare  = current_user_can(C::MANAGE_SETTINGS);
$editId    = isset($_GET['edit']) ? absint($_GET['edit']) : 0; // phpcs:ignore WordPress.Security.NonceVerification
$editing   = $editId ? FavoriteRepository::find($editId) : null;
$canEdit   = $editing && ((int) $editing['user_id'] === $uid || ((int) $editing['user_id'] === 0 && $canShare));
?>
<p class="description"><?php esc_html_e('Favoritos são texto: cada linha é executada em sequência e passa pela mesma política de comandos e auditoria do terminal. Não guarde senhas ou segredos aqui.', 'cisco-network-manager'); ?></p>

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
            <td><code class="cnm-favorite-commands"><?php echo esc_html($f['command']); ?></code></td>
            <td><?php echo esc_html($f['description']); ?></td>
            <td><?php echo !empty($f['device_type']) && isset(DeviceService::TYPE_LABELS[$f['device_type']]) ? esc_html(DeviceService::TYPE_LABELS[$f['device_type']]) : esc_html__('Todos os tipos', 'cisco-network-manager'); ?></td>
            <td>
                <?php if ($deletable) : ?>
                    <a class="button" href="<?php echo esc_url(View::url('cnm-favorites', ['edit' => (int) $f['id']])); ?>"><?php esc_html_e('Editar', 'cisco-network-manager'); ?></a>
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

<h2><?php echo $canEdit ? esc_html__('Editar favorito', 'cisco-network-manager') : esc_html__('Novo favorito', 'cisco-network-manager'); ?></h2>
<form method="post" action="<?php echo esc_url(View::postUrl()); ?>" class="cnm-form" autocomplete="off">
    <?php View::formFields('cnm_save_favorite'); ?>
    <input type="hidden" name="id" value="<?php echo esc_attr($canEdit ? (int) $editing['id'] : 0); ?>">
    <table class="form-table" role="presentation">
        <tr><th scope="row"><label for="cnm-fav-name"><?php esc_html_e('Nome', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-fav-name" name="name" class="regular-text" maxlength="100" required value="<?php echo $canEdit ? esc_attr($editing['name']) : ''; ?>"></td></tr>
        <tr><th scope="row"><label for="cnm-fav-cmd"><?php esc_html_e('Comando', 'cisco-network-manager'); ?></label></th>
            <td><textarea id="cnm-fav-cmd" name="command" class="large-text code" rows="5" maxlength="5000" required spellcheck="false" placeholder="show ip interface brief"><?php echo $canEdit ? esc_textarea($editing['command']) : ''; ?></textarea><p class="description"><?php esc_html_e('Um comando por linha; até 100 comandos por favorito.', 'cisco-network-manager'); ?></p></td></tr>
        <tr><th scope="row"><label for="cnm-fav-type"><?php esc_html_e('Tipo', 'cisco-network-manager'); ?></label></th>
            <td><select id="cnm-fav-type" name="device_type"><option value=""><?php esc_html_e('Todos os tipos', 'cisco-network-manager'); ?></option><?php foreach (DeviceService::TYPE_LABELS as $type => $label) : ?><option value="<?php echo esc_attr($type); ?>" <?php selected($canEdit ? $editing['device_type'] : '', $type); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></td></tr>
        <tr><th scope="row"><label for="cnm-fav-desc"><?php esc_html_e('Descrição', 'cisco-network-manager'); ?></label></th>
            <td><input type="text" id="cnm-fav-desc" name="description" class="large-text" maxlength="255" value="<?php echo $canEdit ? esc_attr($editing['description']) : ''; ?>"></td></tr>
        <?php if ($canShare) : ?>
        <tr><th scope="row"><?php esc_html_e('Compartilhar', 'cisco-network-manager'); ?></th>
            <td><label><input type="checkbox" name="shared" value="1"> <?php esc_html_e('Visível para todos os usuários do terminal', 'cisco-network-manager'); ?></label></td></tr>
        <?php endif; ?>
    </table>
    <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Salvar favorito', 'cisco-network-manager'); ?></button></p>
</form>
