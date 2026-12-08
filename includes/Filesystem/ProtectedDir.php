<?php

declare(strict_types=1);

namespace Refaxination\Filesystem;

final class ProtectedDir
{
    public static function ensure(string $dir): void
    {
        $dir = untrailingslashit($dir);

        if (! is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $index = $dir . '/index.php';
        if (! file_exists($index)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny guard file.
            file_put_contents($index, '<?php // Silence is golden');
        }
    }

    public static function touch(string $file, int $mtime): void
    {
        global $wp_filesystem;

        if (! $wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        $wp_filesystem->touch($file, $mtime);
    }

    public static function copyVerified(string $source, string $dest): void
    {
        clearstatcache(true, $source);
        $expected = filesize($source);

        if (! copy($source, $dest)) {
            throw new \RuntimeException('copy() failed for: ' . basename($source)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }

        clearstatcache(true, $dest);
        if (filesize($dest) !== $expected) {
            throw new \RuntimeException('Size mismatch after copy for: ' . basename($source)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }
    }
}
