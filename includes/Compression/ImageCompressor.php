<?php

declare(strict_types=1);

namespace Refaxination\Compression;

use Refaxination\Database;
use Refaxination\Enum\OperationType;
use Refaxination\Filesystem\ProtectedDir;

class ImageCompressor
{
    public const DEFAULT_STATUSES = ['referenced', 'library_only'];
    public const QUARANTINE_DIR   = 'refaxination-originals';

    private string $uploadsDir;
    private string $quarantineDir;

    public function __construct()
    {
        $upload           = wp_upload_dir();
        $this->uploadsDir = trailingslashit($upload['basedir']);
        $this->quarantineDir = $this->uploadsDir . self::QUARANTINE_DIR . '/';
    }

    public function countCandidates(array $statuses, bool $force): int
    {
        global $wpdb;

        $statuses           = $this->normalizeStatuses($statuses);
        $mimePlaceholders   = implode(',', array_fill(0, count(ImageInfo::SUPPORTED), '%s'));
        $statusPlaceholders = implode(',', array_fill(0, count($statuses), '%s'));
        $params             = array_merge(ImageInfo::SUPPORTED, $statuses, [$force ? 1 : 0]);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i
                 WHERE mime_type IN ({$mimePlaceholders}) AND status IN ({$statusPlaceholders})
                   AND status != 'moved' AND (%d = 1 OR compressed_at IS NULL)",
                Database::filesTable(),
                ...$params
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    public function run(
        EngineResolver $resolver,
        array $statuses,
        int $maxQuality = 100,
        float $minSaving = 1.0,
        int $batchSize = 50,
        bool $dryRun = false,
        bool $resume = false,
        bool $force = false,
        ?string $engineName = null,
        ?int $maxWidth = null,
        ?int $maxHeight = null,
    ): void {
        global $wpdb;

        $total = $this->countCandidates($statuses, $force);

        if ($total === 0) {
            \WP_CLI::success(__('No images to compress.', 'refaxination'));
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $cursor = 0;
        if ($resume) {
            $cursor = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->prepare(
                    'SELECT resume_cursor FROM %i WHERE operation_type = %s AND status = %s ORDER BY started_at DESC LIMIT 1',
                    Database::opsTable(),
                    OperationType::Compress->value,
                    'interrupted'
                )
            );
            if ($cursor > 0) {
                // translators: %d is the last file ID processed by the interrupted operation.
                \WP_CLI::line(sprintf(__('Resuming after file ID %d.', 'refaxination'), $cursor));
            }
        }

        $opId = Database::startOperation(OperationType::Compress->value, $batchSize, [
            'dry_run'    => $dryRun,
            'statuses'   => $statuses,
            'engine'     => $engineName,
            'quality'    => $maxQuality,
            'max_width'  => $maxWidth,
            'max_height' => $maxHeight,
            'min_saving' => $minSaving,
            'force'      => $force,
            'resume'     => $resume,
        ]);
        Database::updateOperation($opId, ['items_total' => $total]);

        $engines = implode(', ', array_map(static fn($e): string => $e->name(), $resolver->engines()));
        $label   = $dryRun ? __('[DRY RUN] ', 'refaxination') : '';
        // translators: %1$s is an optional "[DRY RUN] " prefix, %2$s the number of images, %3$s the engine list.
        \WP_CLI::line(sprintf(__('%1$sCompressing %2$s images (engines: %3$s)...', 'refaxination'), $label, number_format($total), $engines));

        if (! $dryRun) {
            ProtectedDir::ensure($this->quarantineDir);
        }

        $progress   = \WP_CLI\Utils\make_progress_bar(__('Compressing', 'refaxination'), $total);
        $processed  = 0;
        $compressed = 0;
        $skipped    = 0;
        $errors     = 0;
        $saved      = 0;
        $reasons    = [];

        $statuses           = $this->normalizeStatuses($statuses);
        $mimePlaceholders   = implode(',', array_fill(0, count(ImageInfo::SUPPORTED), '%s'));
        $statusPlaceholders = implode(',', array_fill(0, count($statuses), '%s'));
        $params             = array_merge(ImageInfo::SUPPORTED, $statuses, [$force ? 1 : 0]);

        do {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $batch = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->prepare(
                    "SELECT id, relative_path, filename, file_size, mime_type, is_thumbnail, attachment_id, parent_id
                     FROM %i
                     WHERE mime_type IN ({$mimePlaceholders}) AND status IN ({$statusPlaceholders})
                       AND status != 'moved' AND (%d = 1 OR compressed_at IS NULL) AND id > %d
                     ORDER BY id ASC
                     LIMIT %d",
                    ...array_merge([Database::filesTable()], $params, [$cursor, $batchSize])
                ),
                ARRAY_A
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            foreach ($batch as $file) {
                try {
                    $saved += $this->processFile($file, $resolver, $maxQuality, $minSaving, $dryRun, $opId, $maxWidth, $maxHeight);
                    $compressed++;
                } catch (SkipFile $skip) {
                    $skipped++;
                    $reasons[$skip->getMessage()] = ($reasons[$skip->getMessage()] ?? 0) + 1;
                    if ($skip->log) {
                        Database::appendOperationError($opId, "Skipped {$file['relative_path']}: " . $skip->getMessage());
                    }
                } catch (\Throwable $e) {
                    $errors++;
                    Database::appendOperationError($opId, "Failed {$file['relative_path']}: " . $e->getMessage());
                    // translators: %1$s is the relative file path, %2$s the error message.
                    \WP_CLI::warning(sprintf(__('Failed: %1$s - %2$s', 'refaxination'), $file['relative_path'], $e->getMessage()));
                }

                $processed++;
                $cursor = (int) $file['id'];
                $progress->tick();
            }

            Database::updateOperation($opId, [
                'items_processed' => $processed,
                'items_skipped'   => $skipped,
                'items_error'     => $errors,
                'resume_cursor'   => (string) $cursor,
            ]);
        } while (count($batch) === $batchSize);

        $progress->finish();

        Database::updateOperation($opId, ['resume_cursor' => null]);
        Database::completeOperation($opId);

        if ($reasons !== []) {
            arsort($reasons);
            $rows = [];
            foreach ($reasons as $reason => $count) {
                $rows[] = ['reason' => $reason, 'files' => number_format($count)];
            }
            \WP_CLI::line(__('Skipped files:', 'refaxination'));
            \WP_CLI\Utils\format_items('table', $rows, ['reason', 'files']);
        }

        $message = $dryRun
            // translators: %1$s images that would be compressed, %2$s bytes that would be saved, %3$s skipped, %4$s errors.
            ? __('%1$s images would be compressed, saving %2$s. %3$s skipped, %4$s errors.', 'refaxination')
            // translators: %1$s images compressed, %2$s bytes saved, %3$s skipped, %4$s errors.
            : __('%1$s images compressed, %2$s saved. %3$s skipped, %4$s errors.', 'refaxination');

        \WP_CLI::success(sprintf($message, number_format($compressed), size_format($saved, 2) ?: '0 B', number_format($skipped), number_format($errors)));
    }

    private function processFile(
        array $file,
        EngineResolver $resolver,
        int $maxQuality,
        float $minSaving,
        bool $dryRun,
        int $opId,
        ?int $maxWidth = null,
        ?int $maxHeight = null,
    ): int {
        $relative = (string) $file['relative_path'];
        $absolute = $this->uploadsDir . $relative;

        if (! is_file($absolute)) {
            throw new SkipFile('file not found on disk');
        }

        // --force starts from the backed-up original so JPEG quality does not drop on every run.
        $backup = $this->quarantineDir . $relative;
        $source = $absolute;

        if (file_exists($backup)) {
            clearstatcache(true, $absolute);
            if ($this->lastCompressedSize((int) $file['id']) !== (int) filesize($absolute)) {
                throw new SkipFile('file changed since its last compression (original kept in quarantine)', true);
            }
            $source = $backup;
        }

        $info = ImageInspector::inspect($source);
        if ($info === null) {
            throw new SkipFile('not a readable JPEG/PNG/GIF/WebP');
        }

        $unsupported = $info->unsupportedReason();
        if ($unsupported !== null) {
            throw new SkipFile($unsupported); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }

        $engine = $resolver->pick($info);
        if ($engine === null) {
            throw new SkipFile('no available engine supports ' . $this->variantLabel($info)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }

        // Only the main file of an attachment is resized; its intermediate sizes are already smaller.
        $isMain  = empty($file['is_thumbnail']);
        $profile = CompressionProfile::for($info, $maxQuality, $isMain ? $maxWidth : null, $isMain ? $maxHeight : null);
        $width   = $profile->resizes() ? (int) $profile->width : $info->width;
        $height  = $profile->resizes() ? (int) $profile->height : $info->height;

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $tmp = wp_tempnam($file['filename']);

        try {
            $engine->compress($info, $tmp, $profile);
            clearstatcache(true, $tmp);

            if (! is_file($tmp) || filesize($tmp) === 0) {
                throw new \RuntimeException($engine->name() . ' produced an empty file.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
            }

            if (ImageInspector::sniff($tmp) !== $info->mime) {
                throw new SkipFile($engine->name() . ' changed the file format', true);
            }

            MetadataTransplanter::transplant($source, $tmp, $info, $width, $height);

            $result = ImageInspector::inspect($tmp);
            if ($result === null || $result->width !== $width || $result->height !== $height) {
                throw new SkipFile($engine->name() . ' changed the dimensions', true);
            }

            if ($result->frames !== $info->frames) {
                throw new SkipFile($engine->name() . ' changed the frame count', true);
            }

            if (! MetadataTransplanter::sameMetadata($source, $tmp, $info->mime)) {
                throw new SkipFile('metadata could not be preserved', true);
            }

            // A resized image cannot have identical pixels; the dimension check above covers it.
            if ($profile->lossless && ! $profile->resizes() && ! $engine->pixelsIdentical($source, $tmp, $info)) {
                throw new SkipFile($engine->name() . ' could not keep the pixels identical', true);
            }

            clearstatcache(true, $source);
            clearstatcache(true, $absolute);
            clearstatcache(true, $tmp);
            $originalSize = (int) filesize($source);
            $currentSize  = (int) filesize($absolute);
            $newSize      = (int) filesize($tmp);
            $saving       = $currentSize > 0 ? ($currentSize - $newSize) / $currentSize * 100 : 0;

            if ($newSize >= $currentSize || $saving < $minSaving) {
                throw new SkipFile('no significant size gain');
            }

            if (! $dryRun) {
                $mtime = (int) filemtime($absolute);

                if ($source === $absolute) {
                    ProtectedDir::ensure(dirname($backup));
                    ProtectedDir::copyVerified($absolute, $backup);
                    ProtectedDir::touch($backup, $mtime);
                }

                ProtectedDir::copyVerified($tmp, $absolute);
                ProtectedDir::touch($absolute, $mtime);

                $this->markFile((int) $file['id'], $newSize, current_time('mysql'));
                $this->syncAttachmentMeta($file, $newSize, $width, $height);
            }

            $this->logCompression((int) $file['id'], $opId, $engine->name(), $info->mime, $profile, $originalSize, $newSize, $backup, $dryRun);

            if ($dryRun) {
                \WP_CLI::line(sprintf(
                    '  [DRY] %s  %s → %s (-%s%%, %s)%s',
                    $relative,
                    size_format($currentSize, 1),
                    size_format($newSize, 1),
                    number_format($saving, 1),
                    $engine->name(),
                    $profile->resizes() ? sprintf('  %dx%d → %dx%d', $info->width, $info->height, $width, $height) : ''
                ));
            }

            return $currentSize - $newSize;
        } finally {
            if (is_file($tmp)) {
                wp_delete_file($tmp);
            }
        }
    }

    public function restore(bool $all = false, ?int $fileId = null, bool $dryRun = false): void
    {
        global $wpdb;

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT c.file_id, MAX(c.backup_path) AS backup_path, MAX(f.relative_path) AS known_path, MAX(f.attachment_id) AS attachment_id, MAX(f.parent_id) AS parent_id
                 FROM %i c
                 LEFT JOIN %i f ON f.id = c.file_id
                 WHERE c.is_dry_run = 0 AND c.restored_at IS NULL AND (%d = 1 OR c.file_id = %d)
                 GROUP BY c.file_id
                 ORDER BY c.file_id ASC",
                Database::compressionsTable(),
                Database::filesTable(),
                $all ? 1 : 0,
                (int) $fileId
            ),
            ARRAY_A
        );

        if ($rows === []) {
            \WP_CLI::error(__('No compressed files to restore.', 'refaxination'));
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $opId = Database::startOperation(OperationType::CompressRestore->value, count($rows), [
            'dry_run' => $dryRun,
            'file_id' => $fileId,
            'all'     => $all,
        ]);
        Database::updateOperation($opId, ['items_total' => count($rows)]);

        $processed = 0;
        $errors    = 0;
        $progress  = $dryRun ? null : \WP_CLI\Utils\make_progress_bar(__('Restoring', 'refaxination'), count($rows));

        foreach ($rows as $row) {
            // The quarantine mirrors uploads/, so restore still works after `reset` empties the files table.
            $backup = (string) $row['backup_path'];
            $row['relative_path'] = str_starts_with($backup, $this->quarantineDir)
                ? substr($backup, strlen($this->quarantineDir))
                : (string) ($row['known_path'] ?? '#' . $row['file_id']);
            $target = $this->uploadsDir . $row['relative_path'];

            if ($dryRun) {
                // translators: %s is the relative path of the image being restored.
                \WP_CLI::line(sprintf(__('  [DRY] %s ← original from refaxination-originals/', 'refaxination'), $row['relative_path']));
                $processed++;
                continue;
            }

            try {
                if ($backup === '' || ! str_starts_with($backup, $this->quarantineDir) || ! file_exists($backup)) {
                    throw new \RuntimeException('Original not found in quarantine (it may have been purged).');
                }

                $mtime = (int) filemtime($backup);
                ProtectedDir::copyVerified($backup, $target);
                ProtectedDir::touch($target, $mtime);

                $size     = (int) filesize($target);
                $original = ImageInspector::inspect($target);
                $this->markFile((int) $row['file_id'], $size, null);
                $this->syncAttachmentMeta($row, $size, $original?->width, $original?->height);

                $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    'UPDATE %i SET restored_at = %s WHERE file_id = %d AND is_dry_run = 0 AND restored_at IS NULL',
                    Database::compressionsTable(),
                    current_time('mysql'),
                    (int) $row['file_id']
                ));

                wp_delete_file($backup);
                $processed++;
            } catch (\Throwable $e) {
                $errors++;
                Database::appendOperationError($opId, "Failed to restore {$row['relative_path']}: " . $e->getMessage());
                // translators: %1$s is the relative file path, %2$s the error message.
                \WP_CLI::warning(sprintf(__('Failed: %1$s - %2$s', 'refaxination'), $row['relative_path'], $e->getMessage()));
            }

            $progress?->tick();
            Database::updateOperation($opId, ['items_processed' => $processed, 'items_error' => $errors]);
        }

        $progress?->finish();
        Database::completeOperation($opId);

        // translators: %1$s is the number of images restored, %2$s the error count.
        \WP_CLI::success(sprintf(__('%1$s images restored. %2$s errors.', 'refaxination'), number_format($processed), $errors));
    }

    public function purgeQuarantine(int $olderThanDays = 0, bool $dryRun = false): array
    {
        global $wpdb;

        $cutoff = $olderThanDays > 0
            ? gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - $olderThanDays * DAY_IN_SECONDS) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- compared with current_time('mysql') values.
            : '9999-12-31 23:59:59';

        $backups = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT backup_path
                 FROM %i
                 WHERE is_dry_run = 0 AND restored_at IS NULL AND backup_path != ''
                 GROUP BY backup_path
                 HAVING MAX(compressed_at) < %s",
                Database::compressionsTable(),
                $cutoff
            )
        );

        $files = 0;
        $bytes = 0;

        foreach ($backups as $backup) {
            if (! str_starts_with($backup, $this->quarantineDir)) {
                continue;
            }

            if (file_exists($backup)) {
                $bytes += (int) filesize($backup);
                if (! $dryRun) {
                    wp_delete_file($backup);
                }
            }
            $files++;

            if (! $dryRun) {
                $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    "UPDATE %i SET backup_path = '' WHERE backup_path = %s",
                    Database::compressionsTable(),
                    $backup
                ));
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    public function countQuarantined(int $olderThanDays = 0): int
    {
        return $this->purgeQuarantine($olderThanDays, true)['files'];
    }

    private function normalizeStatuses(array $statuses): array
    {
        $statuses = array_values(array_diff($statuses, ['moved']));

        return $statuses === [] ? self::DEFAULT_STATUSES : $statuses;
    }

    private function lastCompressedSize(int $fileId): ?int
    {
        global $wpdb;

        $size = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'SELECT compressed_size FROM %i WHERE file_id = %d AND is_dry_run = 0 AND restored_at IS NULL ORDER BY id DESC LIMIT 1',
            Database::compressionsTable(),
            $fileId
        ));

        return $size === null ? null : (int) $size;
    }

    private function markFile(int $fileId, int $size, ?string $compressedAt): void
    {
        global $wpdb;

        $wpdb->update(Database::filesTable(), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'file_size'     => $size,
            'compressed_at' => $compressedAt,
        ], ['id' => $fileId]);
    }

    private function logCompression(
        int $fileId,
        int $opId,
        string $engine,
        string $mime,
        CompressionProfile $profile,
        int $originalSize,
        int $newSize,
        string $backup,
        bool $dryRun,
    ): void {
        global $wpdb;

        $wpdb->insert(Database::compressionsTable(), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'file_id'         => $fileId,
            'operation_id'    => $opId,
            'engine'          => $engine,
            'mime_type'       => $mime,
            'quality'         => $profile->lossless ? 0 : $profile->quality,
            'original_size'   => $originalSize,
            'compressed_size' => $newSize,
            'backup_path'     => $dryRun ? '' : $backup,
            'is_dry_run'      => $dryRun ? 1 : 0,
            'compressed_at'   => current_time('mysql'),
        ]);
    }

    private function syncAttachmentMeta(array $file, int $size, ?int $width = null, ?int $height = null): void
    {
        global $wpdb;

        $attachmentId = (int) ($file['attachment_id'] ?? 0);

        if ($attachmentId === 0 && ! empty($file['parent_id'])) {
            $attachmentId = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                'SELECT attachment_id FROM %i WHERE id = %d',
                Database::filesTable(),
                (int) $file['parent_id']
            ));
        }

        if ($attachmentId === 0) {
            return;
        }

        $meta = wp_get_attachment_metadata($attachmentId, true);
        if (! is_array($meta)) {
            return;
        }

        $relative = (string) $file['relative_path'];
        $filename = basename($relative);
        $changed  = false;

        if (($meta['file'] ?? null) === $relative) {
            if (isset($meta['filesize'])) {
                $meta['filesize'] = $size;
                $changed          = true;
            }

            // Only the main file is ever resized, so only its dimensions can change.
            if ($width !== null && $height !== null
                && ((int) ($meta['width'] ?? 0) !== $width || (int) ($meta['height'] ?? 0) !== $height)) {
                $meta['width']  = $width;
                $meta['height'] = $height;
                $changed        = true;
            }
        }

        foreach ((array) ($meta['sizes'] ?? []) as $name => $data) {
            if (is_array($data) && ($data['file'] ?? null) === $filename && isset($data['filesize'])) {
                $meta['sizes'][$name]['filesize'] = $size;
                $changed                          = true;
            }
        }

        if ($changed) {
            wp_update_attachment_metadata($attachmentId, $meta);
        }
    }

    private function variantLabel(ImageInfo $info): string
    {
        return match ($info->mime) {
            ImageInfo::JPEG => 'JPEG (' . ($info->detail('subsampling') ?? '?') . ')',
            ImageInfo::PNG  => sprintf('PNG (%d-bit, type %d%s)', $info->detail('bit_depth'), $info->detail('color_type'), $info->hasAlpha ? ', alpha' : ''),
            ImageInfo::GIF  => $info->isAnimated() ? 'animated GIF' : 'GIF',
            ImageInfo::WEBP => 'WebP' . ($info->hasAlpha ? ' with alpha' : ''),
            default         => $info->mime,
        };
    }
}
