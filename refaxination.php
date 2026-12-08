<?php

/**
 * Plugin Name:       Refaxination
 * Plugin URI:        https://github.com/butialabs/refaxination
 * Description:       Audits and manages orphaned files in Uploads and compresses images without changing format or removing metadata. Works on WordPress and ClassicPress. All operations via WP-CLI.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Tested up to:      7.0
 * Requires PHP:      8.2
 * Author:            Butiá Labs
 * Author URI:        https://butialabs.com
 * License:           GPL-2.0-or-later
 * Text Domain:       refaxination
 * Domain Path:       /languages
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('REFAXINATION_VERSION', '1.1.0');
define('REFAXINATION_DIR', plugin_dir_path(__FILE__));
define('REFAXINATION_URL', plugin_dir_url(__FILE__));

// Before Composer: its platform check would take the whole site down on an old PHP.
require_once REFAXINATION_DIR . 'includes/Platform.php';

if (! \Refaxination\Platform::isSupported()) {
    add_action('admin_notices', static function (): void {
        if (! current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html((string) \Refaxination\Platform::unsupportedReason())
        );
    });
    return;
}

require_once REFAXINATION_DIR . 'vendor/autoload.php';

register_activation_hook(__FILE__, static function (): void {
    \Refaxination\Database::install();
});

add_action('plugins_loaded', static function (): void {
    \Refaxination\Refaxination::getInstance()->init();
});
