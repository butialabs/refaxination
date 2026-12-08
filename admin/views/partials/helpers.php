<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

if (! function_exists('refaxination_human_bytes')) {
    function refaxination_human_bytes(int $bytes): string // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $pow   = min((int) floor(log($bytes, 1024)), count($units) - 1);
        return round($bytes / (1024 ** $pow), 2) . ' ' . $units[$pow];
    }
}
