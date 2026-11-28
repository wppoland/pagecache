<?php
/**
 * Plugin Name:       Rapida - Page Cache and Preload
 * Plugin URI:        https://plogins.com/rapida/
 * Description:       Page cache served before WordPress loads, with sitemap preload, WooCommerce-safe purging and browser caching rules.
 * Version:           1.0.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            WPPoland
 * Author URI:        https://wppoland.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rapida
 *
 * @package Rapida
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// The paid all-in-one Rapida uses the same classes, constants and drop-in. Only one of them may run.
if (function_exists('rapida_fs') || defined('RAPIDA_FS_ID') || defined('RAPIDA_VERSION')) {
    register_activation_hook(__FILE__, static function (): void {
        wp_die(esc_html__('Another copy of Rapida is active on this site. Deactivate it first, then activate this one.', 'rapida'));
    });
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Rapida is paused: another copy of Rapida is active. Deactivate one of them.', 'rapida') . '</p></div>';
        }
    });
    return;
}

const RAPIDA_VERSION = '1.0.1';
define('RAPIDA_DIR', plugin_dir_path(__FILE__));
define('RAPIDA_URL', plugin_dir_url(__FILE__));

require_once __DIR__ . '/autoload.php';

register_activation_hook(__FILE__, [Rapida\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Rapida\Plugin::class, 'deactivate']);

add_action('plugins_loaded', [Rapida\Plugin::class, 'boot'], 5);
