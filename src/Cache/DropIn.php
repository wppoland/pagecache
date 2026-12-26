<?php
/**
 * Owns wp-content/advanced-cache.php, the WP_CACHE constant and the per-site JSON config the
 * drop-in reads. Never touches a drop-in or a WP_CACHE line that is not ours.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Cache;

use Rapida\Settings;

defined('ABSPATH') || exit;

final class DropIn
{
    private const MARKER     = 'RAPIDA_DROPIN';
    private const CONFIG_TAG = "define( 'WP_CACHE', true ); // Added by Rapida";

    /** wp-content/cache/rapida: holds only the random per-install folder below and the access guards. */
    public static function baseDir(): string
    {
        return WP_CONTENT_DIR . '/cache/rapida';
    }

    /**
     * Cached pages and config live under a random folder name, so no file of ours sits at a
     * guessable URL even where the deny rule is not read (nginx). The drop-in finds it with glob().
     */
    public static function cacheDir(): string
    {
        $token = (string) get_option('rapida_cache_token', '');
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            // A folder left by an earlier token would leave the drop-in two candidates: start clean.
            \Rapida\Plugin::removeDir(self::baseDir());
            $token = bin2hex(random_bytes(16));
            update_option('rapida_cache_token', $token, true);
        }
        return self::baseDir() . '/' . $token;
    }

    /** Folder of the per-site config files; "_config" can never be a cached host name. */
    public static function configDir(): string
    {
        return self::cacheDir() . '/_config';
    }

    /**
     * Config name for this site: the host, then each segment of the home path joined with "~",
     * so a WordPress in a subdirectory (/blog) has its own next to one at the root of the same host.
     */
    public static function siteKey(string $home = ''): string
    {
        $url   = (array) wp_parse_url($home !== '' ? $home : home_url('/'));
        $host  = (string) RequestKey::host(($url['host'] ?? '') . (isset($url['port']) ? ':' . $url['port'] : ''));
        $path  = trim((string) ($url['path'] ?? ''), '/');
        return implode('~', array_merge([$host], $path === '' ? [] : explode('/', $path)));
    }

    public static function host(): string
    {
        $url  = (array) wp_parse_url(home_url());
        $host = ($url['host'] ?? '') . (isset($url['port']) ? ':' . $url['port'] : '');
        return (string) RequestKey::host($host);
    }

    /**
     * What stands between Rapida and the page cache right now, or '' when nothing does. Reads only,
     * so a recorded install error can be re-checked without writing anything.
     */
    public static function blocker(): string
    {
        if (defined('WP_ROCKET_VERSION')) {
            return __('Another page cache plugin is active. Deactivate it before Rapida can run the page cache.', 'rapida');
        }
        $target = WP_CONTENT_DIR . '/advanced-cache.php';
        if (is_file($target) && ! self::isOurs($target) && ! self::isLeftover($target)) {
            return __('wp-content/advanced-cache.php belongs to another plugin. Remove that plugin first.', 'rapida');
        }
        return '';
    }

    /** Install or refresh everything the drop-in needs. Returns an error message or ''. */
    public static function install(): string
    {
        if (defined('WP_ROCKET_VERSION')) {
            return self::blocker();
        }
        self::writeConfig();

        $target  = WP_CONTENT_DIR . '/advanced-cache.php';
        $blocker = self::blocker();
        if ($blocker !== '') {
            return $blocker;
        }
        if (! self::isOurs($target) || md5_file($target) !== md5_file(RAPIDA_DIR . 'inc/advanced-cache.php')) {
            if (! @copy(RAPIDA_DIR . 'inc/advanced-cache.php', $target)) { // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- writes wp-content/advanced-cache.php, not the plugin folder.
                return __('Could not write wp-content/advanced-cache.php.', 'rapida');
            }
        }
        return self::enableWpCache();
    }

    public static function uninstall(): void
    {
        $target = WP_CONTENT_DIR . '/advanced-cache.php';
        if (is_file($target) && self::isOurs($target)) {
            wp_delete_file($target);
        }
        $config = self::wpConfigPath();
        if ($config !== null && is_writable($config)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
            $contents = (string) file_get_contents($config);
            $cleaned  = str_replace(self::CONFIG_TAG . "\n", '', $contents);
            if ($cleaned !== $contents) {
                file_put_contents($config, $cleaned, LOCK_EX);
            }
        }
        wp_delete_file(self::configFile());
    }

    public static function configFile(): string
    {
        return self::configDir() . '/' . self::siteKey() . '.json';
    }

    /** Writes the config the drop-in reads. Called on install and every settings save. */
    public static function writeConfig(): void
    {
        $rejectUri = Settings::list('cache_reject_uri', 'rapida_cache_reject_uri');
        // WooCommerce pages are personal: never serve them from a file even if one is left over.
        if (function_exists('wc_get_page_id')) {
            foreach (['cart', 'checkout', 'myaccount'] as $page) {
                $id = wc_get_page_id($page);
                if ($id > 0) {
                    $path = (string) wp_parse_url((string) get_permalink($id), PHP_URL_PATH);
                    if ($path !== '' && $path !== '/') {
                        $rejectUri[] = preg_quote(rtrim($path, '/'), '#') . '(/|$)';
                    }
                }
            }
        }

        $cfg = [
            'host'             => self::host(),
            'cache_dir'        => self::cacheDir(),
            'request_key_file' => RAPIDA_DIR . 'src/Cache/RequestKey.php',
            'mobile'           => Settings::on('cache_mobile') && Settings::on('do_caching_mobile_files'),
            'lifespan'         => Settings::lifespan(),
            'reject_uri'       => array_values(array_unique($rejectUri)),
            // shortcut: a renamed login cookie is not matched here, but Writer never stores a page for a
            // logged-in visitor; add the name under rejected cookies if a site renames it.
            'reject_cookies'   => Settings::list('cache_reject_cookies', 'rapida_cache_reject_cookies'),
            'reject_ua'        => Settings::list('cache_reject_ua', 'rapida_cache_reject_ua'),
            'cache_query'      => Settings::list('cache_query_strings', 'rapida_cache_query_strings'),
            'ignored_query'    => self::ignoredQuery(),
            'dynamic_cookies'  => self::cookieNames(Settings::list('cache_dynamic_cookies', 'rapida_cache_dynamic_cookies')),
            'mandatory_cookies' => self::cookieNames(Settings::list('cache_mandatory_cookies', 'rapida_cache_mandatory_cookies')),
            'search'           => Settings::on('cache_search'),
            // Only a site that says so has its X-Forwarded-Proto believed (filter rapida_trust_forwarded_proto).
            'trust_proxy'      => (bool) apply_filters('rapida_trust_forwarded_proto', false),
        ];

        // Cache and config files are read by PHP only; block direct web access (Apache) and listings.
        if (wp_mkdir_p(self::configDir()) && ! is_file(self::baseDir() . '/.htaccess')) {
            file_put_contents(self::baseDir() . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        foreach ([self::baseDir(), self::cacheDir(), self::configDir()] as $dir) {
            if (! is_file($dir . '/index.php')) {
                file_put_contents($dir . '/index.php', "<?php\n// Silence.\n");
            }
        }
        $tmp = self::configFile() . '.' . bin2hex(random_bytes(8)) . '.tmp';
        file_put_contents($tmp, (string) wp_json_encode($cfg), LOCK_EX);
        rename($tmp, self::configFile()); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.

        // A plugin update replaces the plugin files but not the copied drop-in: refresh our copy here.
        $target = WP_CONTENT_DIR . '/advanced-cache.php';
        if (self::isOurs($target) && md5_file($target) !== md5_file(RAPIDA_DIR . 'inc/advanced-cache.php')) {
            @copy(RAPIDA_DIR . 'inc/advanced-cache.php', $target); // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- writes wp-content/advanced-cache.php, not the plugin folder.
        }
    }

    /**
     * The site moved to another domain: drop the old host's config and pages (the old domain may
     * still reach this install and would get stale copies), then rebuild for the new host.
     */
    public static function syncHost(): void
    {
        // The stored home, not home_url(): multilingual domain modes filter that per request.
        $key = self::siteKey((string) get_option('home'));
        $old = (string) get_option('rapida_cache_host', '');
        if ($key === '' || str_starts_with($key, '~') || $old === $key) {
            return;
        }
        update_option('rapida_cache_host', $key, true);
        // Only this site's own config and pages: other sites on the old host keep theirs.
        if (preg_match('/^[a-z0-9.-]+(_\d{1,5})?(~[A-Za-z0-9_-][A-Za-z0-9._-]*)*$/', $old) === 1 && ! str_contains($old, '..')) {
            wp_delete_file(self::configDir() . '/' . $old . '.json');
            Purger::deleteTree(self::cacheDir() . '/' . str_replace('~', '/', $old));
        }
        Purger::all();
    }

    /**
     * Tracking parameters left out of the cache key: ours, adjusted by rapida_ignored_query.
     *
     * @return array<int, string>
     */
    private static function ignoredQuery(): array
    {
        /**
         * Query parameters that never change a page (tracking). Names, not patterns.
         *
         * @param array<int, string> $params
         */
        $params = (array) apply_filters('rapida_ignored_query', RequestKey::IGNORED_QUERY);
        return array_values(array_filter(array_map('strval', $params), static fn (string $v): bool => $v !== ''));
    }

    /**
     * Cookie names as PHP sees them in $_COOKIE (dots and spaces become "_"); anything else is dropped.
     *
     * @param array<int, mixed> $names
     * @return array<int, string>
     */
    private static function cookieNames(array $names): array
    {
        $names = array_map(static fn ($n): string => str_replace(['.', ' '], '_', trim((string) $n)), array_filter($names, 'is_string'));
        return array_values(array_unique(array_filter($names, static fn (string $n): bool => preg_match('/^[A-Za-z0-9_-]{1,100}$/', $n) === 1)));
    }



    /** @return array<string, mixed> */
    public static function config(): array
    {
        $cfg = is_file(self::configFile()) ? json_decode((string) file_get_contents(self::configFile()), true) : null;
        return is_array($cfg) ? $cfg : [];
    }

    /** A deactivated cache plugin leaves an empty file (or, in older versions, its own drop-in). */
    private static function isLeftover(string $file): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, 600);
        return trim($head) === '' || str_contains($head, 'WP Rocket');
    }

    private static function isOurs(string $file): bool
    {
        return is_file($file) && str_contains((string) file_get_contents($file, false, null, 0, 400), self::MARKER);
    }

    private static function enableWpCache(): string
    {
        if (defined('WP_CACHE') && WP_CACHE) {
            return '';
        }
        $config = self::wpConfigPath();
        if ($config === null || ! is_writable($config)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
            return __("Add define( 'WP_CACHE', true ); to wp-config.php to turn the page cache on.", 'rapida');
        }
        $contents = (string) file_get_contents($config);
        // The previous cache plugin writes WP_CACHE false with its own comment when deactivated: take that line over.
        $rocketLine = '/^\s*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*false\s*\);\s*\/\/\s*Added by WP Rocket[^\r\n]*\r?\n?/mi';
        if (preg_match($rocketLine, $contents) === 1) {
            $contents = (string) preg_replace($rocketLine, '', $contents, 1);
        }
        if (preg_match('/define\(\s*[\'"]WP_CACHE[\'"]/', $contents) === 1) {
            return __("wp-config.php sets WP_CACHE to false. Change it to true to turn the page cache on.", 'rapida');
        }
        $contents = self::withConfigTag($contents);
        if ($contents === null) {
            return __("Add define( 'WP_CACHE', true ); to wp-config.php to turn the page cache on.", 'rapida');
        }
        file_put_contents($config, $contents, LOCK_EX);
        return '';
    }

    /**
     * wp-config.php contents with the WP_CACHE line after the opening tag, leading comments and any
     * declare() statement (PHP fatals when declare(strict_types=1) is not the first statement).
     * Null when the file does not start with an opening tag.
     */
    public static function withConfigTag(string $contents): ?string
    {
        if (preg_match('/^<\?php(?:\s+|\/\*.*?\*\/|(?:\/\/|#)[^\n]*(?:\n|$))*(?:declare\s*\([^)]*\)\s*;\s*)*/s', $contents, $head) !== 1) {
            return null;
        }
        return rtrim($head[0]) . "\n" . self::CONFIG_TAG . "\n" . substr($contents, strlen($head[0]));
    }

    private static function wpConfigPath(): ?string
    {
        if (is_file(ABSPATH . 'wp-config.php')) {
            return ABSPATH . 'wp-config.php';
        }
        $parent = dirname(ABSPATH) . '/wp-config.php';
        return is_file($parent) && ! is_file(dirname(ABSPATH) . '/wp-settings.php') ? $parent : null;
    }
}
