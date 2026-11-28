<?php
/**
 * Removes what Rapida added: its drop-in, its WP_CACHE line, its .htaccess block, the cache and
 * config folders, its options and its scheduled events. Settings and the cache are shared with
 * Rapida PRO and the paid edition, so they stay while one of those is still installed.
 *
 * @package Rapida
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once ABSPATH . 'wp-admin/includes/plugin.php';
// A bulk delete runs every uninstall in one request; the cached list may still show deleted plugins.
wp_cache_delete('plugins', 'plugins');
foreach (get_plugins() as $rapida_file => $rapida_data) {
    if ($rapida_file !== WP_UNINSTALL_PLUGIN && in_array($rapida_data['TextDomain'] ?? '', ['rapida', 'rapida-pro'], true)) {
        return;
    }
}

if (! defined('RAPIDA_DIR')) {
    define('RAPIDA_DIR', __DIR__ . '/');
}
require_once __DIR__ . '/autoload.php';

// Deactivation did this already; repeated in case the plugin was deleted without it (files removed by hand).
Rapida\Plugin::deactivate();

foreach (['rapida_settings', 'rapida_cache_secret', 'rapida_cache_host', 'rapida_preload_queue', 'rapida_preload_state'] as $rapida_option) {
    delete_option($rapida_option);
}
delete_transient('rapida_install_error');
