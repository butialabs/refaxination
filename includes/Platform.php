<?php

declare(strict_types=1);

namespace Refaxination;

// ClassicPress 2 is built on WordPress 6.2, so nothing newer than 6.2 may be used.
final class Platform
{
    public const MIN_PHP          = '8.2';
    public const MIN_WORDPRESS    = '6.2';
    public const MIN_CLASSICPRESS = '2.0';

    public static function isClassicPress(): bool
    {
        return function_exists('classicpress_version');
    }

    public static function name(): string
    {
        return self::isClassicPress() ? 'ClassicPress' : 'WordPress';
    }

    public static function version(): string
    {
        if (self::isClassicPress()) {
            return (string) \classicpress_version();
        }

        return (string) get_bloginfo('version');
    }

    public static function minimumVersion(): string
    {
        return self::isClassicPress() ? self::MIN_CLASSICPRESS : self::MIN_WORDPRESS;
    }

    public static function label(): string
    {
        return self::name() . ' ' . self::version();
    }

    public static function phpSupported(): bool
    {
        return version_compare(PHP_VERSION, self::MIN_PHP, '>=');
    }

    public static function platformSupported(): bool
    {
        return version_compare(self::numericVersion(), self::minimumVersion(), '>=');
    }

    public static function isSupported(): bool
    {
        return self::phpSupported() && self::platformSupported();
    }

    // Translates, so call it from init or later.
    public static function unsupportedReason(): ?string
    {
        if (! self::phpSupported()) {
            return sprintf(
                /* translators: %1$s is the required PHP version, %2$s the current one. */
                __('Refaxination requires PHP %1$s or higher (current: %2$s).', 'refaxination'),
                self::MIN_PHP,
                PHP_VERSION
            );
        }

        if (! self::platformSupported()) {
            return sprintf(
                /* translators: %1$s is the platform name (WordPress or ClassicPress), %2$s the required version, %3$s the current one. */
                __('Refaxination requires %1$s %2$s or higher (current: %3$s).', 'refaxination'),
                self::name(),
                self::minimumVersion(),
                self::version()
            );
        }

        return null;
    }

    // ClassicPress versions can carry suffixes such as "2.4.1+migration".
    private static function numericVersion(): string
    {
        return (string) preg_replace('/[^0-9.].*$/', '', self::version());
    }
}
