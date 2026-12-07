<?php
/**
 * Boot, activation and deactivation.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida;

use Rapida\Cache\DropIn;
use Rapida\Cache\Purger;
use Rapida\Contract\HasHooks;

defined('ABSPATH') || exit;

final class Plugin
{
    /** @var array<int, class-string<HasHooks>> */
    public const SERVICES = [
        Cache\Writer::class,
        Cache\Purger::class,
        Compat\WooCommerce::class,
        Admin\Page::class,
    ];

    public static function boot(): void
    {
        // A site turned into a network after activation: stay off rather than run a cache built for one site.
        if (is_multisite()) {
            add_action('admin_notices', static function (): void {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Rapida is paused: it does not support multisite. Deactivate it.', 'rapida') . '</p></div>';
                }
            });
            return;
        }
        if (self::otherCacheActive()) {
            add_action('admin_notices', static function (): void {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Rapida is paused: WP Rocket is active. Run one page cache plugin, not both.', 'rapida') . '</p></div>';
                }
            });
            return;
        }
        // The paid all-in-one Rapida loaded after this copy: its calls resolve to these same classes, so the cache keeps
        // being purged correctly; say that one copy should go.
        if (function_exists('rapida_fs')) {
            add_action('admin_notices', static function (): void {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Two copies of Rapida are active. Deactivate one of them.', 'rapida') . '</p></div>';
                }
            });
        }
        foreach (self::SERVICES as $class) {
            (new $class())->registerHooks();
        }
        add_action('rapida_expire', [Purger::class, 'expire']);
        add_action('init', [DropIn::class, 'syncHost']);
        // Fired on init so an add-on can listen from plugins_loaded at any priority.
        add_action('init', static fn () => do_action('rapida/booted'), 0);
    }

    public static function activate(): void
    {
        if (is_multisite()) {
            deactivate_plugins(plugin_basename(RAPIDA_DIR . 'rapida.php'));
            wp_die(esc_html__('Rapida supports single-site WordPress only. It cannot be activated on a multisite network.', 'rapida'));
        }
        if (self::otherCacheActive() || (function_exists('is_plugin_active') && is_plugin_active('wp-rocket/wp-rocket.php'))) {
            deactivate_plugins(plugin_basename(RAPIDA_DIR . 'rapida.php'));
            wp_die(esc_html__('Deactivate WP Rocket first. Rapida and WP Rocket both run a page cache drop-in, so only one of them can be active.', 'rapida'));
        }
        $error = DropIn::install();
        if ($error !== '') {
            set_transient('rapida_install_error', $error, DAY_IN_SECONDS);
        }
        if (! wp_next_scheduled('rapida_expire')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'rapida_expire');
        }
    }

    /** Removes the drop-in, the WP_CACHE line, cached pages and the scheduled event. Settings stay. */
    public static function deactivate(): void
    {
        Purger::stop();
        wp_clear_scheduled_hook('rapida_expire');
        DropIn::uninstall();
        self::removeDir(WP_CONTENT_DIR . '/cache/rapida');
        delete_transient('rapida_install_error');
    }

    private static function otherCacheActive(): bool
    {
        return defined('WP_ROCKET_VERSION');
    }

    public static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : wp_delete_file($item->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
        }
        @rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
    }
}
