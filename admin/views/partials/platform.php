<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?>
<p class="rfx-platform">
    <?php
    printf(
        /* translators: %1$s is the platform and its version (e.g. "ClassicPress 2.4.1"), %2$s the PHP version. */
        esc_html__('Running on %1$s · PHP %2$s', 'refaxination'),
        esc_html(\Refaxination\Platform::label()),
        esc_html(PHP_VERSION)
    );
    ?>
</p>
