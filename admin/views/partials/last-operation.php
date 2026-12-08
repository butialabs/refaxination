<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// Expects $lastOp and $lastOpTitle.
?>
<?php if ($lastOp) : ?>
<h2><?php echo esc_html($lastOpTitle); ?></h2>
<div class="rfx-info-grid">
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Type', 'refaxination'); ?></dt>
        <dd><code><?php echo esc_html($lastOp->operation_type); ?></code></dd>
    </div>
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Status', 'refaxination'); ?></dt>
        <dd><?php echo esc_html($lastOp->status); ?></dd>
    </div>
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Duration', 'refaxination'); ?></dt>
        <dd><?php echo $lastOp->duration_secs ? esc_html(gmdate('H:i:s', (int) $lastOp->duration_secs)) : '-'; ?></dd>
    </div>
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Processed', 'refaxination'); ?></dt>
        <dd><?php echo number_format((int) $lastOp->items_processed); ?></dd>
    </div>
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Errors', 'refaxination'); ?></dt>
        <dd><?php echo (int) $lastOp->items_error; ?></dd>
    </div>
    <div class="rfx-info-box">
        <dt><?php esc_html_e('Completed at', 'refaxination'); ?></dt>
        <dd><?php echo esc_html($lastOp->completed_at ?? '-'); ?></dd>
    </div>
</div>
<?php endif; ?>
