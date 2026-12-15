<?php

declare(strict_types=1);

namespace Refaxination\Cli;

use Refaxination\Compression\EngineResolver;
use Refaxination\Compression\ImageCompressor;
use Refaxination\Compression\ImageInfo;
use Refaxination\Enum\FileStatus;

/**
 * Compress images in place without changing their format or metadata.
 */
class CompressCommand extends \WP_CLI_Command
{
    /**
     * Compress indexed images, keeping format and metadata.
     *
     * PNG, GIF and lossless WebP stay lossless. JPEG keeps its own quality, up to --quality.
     * With --max-width and/or --max-height, larger main images are scaled down keeping their aspect ratio.
     * A file is only replaced when it gets smaller; the original stays in quarantine in uploads/refaxination-originals/.
     *
     * ## OPTIONS
     *
     * [--status=<list>]
     * : Comma-separated statuses: pending, referenced, library_only, orphan. Default: referenced,library_only.
     *
     * [--engine=<engine>]
     * : Use only this engine. Default: the best available (vips > imagick > gd).
     * ---
     * options:
     *   - vips
     *   - imagick
     *   - gd
     * ---
     *
     * [--quality=<n>]
     * : Maximum JPEG and lossy WebP quality (1-100). Default: 100.
     *
     * [--max-width=<px>]
     * : Maximum width of the main image file. Larger images are scaled down keeping the aspect ratio. Thumbnails are never resized.
     *
     * [--max-height=<px>]
     * : Maximum height of the main image file. Larger images are scaled down keeping the aspect ratio. Thumbnails are never resized.
     *
     * [--min-saving=<percent>]
     * : Minimum size reduction, in percent. Default: 1.
     *
     * [--batch=<n>]
     * : Files per iteration. Default: 50.
     *
     * [--dry-run]
     * : Report the savings without replacing anything.
     *
     * [--resume]
     * : Continue an interrupted run.
     *
     * [--force]
     * : Recompress files already compressed (from the backed-up original).
     *
     * [--yes]
     * : Skip the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp refaxination compress run --dry-run
     *     wp refaxination compress run --status=referenced --quality=85
     *     wp refaxination compress run --engine=imagick --batch=20 --yes
     *     wp refaxination compress run --max-width=2000 --max-height=2000 --dry-run
     *
     * @when after_wp_load
     */
    public function run(array $args, array $assoc_args): void
    {
        set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        wp_raise_memory_limit('image');

        $statuses  = $this->parseStatuses($assoc_args['status'] ?? null);
        $engine    = $assoc_args['engine'] ?? null;
        $quality   = (int) ($assoc_args['quality'] ?? 100);
        $maxWidth  = $this->parseDimension($assoc_args, 'max-width');
        $maxHeight = $this->parseDimension($assoc_args, 'max-height');
        $minSaving = (float) ($assoc_args['min-saving'] ?? 1);
        $batch     = max(1, (int) ($assoc_args['batch'] ?? 50));
        $dryRun    = isset($assoc_args['dry-run']);
        $resume    = isset($assoc_args['resume']);
        $force     = isset($assoc_args['force']);

        if ($quality < 1 || $quality > 100) {
            \WP_CLI::error(__('--quality must be between 1 and 100.', 'refaxination'));
        }

        if ($minSaving < 0 || $minSaving >= 100) {
            \WP_CLI::error(__('--min-saving must be between 0 and 99.', 'refaxination'));
        }

        try {
            $resolver = new EngineResolver($engine);
        } catch (\InvalidArgumentException $e) {
            \WP_CLI::error($e->getMessage());
            return;
        }

        if ($resolver->engines() === []) {
            \WP_CLI::error(__('No image engine available. Install the GD or Imagick extension, or php-vips with FFI.', 'refaxination'));
        }

        $compressor = new ImageCompressor();

        if (! $dryRun && ! isset($assoc_args['yes'])) {
            \WP_CLI::confirm(sprintf(
                // translators: %s is the number of images.
                __('Compress up to %s images in place? Originals stay in quarantine (refaxination-originals/) and can be restored with `wp refaxination compress restore`.', 'refaxination'),
                number_format($compressor->countCandidates($statuses, $force))
            ));
        }

        $compressor->run(
            resolver:   $resolver,
            statuses:   $statuses,
            maxQuality: $quality,
            minSaving:  $minSaving,
            batchSize:  $batch,
            dryRun:     $dryRun,
            resume:     $resume,
            force:      $force,
            engineName: $engine,
            maxWidth:   $maxWidth,
            maxHeight:  $maxHeight,
        );
    }

    /**
     * Restore compressed images from the quarantine in uploads/refaxination-originals/.
     *
     * ## OPTIONS
     *
     * [--all]
     * : Restore every compressed image.
     *
     * [--file-id=<id>]
     * : Restore one image by its refaxination_files ID.
     *
     * [--dry-run]
     * : Show what would be restored without touching anything.
     *
     * ## EXAMPLES
     *
     *     wp refaxination compress restore --all --dry-run
     *     wp refaxination compress restore --file-id=4821
     *
     * @when after_wp_load
     */
    public function restore(array $args, array $assoc_args): void
    {
        set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

        $all    = isset($assoc_args['all']);
        $fileId = isset($assoc_args['file-id']) ? (int) $assoc_args['file-id'] : null;

        if ($all === ($fileId !== null)) {
            \WP_CLI::error(__('Use either --all or --file-id=<id>.', 'refaxination'));
        }

        (new ImageCompressor())->restore(all: $all, fileId: $fileId, dryRun: isset($assoc_args['dry-run']));
    }

    /**
     * List the image engines available on this server.
     *
     * ## EXAMPLES
     *
     *     wp refaxination compress engines
     *
     * @when after_wp_load
     */
    public function engines(array $args, array $assoc_args): void
    {
        $short = [
            ImageInfo::JPEG => 'jpeg',
            ImageInfo::PNG  => 'png',
            ImageInfo::GIF  => 'gif',
            ImageInfo::WEBP => 'webp',
        ];

        $rows = [];
        foreach (EngineResolver::all() as $engine) {
            $available = $engine->isAvailable();
            $rows[]    = [
                'engine'    => $engine->name(),
                'available' => $available ? 'yes' : 'no',
                'version'   => $available ? $engine->version() : '-',
                'formats'   => $available
                    ? implode(', ', array_map(static fn(string $m): string => $short[$m] ?? $m, $engine->formats()))
                    : '-',
            ];
        }

        \WP_CLI\Utils\format_items('table', $rows, ['engine', 'available', 'version', 'formats']);
        \WP_CLI::line(__('Metadata (EXIF, XMP, IPTC, ICC) is restored byte for byte after every engine.', 'refaxination'));
    }

    /**
     * Delete the quarantined originals. Those images can no longer be restored.
     *
     * ## OPTIONS
     *
     * [--older-than=<days>]
     * : Only images compressed more than this many days ago. Default: all.
     *
     * [--dry-run]
     * : Show how much would be deleted.
     *
     * [--yes]
     * : Skip the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp refaxination compress purge-quarantine --older-than=30 --dry-run
     *
     * @subcommand purge-quarantine
     * @when after_wp_load
     */
    public function purge_quarantine(array $args, array $assoc_args): void
    {
        $days       = max(0, (int) ($assoc_args['older-than'] ?? 0));
        $dryRun     = isset($assoc_args['dry-run']);
        $compressor = new ImageCompressor();

        if (! $dryRun && ! isset($assoc_args['yes'])) {
            \WP_CLI::confirm(sprintf(
                // translators: %s is the number of quarantined originals.
                __('Permanently delete %s originals from the quarantine? Those images can no longer be restored.', 'refaxination'),
                number_format($compressor->countQuarantined($days))
            ));
        }

        $result = $compressor->purgeQuarantine($days, $dryRun);

        $message = $dryRun
            // translators: %1$s is the number of quarantined originals, %2$s their total size.
            ? __('%1$s originals would be deleted from the quarantine (%2$s).', 'refaxination')
            // translators: %1$s is the number of quarantined originals, %2$s their total size.
            : __('%1$s originals deleted from the quarantine (%2$s).', 'refaxination');

        \WP_CLI::success(sprintf($message, number_format($result['files']), size_format($result['bytes'], 2) ?: '0 B'));
    }

    private function parseDimension(array $assoc_args, string $key): ?int
    {
        if (! isset($assoc_args[$key])) {
            return null;
        }

        $value = trim((string) $assoc_args[$key]);

        if (! ctype_digit($value) || (int) $value < 1) {
            // translators: %s is the option name, e.g. --max-width.
            \WP_CLI::error(sprintf(__('--%s must be a positive whole number of pixels.', 'refaxination'), $key));
        }

        return (int) $value;
    }

    private function parseStatuses(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return ImageCompressor::DEFAULT_STATUSES;
        }

        $statuses = [];
        foreach (array_filter(array_map('trim', explode(',', $value))) as $status) {
            $enum = FileStatus::tryFrom($status);

            if ($enum === null || $enum === FileStatus::Moved) {
                // translators: %s is the invalid status value.
                \WP_CLI::error(sprintf(__('Invalid status "%s". Use pending, referenced, library_only or orphan.', 'refaxination'), $status));
            }

            $statuses[] = $enum->value;
        }

        return array_values(array_unique($statuses));
    }
}
