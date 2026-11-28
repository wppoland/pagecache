<?php
/**
 * Buffers anonymous front-end HTML, runs the optimisers (filter `rapida_buffer`) and stores the
 * result as a static file the drop-in can serve.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Cache;

use Rapida\Contract\HasHooks;
use Rapida\Settings;

defined('ABSPATH') || exit;

final class Writer implements HasHooks
{
    /** True while the current page will be stored, so optimisers can tell a cacheable page from a one-off. */
    private static bool $storing = false;

    public static function storing(): bool
    {
        return self::$storing;
    }

    /**
     * A cookie every visitor gets alike (a bot check, not a session) does not make the page personal.
     * Shield's notbot cookie is set on every uncached page, so without this nothing would be stored.
     */
    public static function sharedCookie(string $header): bool
    {
        $name = trim((string) strstr(substr($header, (int) strpos($header, ':') + 1), '=', true));
        /**
         * Names of cookies that may be set on a page that is still stored.
         *
         * @param string[] $names
         */
        return in_array($name, (array) apply_filters('rapida_shared_cookies', ['icwp-wpsf-notbot']), true);
    }

    public function registerHooks(): void
    {
        add_action('template_redirect', [$this, 'start'], PHP_INT_MIN);
    }

    public function start(): void
    {
        if ((is_user_logged_in() && ! Settings::on('cache_logged_user')) || is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed() || is_robots()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || isset($_GET['norapida'])) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only debug switch.
            return;
        }
        ob_start([$this, 'process']);
    }

    public function process(string $html): string
    {
        if (! self::isHtml($html)) {
            return $html;
        }

        $file          = $this->cacheFile();
        self::$storing = $file !== null;

        /**
         * Optimisers rewrite the page here (minify, defer, delay, lazyload, used CSS).
         *
         * @param string $html Full page HTML.
         */
        $html = (string) apply_filters('rapida_buffer', $html);

        if ($file !== null) {
            $this->store($file, $html . "\n<!-- Cached by Rapida " . gmdate('Y-m-d H:i:s') . ' UTC -->');
        }
        return $html;
    }

    /** Where this response may be stored, or null when it must not be (the reason goes to X-Rapida-Cache). */
    private function cacheFile(): ?string
    {
        $path   = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared, never printed.
        $skip   = array_search(true, [
            'status'         => http_response_code() !== 200,
            'not-found'      => is_404(),
            'search'         => is_search() && ! (Settings::on('cache_search') && $path === '/'),
            'preview'        => is_preview() || is_trackback(),
            'password'       => is_singular() && post_password_required(),
            'donotcachepage' => defined('DONOTCACHEPAGE') && DONOTCACHEPAGE,
            'woocommerce'    => function_exists('is_woocommerce') && (is_cart() || is_checkout() || is_account_page()),
            /**
             * Whether this page may be stored in the page cache.
             *
             * @param bool $store
             */
            'filter'         => ! apply_filters('rapida_cache_page', true),
        ], true);
        if ($skip !== false) {
            return self::bypass($skip);
        }
        // WordPress marks every logged-in page private; with the per-session cache that is the point.
        $private = is_user_logged_in() && Settings::on('cache_logged_user');
        foreach (headers_list() as $header) {
            $name  = strtolower((string) strstr($header, ':', true));
            $value = strtolower($header);
            if (($name === 'set-cookie' && ! self::sharedCookie($header)) || ($name === 'content-type' && ! str_contains($value, 'text/html'))
                || (! $private && $name === 'cache-control' && (str_contains($value, 'no-store') || str_contains($value, 'private')))) {
                return self::bypass($name);
            }
        }
        // A page shown on a URL outside its own permalink tree would never be purged with it.
        $canonical = is_singular() ? get_permalink(get_queried_object_id()) : (is_category() || is_tag() || is_tax() ? get_term_link(get_queried_object()) : null);
        if (is_string($canonical) && ! RequestKey::within($path, (string) wp_parse_url($canonical, PHP_URL_PATH))) {
            return self::bypass('non-canonical');
        }
        $cfg    = DropIn::config();
        $reason = 'config';
        $file   = $cfg === [] ? null : RequestKey::cacheFile($_SERVER, $_COOKIE, $cfg, $reason); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ($file === null) {
            return self::bypass((string) $reason);
        }
        // A per-user copy only for a login WordPress accepted: a made-up cookie must not create files.
        // A logged-in page never goes to the shared copy (e.g. a custom LOGGED_IN_COOKIE the key does not see).
        if (is_user_logged_in() !== (preg_match('#/index-u[0-9a-f]{32}#', $file) === 1)) {
            return self::bypass('login');
        }
        return $file;
    }

    private function store(string $file, string $html): void
    {
        // A purge ran while this page was being built: its HTML may be stale, so do not keep it.
        clearstatcache(true, Purger::marker());
        $purged = @filemtime(Purger::marker());
        if ($purged !== false && $purged >= (int) ($_SERVER['REQUEST_TIME'] ?? time())) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cast to int.
            self::bypass('purged');
            return;
        }
        if (! wp_mkdir_p(dirname($file))) {
            return;
        }
        // shortcut: at the limit new variants are not stored until the next purge (junk values can crowd out
        // real ones on that URL); evict the oldest copy instead if a real site hits it.
        if (RequestKey::isVariant($file) && ! is_file($file)
            && count(array_filter((array) glob(dirname($file) . '/index*.html'), [RequestKey::class, 'isVariant'])) >= RequestKey::MAX_VARIANTS) {
            self::bypass('variant-limit');
            return;
        }
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (file_put_contents($tmp, RequestKey::headerLine(headers_list()) . $html, LOCK_EX) !== false) {
            rename($tmp, $file); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
        }
    }

    private static function bypass(string $reason): ?string
    {
        if (! headers_sent()) {
            header('X-Rapida-Cache: BYPASS; reason=' . $reason);
        }
        return null;
    }

    private static function isHtml(string $html): bool
    {
        return strlen($html) > 255 && stripos($html, '</html>') !== false && preg_match('/^\s*(<!--.*?-->\s*)*<(!doctype|html)/is', $html) === 1;
    }
}
