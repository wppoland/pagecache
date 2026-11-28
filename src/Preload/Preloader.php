<?php
/**
 * Warms the cache: the whole site after a full purge, a lifespan expiry or on a schedule, single
 * URLs after a content purge. One queue in an option, worked off by one tick a minute at the speed
 * set on the Preload tab, paused while the server is busy. Uses Action Scheduler when present
 * (every WooCommerce site), WP-Cron otherwise.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Preload;

use Rapida\Cache\DropIn;
use Rapida\Cache\RequestKey;
use Rapida\Contract\HasHooks;
use Rapida\Settings;

defined('ABSPATH') || exit;

final class Preloader implements HasHooks
{
    private const MAX_URLS   = 5000;
    private const MAX_FAILED = 100;
    private const GROUP      = 'rapida';
    private const QUEUE      = 'rapida_preload_queue';
    private const STATE      = 'rapida_preload_state';
    private const SITEMAPS   = ['wp-sitemap.xml', 'sitemap_index.xml', 'sitemap.xml', 'sitemaps.xml'];

    /** @var array<int, string> Pages that were cached right before a full purge. */
    private static array $cached = [];

    public function registerHooks(): void
    {
        add_action('rapida_purged', [$this, 'onPurge'], 10, 2);
        add_action('rapida_before_full_purge', [self::class, 'rememberCached']);
        add_action('rapida_preload_sitemap', [$this, 'crawl']);
        add_action('rapida_preload_recrawl', [$this, 'crawl']);
        add_action('rapida_preload_batch', [$this, 'run']);
        add_action('update_option_' . Settings::OPTION, [self::class, 'reschedule']);
    }

    /** @param array<int, string> $urls */
    public function onPurge(array $urls, bool $all): void
    {
        if (! Settings::on('manual_preload')) {
            return;
        }
        if ($all) {
            self::resetState();
            self::enqueue(self::$cached);
            self::$cached = [];
            self::schedule('rapida_preload_sitemap', [], 30);
            return;
        }
        // Changed pages go first. The pagination base is a purge prefix, not a page.
        self::enqueue(array_values(array_filter($urls, static fn (string $u): bool => ! str_ends_with($u, '/page/'))), true);
    }

    /** Before a full clear: note every page that has a cached copy, so it is warmed again first. */
    public static function rememberCached(): void
    {
        $root = DropIn::cacheDir() . '/' . DropIn::host();
        if (! Settings::on('manual_preload') || ! is_dir($root)) {
            return;
        }
        $home = (array) wp_parse_url(home_url());
        $base = ($home['scheme'] ?? 'https') . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        $urls = [];
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                // Public copies only: per-user (-u) and query (-<hash>) variants cannot be rebuilt from the path.
                if (preg_match('/^index(-mobile)?(-https)?\.html$/', $file->getFilename()) !== 1) {
                    continue;
                }
                $rel = trim(substr($file->getPath(), strlen($root)), '/');
                $urls[$base . ($rel === '' ? '/' : user_trailingslashit('/' . $rel))] = true;
                if (count($urls) >= self::MAX_URLS) {
                    break;
                }
            }
        } catch (\UnexpectedValueException $e) {
            // A purge in another request removed part of the tree; what was read is enough.
        }
        self::$cached = array_keys($urls);
    }

    /** Scheduled whole-site run (the queue length crawlSitemap() returns is for the screen and WP-CLI). */
    public function crawl(): void
    {
        $this->crawlSitemap();
    }

    /** Queue the whole site: custom sitemaps, the usual sitemap names per language, or home page links. */
    public function crawlSitemap(): int
    {
        $urls = [];
        foreach (Settings::list('preload_sitemaps', 'rapida_sitemap_preload_list') as $sitemap) {
            $urls = array_merge($urls, $this->locs((string) $sitemap));
        }
        $homes = array_values(array_unique(array_merge([home_url('/')], self::languageHomes())));
        foreach ($homes as $home) {
            foreach (self::SITEMAPS as $candidate) {
                $found = $this->locs(rtrim($home, '/') . '/' . $candidate);
                if ($found !== []) {
                    $urls = array_merge($urls, $found);
                    break;
                }
            }
        }
        if ($urls === []) {
            $urls = $this->links(home_url('/'));
        }
        if ((array) get_option(self::QUEUE, []) === []) {
            self::resetState();
        }
        return self::enqueue(array_merge($homes, $urls));
    }

    /**
     * One tick: warm up to "pages per minute" URLs from the queue, then come back in a minute.
     *
     * @param mixed $legacy URLs of a batch scheduled before the queue existed; '' from an argless tick.
     */
    public function run($legacy = []): void
    {
        if (is_array($legacy) && $legacy !== []) {
            self::enqueue($legacy);
            return;
        }
        $queue = (array) get_option(self::QUEUE, []);
        if ($queue === []) {
            return;
        }
        if (self::busy()) {
            update_option(self::STATE, ['busy' => time()] + self::state(), false);
            self::next();
            return;
        }
        $agents = self::agents();
        // Pages per minute counts requests: the phone copy is a second request per URL.
        $batch  = array_splice($queue, 0, max(1, intdiv(max(1, (int) Settings::get('preload_speed')), count($agents))));
        update_option(self::QUEUE, $queue, false);
        // Scheduled before the fetches, so a tick cut off by a time limit does not end the run.
        self::next();

        // URLs the cache never stores (cart, checkout, account, own rules) are not worth a request.
        $exclude = array_merge(Settings::list('preload_excluded_uri', 'rapida_preload_exclude_urls'), array_map('strval', (array) (DropIn::config()['reject_uri'] ?? [])));
        $start   = microtime(true);
        $done    = 0;
        $failed  = [];
        foreach ($batch as $i => $url) {
            // Cron and cheap hosting cut long requests: hand what is left to the next tick.
            if (microtime(true) - $start > 25) {
                update_option(self::QUEUE, array_merge(array_slice($batch, $i), (array) get_option(self::QUEUE, [])), false);
                break;
            }
            $url  = (string) $url;
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            if (wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST) || $this->excluded($path, $exclude)) {
                continue;
            }
            $code = self::fetch($url, $agents);
            if ($code === 200 && glob(RequestKey::dir(DropIn::cacheDir(), DropIn::host(), $path === '' ? '/' : $path) . 'index*.html') !== []) {
                $done++;
            } else {
                $failed[$url] = $code;
            }
        }
        $state           = self::state();
        $state['done']  += $done;
        $state['failed'] = array_slice(array_merge(array_diff_key($state['failed'], $failed), $failed), -self::MAX_FAILED, null, true);
        $state['last']   = time();
        $state['busy']   = 0;
        update_option(self::STATE, $state, false);
        if ((array) get_option(self::QUEUE, []) !== []) {
            self::next();
        }
    }

    /**
     * Add URLs to the queue (deduplicated, capped) and start the worker. Returns the queue length.
     *
     * @param array<int, string> $urls
     */
    public static function enqueue(array $urls, bool $first = false): int
    {
        $queue = (array) get_option(self::QUEUE, []);
        if ($urls === []) {
            return count($queue);
        }
        $urls  = array_map('strval', $urls);
        $queue = array_slice(array_values(array_unique($first ? array_merge($urls, $queue) : array_merge($queue, $urls))), 0, self::MAX_URLS);
        update_option(self::QUEUE, $queue, false);
        self::next(5);
        return count($queue);
    }

    /** @return array{queued: int, done: int, failed: array<string, int>, last: int, busy: int} */
    public static function status(): array
    {
        return ['queued' => count((array) get_option(self::QUEUE, []))] + self::state();
    }

    /** Empty the queue and cancel the pending ticks. The scheduled recrawl stays. */
    public static function stop(): void
    {
        delete_option(self::QUEUE);
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('rapida_preload_batch', [], self::GROUP);
            as_unschedule_all_actions('rapida_preload_sitemap', [], self::GROUP);
        }
        // Not wp_clear_scheduled_hook: it keeps events whose args differ (batches from older versions).
        wp_unschedule_hook('rapida_preload_batch');
        wp_unschedule_hook('rapida_preload_sitemap');
    }

    /** Deactivation: everything, including the recrawl and the counters. */
    public static function unschedule(): void
    {
        self::stop();
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], self::GROUP);
        }
        wp_unschedule_hook('rapida_preload_recrawl');
        delete_option(self::STATE);
    }

    /** Daily or weekly recrawl from the Preload tab. Runs on every settings save and on activation. */
    public static function reschedule(): void
    {
        wp_unschedule_hook('rapida_preload_recrawl');
        $every = (string) Settings::get('preload_schedule');
        if (Settings::on('manual_preload') && in_array($every, ['daily', 'weekly'], true)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, $every, 'rapida_preload_recrawl');
        }
    }

    /** Deletes cache files older than the lifespan, then re-warms the site. Hourly cron. */
    public static function expire(): void
    {
        $lifespan = Settings::lifespan();
        $dir      = DropIn::cacheDir() . '/' . DropIn::host();
        if ($lifespan <= 0 || ! is_dir($dir)) {
            return;
        }
        $expired = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getMTime() + $lifespan < time()) {
                wp_delete_file($file->getPathname());
                $expired++;
            }
        }
        if ($expired > 0 && Settings::on('manual_preload')) {
            self::schedule('rapida_preload_sitemap', [], 30);
        }
    }


    /** @return array{done: int, failed: array<string, int>, last: int, busy: int} busy: when a tick last waited for the server. */
    private static function state(): array
    {
        $state = (array) get_option(self::STATE, []);
        return ['done' => (int) ($state['done'] ?? 0), 'failed' => (array) ($state['failed'] ?? []), 'last' => (int) ($state['last'] ?? 0), 'busy' => (int) ($state['busy'] ?? 0)];
    }

    /** A whole-site run starts: counters and the not-cached list start again. */
    private static function resetState(): void
    {
        update_option(self::STATE, ['done' => 0, 'failed' => [], 'last' => 0, 'busy' => 0], false);
    }

    /** @return array<int, string> */
    private static function agents(): array
    {
        $agents = ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Rapida/preload'];
        if (Settings::on('cache_mobile') && Settings::on('do_caching_mobile_files')) {
            $agents[] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148 Rapida/preload';
        }
        return $agents;
    }

    /**
     * Status code of the desktop request (or the first that is not 200), 0 when nothing answered.
     *
     * @param array<int, string> $agents
     */
    private static function fetch(string $url, array $agents): int
    {
        $code = 0;
        foreach ($agents as $agent) {
            $response = wp_remote_get($url, ['timeout' => 20, 'user-agent' => $agent, 'sslverify' => ! str_ends_with((string) wp_parse_url($url, PHP_URL_HOST), '.test'), 'redirection' => 0]);
            $code     = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            if ($code !== 200) {
                break;
            }
        }
        return $code;
    }

    /** True while the one-minute load is above the number of CPU cores (2 when unknown). */
    private static function busy(): bool
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        if (! is_array($load) || ! isset($load[0])) {
            return false;
        }
        $cores = (int) preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo'));
        return (float) $load[0] > ($cores > 0 ? $cores : 2);
    }

    /** @return array<int, string> Home URLs of the other languages (WPML, Polylang) on this host. */
    private static function languageHomes(): array
    {
        $homes = function_exists('pll_languages_list') && function_exists('pll_home_url')
            ? array_map(static fn ($lang): string => (string) pll_home_url((string) $lang), (array) pll_languages_list())
            : array_column((array) apply_filters('wpml_active_languages', null), 'url'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter, read only.
        $host  = wp_parse_url(home_url(), PHP_URL_HOST);
        return array_values(array_filter(array_map('strval', $homes), static fn (string $u): bool => wp_parse_url($u, PHP_URL_HOST) === $host));
    }

    /** @return array<int, string> Same-host links of a page, without query or fragment: the fallback when there is no sitemap. */
    private function links(string $page): array
    {
        $response = wp_remote_get($page, ['timeout' => 20, 'sslverify' => ! str_ends_with((string) wp_parse_url($page, PHP_URL_HOST), '.test')]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return [];
        }
        preg_match_all('#<a\s[^>]*href=["\']([^"\'\#?]+)#i', wp_remote_retrieve_body($response), $m);
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $urls = [];
        foreach ($m[1] as $href) {
            $href = html_entity_decode(trim($href));
            $href = str_starts_with($href, '/') && ! str_starts_with($href, '//') ? home_url($href) : $href;
            if (wp_parse_url($href, PHP_URL_HOST) === $host && preg_match('#/wp-(admin|login|json)|\.(jpe?g|png|gif|webp|avif|svg|pdf|zip|xml)$#i', $href) !== 1) {
                $urls[$href] = true;
            }
        }
        return array_slice(array_keys($urls), 0, 500);
    }

    /** @param array<int, string> $patterns */
    private function excluded(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (@preg_match('#' . str_replace('#', '\#', $pattern) . '#i', $path) !== 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, string> URLs from a sitemap or sitemap index, followed one level deep. */
    private function locs(string $sitemap, int $depth = 0): array
    {
        $response = wp_remote_get($sitemap, ['timeout' => 20, 'sslverify' => ! str_ends_with((string) wp_parse_url($sitemap, PHP_URL_HOST), '.test')]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return [];
        }
        $body = wp_remote_retrieve_body($response);
        if (preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*</loc>#i', $body, $m) < 1) {
            return [];
        }
        $locs = array_map(static fn (string $u): string => html_entity_decode(trim($u)), $m[1]);
        if (stripos($body, '<sitemapindex') === false || $depth > 1) {
            return $locs;
        }
        $urls = [];
        foreach ($locs as $child) {
            // Image and video sitemaps list media files, not pages.
            if (preg_match('/image|video|attachment|author/i', $child) === 1) {
                continue;
            }
            $urls = array_merge($urls, $this->locs($child, $depth + 1));
            if (count($urls) >= self::MAX_URLS) {
                break;
            }
        }
        return $urls;
    }

    /** One tick a minute: a purge may already have queued the next one. */
    private static function next(int $delay = 60): void
    {
        // Pending only: the running tick itself must not count.
        $pending = function_exists('as_get_scheduled_actions')
            ? as_get_scheduled_actions(['hook' => 'rapida_preload_batch', 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1], 'ids') !== []
            : wp_next_scheduled('rapida_preload_batch') !== false;
        if (! $pending) {
            self::schedule('rapida_preload_batch', [], $delay);
        }
    }

    /** @param array<int, mixed> $args */
    public static function schedule(string $hook, array $args, int $delay): void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, $hook, $args, self::GROUP);
            return;
        }
        wp_schedule_single_event(time() + $delay, $hook, $args);
    }
}
