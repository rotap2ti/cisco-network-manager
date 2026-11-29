<?php
defined('ABSPATH') || exit;

use CiscoNM\Admin\View;

/** @var string $slug  @var string $title  @var array $pages */
?>
<h1 class="cnm-title">
    <span class="dashicons dashicons-networking" aria-hidden="true"></span>
    Cisco Network Manager <small>— <?php echo esc_html($title); ?></small>
</h1>
<nav class="nav-tab-wrapper cnm-nav" aria-label="<?php esc_attr_e('Navegação do Cisco Network Manager', 'cisco-network-manager'); ?>">
    <?php foreach ($pages as $pageSlug => $def) : ?>
        <?php if (!current_user_can($def['cap'])) { continue; } ?>
        <a class="nav-tab<?php echo $pageSlug === $slug ? ' nav-tab-active' : ''; ?>"
           href="<?php echo esc_url(View::url($pageSlug)); ?>"<?php echo $pageSlug === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html($def['title']); ?></a>
    <?php endforeach; ?>
</nav>
<hr class="wp-header-end">
