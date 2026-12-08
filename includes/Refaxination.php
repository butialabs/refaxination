<?php

declare(strict_types=1);

namespace Refaxination;

class Refaxination
{
    private static ?self $instance = null;

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    public function init(): void
    {
        add_action('init', [$this, 'loadTextdomain']);

        Database::install();

        if (is_admin()) {
            (new Admin\Admin())->registerHooks();
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('refaxination', Cli\Cli::class);
            \WP_CLI::add_command('refaxination scan', Cli\ScanCommand::class);
            \WP_CLI::add_command('refaxination compress', Cli\CompressCommand::class);
        }
    }

    public function loadTextdomain(): void
    {
        load_plugin_textdomain( // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
            'refaxination',
            false,
            dirname(plugin_basename(REFAXINATION_DIR . 'refaxination.php')) . '/languages'
        );
    }
}
