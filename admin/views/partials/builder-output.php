<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?>
        <div class="rfx-output-wrap">
            <div class="rfx-output-label"><?php esc_html_e('Generated command', 'refaxination'); ?></div>
            <div class="rfx-output-row">
                <div class="rfx-output-cmd" id="rfx-generated-cmd"></div>
                <button class="rfx-copy-btn" id="rfx-copy-btn" type="button">
                    <span id="rfx-copy-icon">&#x2398;</span>
                    <span id="rfx-copy-label"><?php esc_html_e('Copy', 'refaxination'); ?></span>
                </button>
            </div>
            <p class="rfx-output-note" id="rfx-output-note"></p>
        </div>

    </div><!-- .rfx-cmd-body -->
</div><!-- .rfx-cli-gen -->
