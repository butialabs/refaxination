<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

global $wpdb;

require_once REFAXINATION_DIR . 'admin/views/partials/helpers.php';

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$compression = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->prepare(
        'SELECT COUNT(*) AS files, COALESCE(SUM(original_size), 0) AS original, COALESCE(SUM(original_size - compressed_size), 0) AS saved
         FROM %i
         WHERE restored_at IS NULL AND id IN (SELECT MAX(id) FROM %i WHERE is_dry_run = 0 GROUP BY file_id)',
        \Refaxination\Database::compressionsTable(),
        \Refaxination\Database::compressionsTable()
    ),
    ARRAY_A
);
$waiting = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->prepare(
        'SELECT COUNT(*) FROM %i WHERE compressed_at IS NULL AND status IN (%s, %s) AND mime_type IN (%s, %s, %s, %s)',
        \Refaxination\Database::filesTable(),
        'referenced',
        'library_only',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp'
    )
);
$quarantine = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->prepare(
        "SELECT COUNT(DISTINCT backup_path) AS files, COALESCE(SUM(original_size), 0) AS bytes
         FROM %i
         WHERE is_dry_run = 0 AND restored_at IS NULL AND backup_path != '' AND id IN (SELECT MAX(id) FROM %i WHERE is_dry_run = 0 GROUP BY file_id)",
        \Refaxination\Database::compressionsTable(),
        \Refaxination\Database::compressionsTable()
    ),
    ARRAY_A
);
$savedBytes    = (int) ($compression['saved'] ?? 0);
$originalBytes = (int) ($compression['original'] ?? 0);
$savedPct      = $originalBytes > 0 ? round($savedBytes / $originalBytes * 100, 1) : 0;
$engines       = \Refaxination\Compression\EngineResolver::all();
$lastOp        = \Refaxination\Database::getLastOperation(['compress', 'compress_restore']);
$lastOpTitle   = __('Last compression operation', 'refaxination');
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>

<h2><?php esc_html_e('Compression summary', 'refaxination'); ?></h2>

<div class="rfx-stats-grid">
    <div class="rfx-stat-card" style="border-left-color: #00897B">
        <h3><?php esc_html_e('Compressed', 'refaxination'); ?></h3>
        <div class="rfx-count"><?php echo number_format((int) ($compression['files'] ?? 0)); ?></div>
        <div class="rfx-size">&minus;<?php echo esc_html(refaxination_human_bytes($savedBytes)); ?></div>
        <div class="rfx-desc"><?php esc_html_e('Images compressed in place (space saved)', 'refaxination'); ?></div>
    </div>
    <div class="rfx-stat-card" style="border-left-color: #4CAF50">
        <h3><?php esc_html_e('Space saved', 'refaxination'); ?></h3>
        <div class="rfx-count"><?php echo esc_html(number_format_i18n($savedPct, 1)); ?>%</div>
        <div class="rfx-size"><?php echo esc_html(refaxination_human_bytes($originalBytes)); ?></div>
        <div class="rfx-desc"><?php esc_html_e('Of the original size of the compressed images', 'refaxination'); ?></div>
    </div>
    <div class="rfx-stat-card" style="border-left-color: #2196F3">
        <h3><?php esc_html_e('Waiting', 'refaxination'); ?></h3>
        <div class="rfx-count"><?php echo number_format($waiting); ?></div>
        <div class="rfx-desc"><?php esc_html_e('Images in use not compressed yet', 'refaxination'); ?></div>
    </div>
    <div class="rfx-stat-card" style="border-left-color: #9E9E9E">
        <h3><?php esc_html_e('Quarantine', 'refaxination'); ?></h3>
        <div class="rfx-count"><?php echo number_format((int) ($quarantine['files'] ?? 0)); ?></div>
        <div class="rfx-size"><?php echo esc_html(refaxination_human_bytes((int) ($quarantine['bytes'] ?? 0))); ?></div>
        <div class="rfx-desc"><?php esc_html_e('Originals in uploads/refaxination-originals/', 'refaxination'); ?></div>
    </div>
</div>

<?php if ($waiting === 0 && (int) ($compression['files'] ?? 0) === 0) : ?>
<p class="rfx-cmd-desc"><?php esc_html_e('Compression works on indexed files: run the file and reference scans in the Cleanup tab first.', 'refaxination'); ?></p>
<?php endif; ?>

<h2><?php esc_html_e('Engines', 'refaxination'); ?></h2>
<p class="rfx-engines">
    <?php foreach ($engines as $engine) : // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
        <span class="rfx-engine-chip <?php echo $engine->isAvailable() ? 'is-available' : 'is-missing'; ?>">
            <?php echo esc_html($engine->name()); ?>
            <?php echo $engine->isAvailable() ? '&#10003;' : '&#10007;'; ?>
        </span>
    <?php endforeach; ?>
    <br><small><?php esc_html_e('Automatic order: vips (php-vips with FFI) > imagick > gd. Files no available engine can handle without loss are skipped.', 'refaxination'); ?></small>
</p>

<?php include REFAXINATION_DIR . 'admin/views/partials/last-operation.php'; ?>

<?php include REFAXINATION_DIR . 'admin/views/partials/platform.php'; ?>

<h2><?php esc_html_e('WP-CLI command builder', 'refaxination'); ?></h2>
<p style="color:#555;font-size:13px;margin-bottom:0"><?php esc_html_e('Select a command, configure its options, and copy the result to your terminal. All actions run via SSH/WP-CLI, this interface is read-only.', 'refaxination'); ?></p>

<div class="rfx-cli-gen" id="rfx-cli-gen">

    <div class="rfx-cmd-tabs" role="tablist">
        <button class="rfx-cmd-tab active" data-cmd="compress"    role="tab"><?php esc_html_e('Compress images', 'refaxination'); ?></button>
        <button class="rfx-cmd-tab" data-cmd="compress-restore" role="tab"><?php esc_html_e('Restore compression', 'refaxination'); ?></button>
        <button class="rfx-cmd-tab" data-cmd="compress-engines" role="tab"><?php esc_html_e('Engines', 'refaxination'); ?></button>
        <button class="rfx-cmd-tab" data-cmd="compress-purge" role="tab"><?php esc_html_e('Empty quarantine', 'refaxination'); ?></button>
    </div>

    <div class="rfx-cmd-body">

        <!-- COMPRESS -->
        <div class="rfx-cmd-panel" data-panel="compress">
            <p class="rfx-cmd-desc">
                <?php
                /* translators: HTML tags <strong>, <em> and <code> must be preserved */
                echo wp_kses_post(__('Re-encodes images in place to save space with the highest possible quality. <strong>The format never changes</strong>: JPEG stays JPEG, PNG stays PNG, GIF stays GIF and WebP stays WebP. PNG, GIF and lossless WebP are compressed <em>losslessly</em> (pixels are verified to be identical); JPEG keeps its original quality, capped by <code>--quality</code>. Dimensions only change when <code>--max-width</code> or <code>--max-height</code> is set. EXIF, XMP, IPTC and ICC data are kept byte for byte, and a file is only replaced when it gets smaller. The originals stay in quarantine in <code>uploads/refaxination-originals/</code>.', 'refaxination'));
                ?>
            </p>
            <div class="rfx-options-grid">

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-dryrun-chk" checked>
                        <div>
                            <label for="c-dryrun-chk"><?php esc_html_e('Dry run', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--dry-run</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <strong> must be preserved */
                        echo wp_kses_post(__('Compresses to a temporary file and lists the savings per image <strong>without replacing anything</strong>. Recommended before the first real run.', 'refaxination'));
                        ?>
                    </p>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-quality-chk">
                        <div>
                            <label for="c-quality-chk"><?php esc_html_e('Maximum JPEG quality', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--quality=&lt;n&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <strong> must be preserved */
                        echo wp_kses_post(__('Upper limit for JPEG and lossy WebP. Images saved at a lower quality keep their own quality, so they never get worse than they are. <strong>Default: 100.</strong>', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-option-input-row" id="c-quality-row" style="display:none">
                        <label for="c-quality-val"><?php esc_html_e('Quality:', 'refaxination'); ?></label>
                        <input type="number" id="c-quality-val" value="100" min="1" max="100">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-maxdim-chk">
                        <div>
                            <label for="c-maxdim-chk"><?php esc_html_e('Maximum dimensions', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--max-width=&lt;px&gt; --max-height=&lt;px&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <strong> must be preserved */
                        echo wp_kses_post(__('Scales larger images down to fit these limits, keeping the aspect ratio (a 5000x1000 image with a 2000x2000 limit becomes 2000x400). Fill in one or both. <strong>Only the main file is resized</strong>, thumbnails are left as they are.', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-option-input-row" id="c-maxdim-row" style="display:none">
                        <label for="c-maxwidth-val"><?php esc_html_e('Width:', 'refaxination'); ?></label>
                        <input type="number" id="c-maxwidth-val" value="2000" min="1" placeholder="px">
                        <label for="c-maxheight-val"><?php esc_html_e('Height:', 'refaxination'); ?></label>
                        <input type="number" id="c-maxheight-val" value="2000" min="1" placeholder="px">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-engine-chk">
                        <div>
                            <label for="c-engine-chk"><?php esc_html_e('Force engine', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--engine=&lt;engine&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Uses only the chosen engine instead of the automatic choice.', 'refaxination'); ?>
                    </p>
                    <div class="rfx-option-input-row" id="c-engine-row" style="display:none">
                        <select id="c-engine-val">
                            <?php foreach ($engines as $engine) : // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
                                <option value="<?php echo esc_attr($engine->name()); ?>" <?php disabled(! $engine->isAvailable()); ?>><?php echo esc_html($engine->name()); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-minsaving-chk">
                        <div>
                            <label for="c-minsaving-chk"><?php esc_html_e('Minimum saving', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--min-saving=&lt;%&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <strong> must be preserved */
                        echo wp_kses_post(__('A file is only replaced when it shrinks by at least this percentage. <strong>Default: 1.</strong>', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-option-input-row" id="c-minsaving-row" style="display:none">
                        <label for="c-minsaving-val"><?php esc_html_e('Percent:', 'refaxination'); ?></label>
                        <input type="number" id="c-minsaving-val" value="1" min="0" max="99" step="0.5">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-batch-chk">
                        <div>
                            <label for="c-batch-chk"><?php esc_html_e('Batch size', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--batch=&lt;n&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <strong> must be preserved */
                        echo wp_kses_post(__('Images processed between progress saves. <strong>Default: 50.</strong>', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-option-input-row" id="c-batch-row" style="display:none">
                        <label for="c-batch-val"><?php esc_html_e('Files per batch:', 'refaxination'); ?></label>
                        <input type="number" id="c-batch-val" value="50" min="1" max="1000">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-resume-chk">
                        <div>
                            <label for="c-resume-chk"><?php esc_html_e('Resume interrupted compression', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--resume</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Continues after the last image processed by an interrupted run. Images already compressed are always skipped anyway.', 'refaxination'); ?>
                    </p>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-force-chk">
                        <div>
                            <label for="c-force-chk"><?php esc_html_e('Recompress', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--force</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Also processes images that were already compressed, starting again from the original in quarantine.', 'refaxination'); ?>
                    </p>
                </div>

                <div class="rfx-option" style="grid-column: 1 / -1">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="c-status-chk">
                        <div>
                            <label for="c-status-chk"><?php esc_html_e('File statuses', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--status=&lt;list&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tags <em> must be preserved */
                        echo wp_kses_post(__('By default only images in use are compressed (<em>referenced</em> and <em>library only</em>). Files in the cleanup quarantine (<em>moved</em>) are never touched.', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-sources-grid" id="c-statuses" style="display:none">
                        <?php
                        $compressStatuses = [ // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
                            'referenced'   => [__('Referenced', 'refaxination'), true],
                            'library_only' => [__('Library Only', 'refaxination'), true],
                            'pending'      => [__('Pending', 'refaxination'), false],
                            'orphan'       => [__('Orphan', 'refaxination'), false],
                        ];
                        foreach ($compressStatuses as $val => [$label, $checked]) : // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
                        ?>
                        <label class="rfx-source-chip<?php echo $checked ? ' checked' : ''; ?>">
                            <input type="checkbox" class="rfx-status-input" value="<?php echo esc_attr($val); ?>" <?php checked($checked); ?>>
                            <?php echo esc_html($label); ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- COMPRESS RESTORE -->
        <div class="rfx-cmd-panel" data-panel="compress-restore" style="display:none">
            <p class="rfx-cmd-desc">
                <?php
                /* translators: HTML tags <code> must be preserved */
                echo wp_kses_post(__('Puts back the original of compressed images from the quarantine in <code>uploads/refaxination-originals/</code>. To free that space once you are happy with the result, run <code>wp refaxination compress purge-quarantine</code> (restore is then no longer possible).', 'refaxination'));
                ?>
            </p>
            <div class="rfx-options-grid">

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cr-all-chk" checked>
                        <div>
                            <label for="cr-all-chk"><?php esc_html_e('Restore all', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--all</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Restores every compressed image.', 'refaxination'); ?>
                    </p>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cr-fileid-chk">
                        <div>
                            <label for="cr-fileid-chk"><?php esc_html_e('Specific file', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--file-id=&lt;id&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php
                        /* translators: HTML tag <code> must be preserved */
                        echo wp_kses_post(__('Restores a single image by its <code>refaxination_files</code> ID.', 'refaxination'));
                        ?>
                    </p>
                    <div class="rfx-option-input-row" id="cr-fileid-row" style="display:none">
                        <label for="cr-fileid-val"><?php esc_html_e('File ID:', 'refaxination'); ?></label>
                        <input type="number" id="cr-fileid-val" value="" min="1" placeholder="e.g. 4821">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cr-dryrun-chk">
                        <div>
                            <label for="cr-dryrun-chk"><?php esc_html_e('Dry run', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--dry-run</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Lists what would be restored without touching any file.', 'refaxination'); ?>
                    </p>
                </div>

            </div>
        </div>

        <!-- COMPRESS ENGINES -->
        <div class="rfx-cmd-panel" data-panel="compress-engines" style="display:none">
            <p class="rfx-cmd-desc">
                <?php esc_html_e('Lists the image engines available on the server, their version and the formats each one can handle.', 'refaxination'); ?>
            </p>
            <div class="rfx-options-grid">
                <div class="rfx-option" style="grid-column:1/-1">
                    <p style="margin:0;color:#888;font-size:13px;"><?php esc_html_e('No options available, this command takes no arguments.', 'refaxination'); ?></p>
                </div>
            </div>
        </div>

        <!-- PURGE QUARANTINE -->
        <div class="rfx-cmd-panel" data-panel="compress-purge" style="display:none">
            <p class="rfx-cmd-warning">
                <?php
                /* translators: HTML tag <strong> must be preserved */
                echo wp_kses_post(__('<strong>Important:</strong> originals deleted from the quarantine cannot be recovered, and those images can no longer be restored.', 'refaxination'));
                ?>
            </p>
            <p class="rfx-cmd-desc">
                <?php
                /* translators: HTML tag <code> must be preserved */
                echo wp_kses_post(__('Deletes the originals kept in quarantine in <code>uploads/refaxination-originals/</code> to free the space once you are happy with the result.', 'refaxination'));
                ?>
            </p>
            <div class="rfx-options-grid">

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cp-dryrun-chk" checked>
                        <div>
                            <label for="cp-dryrun-chk"><?php esc_html_e('Dry run', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--dry-run</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Shows how many originals and how much space would be freed, without deleting anything.', 'refaxination'); ?>
                    </p>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cp-older-chk">
                        <div>
                            <label for="cp-older-chk"><?php esc_html_e('Older than', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--older-than=&lt;days&gt;</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Only deletes originals of images compressed more than this many days ago.', 'refaxination'); ?>
                    </p>
                    <div class="rfx-option-input-row" id="cp-older-row" style="display:none">
                        <label for="cp-older-val"><?php esc_html_e('Days:', 'refaxination'); ?></label>
                        <input type="number" id="cp-older-val" value="30" min="1">
                    </div>
                </div>

                <div class="rfx-option">
                    <div class="rfx-option-header">
                        <input type="checkbox" id="cp-yes-chk">
                        <div>
                            <label for="cp-yes-chk"><?php esc_html_e('Skip confirmation', 'refaxination'); ?></label><br>
                            <span class="rfx-option-flag">--yes</span>
                        </div>
                    </div>
                    <p class="rfx-option-help">
                        <?php esc_html_e('Deletes without asking for confirmation in the terminal.', 'refaxination'); ?>
                    </p>
                </div>

            </div>
        </div>

<?php include REFAXINATION_DIR . 'admin/views/partials/builder-output.php'; ?>
