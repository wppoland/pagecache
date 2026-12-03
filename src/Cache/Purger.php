<?php
/**
 * Deletes cached files when content changes. URLs are collected during the request and purged
 * once on shutdown, then handed to the preloader.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Cache;

use Rapida\Contract\HasHooks;
use Rapida\Settings;

defined('ABSPATH') || exit;

final class Purger implements HasHooks
{
    /** @var array<string, bool> url => purge the whole subtree */
    private static array $queue = [];

    private static bool $all = false;

    /** @var array<int, bool> post id => also its related pages (false: its own page only); expanded once, at flush */
    private static array $posts = [];

    /** @var array<int, bool> products inside a stock write: until their status flips, only their own page changes */
    private static array $stockOnly = [];

    /** @var array<int, string> "Also clear these URLs" entries with a wildcard, matched against cached paths */
    private static array $patterns = [];

    /** @var array<int, array{0: \WP_Post, 1: array<int, string>}> posts cleared with related pages, for the after action */
    private static array $cleaned = [];

    /** Set while the plugin is being deactivated: nothing may be written back afterwards. */
    private static bool $stopped = false;

    /** Options printed on most pages (titles, dates, front page, widgets, store notice): a change empties the cache. */
    private const OPTIONS = ['show_on_front', 'page_on_front', 'page_for_posts', 'blogname', 'blogdescription', 'date_format',
        'time_format', 'timezone_string', 'gmt_offset', 'WPLANG', 'show_avatars', 'posts_per_page', 'sidebars_widgets',
        'permalink_structure', 'category_base', 'tag_base', 'woocommerce_permalinks', 'woocommerce_coming_soon', 'woocommerce_store_pages_only'];

    public function registerHooks(): void
    {
        add_action('wp_after_insert_post', [$this, 'onInsert'], 10, 4);
        add_action('before_delete_post', [$this, 'onDelete']);
        add_action('clean_post_cache', [self::class, 'onCleanCache']);
        add_action('wp_update_comment_count', [self::class, 'post']);
        add_action('set_object_terms', [$this, 'onTerms'], 10, 6);
        add_action('edited_term', [self::class, 'onTerm'], 10, 3);
        add_action('pre_delete_term', [self::class, 'onTermDelete'], 10, 2);
        add_action('updated_option', [self::class, 'onOption']);
        add_action('added_option', [self::class, 'onOption']);

        // WooCommerce: stock and price change without a post save (orders, imports, scheduled sales).
        add_action('woocommerce_product_before_set_stock', [self::class, 'onStockStart']);
        add_action('woocommerce_variation_before_set_stock', [self::class, 'onStockStart']);
        add_action('woocommerce_product_set_stock', [self::class, 'onStock']);
        add_action('woocommerce_variation_set_stock', [self::class, 'onStock']);
        add_action('woocommerce_product_set_stock_status', [self::class, 'onStockStatus']);
        add_action('woocommerce_variation_set_stock_status', [self::class, 'onStockStatus']);
        add_action('woocommerce_update_product', [self::class, 'onProductId']);
        add_action('woocommerce_update_product_variation', [self::class, 'onProductId']);

        foreach (['switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'upgrader_process_complete',
            'activated_plugin', 'deactivated_plugin', 'rapida_purge_cache'] as $hook) {
            add_action($hook, [self::class, 'all']);
        }

        add_action('update_option_' . Settings::OPTION, [self::class, 'onSettings'], 10, 2);
        add_action('shutdown', [$this, 'flush']);
    }

    /**
     * Preload settings never change a page's HTML, so they do not empty the cache.
     *
     * @param mixed $old
     * @param mixed $new
     */
    public static function onSettings($old, $new): void
    {
        $quiet   = '/^preload_/';
        $changed = array_keys(array_diff_assoc(array_map('serialize', (array) $new), array_map('serialize', (array) $old)) + array_diff_key((array) $old, (array) $new));
        foreach ($changed as $key) {
            if (preg_match($quiet, (string) $key) !== 1) {
                self::all();
                return;
            }
        }
    }

    public static function onOption(string $option): void
    {
        // Every widget, classic or block, lives in a widget_* option.
        if (str_starts_with($option, 'widget_') || in_array($option, self::OPTIONS, true)) {
            self::all();
        }
    }

    public static function all(): void
    {
        self::$all = true;
    }

    public static function url(string $url, bool $tree = false): void
    {
        self::$queue[$url] = (self::$queue[$url] ?? false) || $tree;
    }

    /** Clears a published post at the end of the request, with its related pages unless $related is false. */
    public static function post(int $postId, bool $related = true): void
    {
        self::$posts[$postId] = (self::$posts[$postId] ?? false) || ($related && ! isset(self::$stockOnly[$postId]));
    }

    /** Covers insert, update, publish, unpublish, trash and restore, after terms and meta are saved. */
    public function onInsert(int $postId, \WP_Post $post, bool $update = false, ?\WP_Post $before = null): void
    {
        // The address it was published under is gone or moved (unpublished, new slug, new parent).
        if ($before instanceof \WP_Post && $before->post_status === 'publish'
            && ($post->post_status !== 'publish' || get_permalink($before) !== get_permalink($post))) {
            $this->related($before);
        }
        if ($post->post_status === 'publish') {
            self::post($postId);
        }
    }

    public function onDelete(int $postId): void
    {
        $post = get_post($postId);
        if ($post instanceof \WP_Post && $post->post_status === 'publish') {
            $this->related($post);
        }
    }

    /** Bulk tools and direct row writes end here; also every regular save, so the post's own page only. */
    public static function onCleanCache(int $postId): void
    {
        if (! (defined('WP_IMPORTING') && WP_IMPORTING)) {
            self::post($postId, false);
        }
    }

    /**
     * @param mixed                  $terms
     * @param array<int, int|string> $ttIds
     * @param array<int, int|string> $oldTtIds
     */
    public function onTerms(int $objectId, $terms, array $ttIds, string $taxonomy, bool $append, array $oldTtIds): void
    {
        $removed = $append ? [] : array_diff($oldTtIds, $ttIds);
        if ($removed === [] && array_diff($ttIds, $oldTtIds) === []) {
            return;
        }
        $post = get_post($objectId);
        if (! $post instanceof \WP_Post || $post->post_status !== 'publish') {
            return;
        }
        self::post($objectId);
        $tax = get_taxonomy($taxonomy);
        if (! $tax || ! $tax->public) {
            return;
        }
        // The post is no longer listed on the terms it lost; their pages are not found from its current terms.
        foreach ($removed as $ttId) {
            $term = get_term_by('term_taxonomy_id', (int) $ttId, $taxonomy);
            if ($term instanceof \WP_Term) {
                foreach (self::termLinks($term, $taxonomy) as $link) {
                    self::url($link, true);
                }
            }
        }
    }

    /** @param \WC_Product $product */
    public static function onStockStart($product): void
    {
        if (is_object($product) && method_exists($product, 'get_id')) {
            self::$stockOnly[(int) $product->get_id()] = true;
        }
    }

    /** @param \WC_Product $product */
    public static function onStock($product): void
    {
        if (is_object($product) && method_exists($product, 'get_id')) {
            $id = (int) $product->get_id();
            unset(self::$stockOnly[$id]);
            self::product($id, false);
        }
    }

    /** In or out of stock: shop and category pages change too. */
    public static function onStockStatus(int $id): void
    {
        unset(self::$stockOnly[$id]);
        self::product($id, true);
    }

    public static function onProductId(int $id): void
    {
        self::product($id, ! isset(self::$stockOnly[$id]));
    }

    /** A variation is shown on its parent's page. */
    private static function product(int $id, bool $related): void
    {
        $parent = (int) wp_get_post_parent_id($id);
        self::post($parent > 0 ? $parent : $id, $related);
    }

    /** A public term's name shows in menus, breadcrumbs and on every post that has it. */
    public static function onTerm(int $termId, int $ttId, string $taxonomy): void
    {
        $tax = get_taxonomy($taxonomy);
        if ($tax && $tax->public) {
            self::all();
        }
    }

    public static function onTermDelete(int $termId, string $taxonomy): void
    {
        self::onTerm($termId, 0, $taxonomy);
    }

    private static function viewable(\WP_Post $post): bool
    {
        $type = get_post_type_object($post->post_type);
        return $type && $type->public && ! in_array($post->post_type, ['revision', 'nav_menu_item', 'attachment'], true);
    }

    /** @return array<int, string> The term's archive and its parents' (they list their children's posts too). */
    private static function termLinks(\WP_Term $term, string $taxonomy): array
    {
        $ids = array_merge([$term->term_id], get_ancestors($term->term_id, $taxonomy, 'taxonomy'));
        return array_filter(array_map(static fn ($id) => get_term_link((int) $id, $taxonomy), $ids), 'is_string');
    }

    /** The post's page and every page that lists or links it. */
    private function related(\WP_Post $post): void
    {
        if (! self::viewable($post)) {
            return;
        }
        $tree  = [get_permalink($post), home_url('/page/'), get_post_type_archive_link($post->post_type), get_author_posts_url((int) $post->post_author)];
        // Pages that share a path prefix with others: clear the page itself, not what sits below it.
        $exact = [home_url('/')];
        if ((int) get_option('page_for_posts') > 0 && $post->post_type === 'post') {
            $tree[] = get_permalink((int) get_option('page_for_posts'));
        }
        if ($post->post_type === 'post') {
            [$y, $m, $d] = explode('-', substr($post->post_date, 0, 10)) + ['', '', ''];
            foreach ([get_year_link((int) $y), get_month_link((int) $y, (int) $m), get_day_link((int) $y, (int) $m, (int) $d)] as $date) {
                $exact[] = $date;
                $tree[]  = rtrim($date, '/') . '/page/';
            }
        }
        $type = get_post_type_object($post->post_type);
        if ($type->hierarchical) {
            foreach (get_post_ancestors($post) as $ancestor) {
                $exact[] = get_permalink((int) $ancestor);
            }
        } else {
            // Previous and next post links read the global post.
            $global          = $GLOBALS['post'] ?? null;
            $GLOBALS['post'] = $post;
            foreach ([true, false] as $previous) {
                $adjacent = get_adjacent_post(false, '', $previous);
                if ($adjacent instanceof \WP_Post) {
                    $tree[] = get_permalink($adjacent);
                }
            }
            $GLOBALS['post'] = $global;
        }
        foreach (get_object_taxonomies($post->post_type, 'objects') as $taxonomy) {
            if ($taxonomy->public) {
                foreach ((array) wp_get_post_terms($post->ID, $taxonomy->name) as $term) {
                    if ($term instanceof \WP_Term) {
                        $tree = array_merge($tree, self::termLinks($term, $taxonomy->name));
                    }
                }
            }
        }
        foreach (Settings::list('cache_purge_pages') as $page) {
            if (strpbrk($page, '*()[]+|\\') !== false) {
                self::$patterns[$page] = $page;
            } else {
                $tree[] = home_url('/' . ltrim($page, '/'));
            }
        }

        $exact = array_filter($exact, 'is_string');
        $urls  = array_values(array_unique(array_filter(array_merge($exact, $tree), static fn ($u): bool => is_string($u) && $u !== '')));

        /**
         * URLs cleared when a post changes. Added URLs are cleared with everything below them.
         *
         * @param array<int, string> $urls
         * @param \WP_Post           $post
         */
        $urls = array_values(array_filter(array_map('strval', (array) apply_filters('rapida_post_purge_urls', $urls, $post))));
        do_action('rapida_before_clean_post', $post, $urls);
        foreach ($urls as $url) {
            self::url($url, ! in_array($url, $exact, true));
        }
        self::$cleaned[] = [$post, $urls];
    }

    public static function stop(): void
    {
        self::$stopped = true;
        self::$queue   = [];
        self::$posts   = [];
        self::$all     = false;
        self::$cleaned = self::$patterns = [];
    }

    public function flush(): void
    {
        if (self::$stopped) {
            return;
        }
        // Posts are expanded once here, with their final terms and status, however often they were queued.
        foreach (self::$all ? [] : self::$posts as $id => $related) {
            $post = get_post($id);
            if (! $post instanceof \WP_Post || $post->post_status !== 'publish') {
                continue;
            }
            if ($related) {
                $this->related($post);
            } elseif (self::viewable($post) && is_string($link = get_permalink($post))) {
                self::url($link, true);
            }
        }
        self::$posts = [];
        if (! self::$all && self::$queue === []) {
            self::$cleaned = self::$patterns = [];
            return;
        }
        $urls = self::$all ? [] : array_keys(self::$queue);
        if (self::$all) {
            /** Before the whole cache is deleted; the preloader notes which pages were cached. */
            do_action('rapida_before_full_purge');
            self::deleteTree(DropIn::cacheDir() . '/' . str_replace('~', '/', DropIn::siteKey()));
            DropIn::writeConfig();
        } else {
            foreach (self::$queue as $url => $tree) {
                self::purgePath((string) wp_parse_url($url, PHP_URL_PATH), $tree);
            }
            array_map([self::class, 'purgePattern'], self::$patterns);
        }
        self::touchMarker();
        self::$queue = self::$patterns = [];
        $wasAll      = self::$all;
        self::$all   = false;

        foreach (self::$cleaned as [$post, $postUrls]) {
            do_action('rapida_after_clean_post', $post, $postUrls);
        }
        self::$cleaned = [];

        /**
         * After a purge. Empty $urls with $all true means the whole site.
         *
         * @param array<int, string> $urls
         * @param bool               $all
         */
        do_action('rapida_purged', $urls, $wasAll);
        do_action($wasAll ? 'rapida_after_purge_all' : 'rapida_after_purge_urls', $urls); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- both names carry the rapida_ prefix.
    }

    /** Pages rendered by requests that started before this moment must not be stored (see Writer). */
    public static function marker(): string
    {
        return DropIn::cacheDir() . '/.purged-' . DropIn::host();
    }

    private static function touchMarker(): void
    {
        if (wp_mkdir_p(DropIn::cacheDir())) {
            touch(self::marker()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
            clearstatcache(true, self::marker());
        }
    }

    private static function purgePath(string $path, bool $tree): void
    {
        $dir = RequestKey::dir(DropIn::cacheDir(), DropIn::host(), $path === '' ? '/' : $path);
        if (! is_dir($dir) || str_contains($path, '..')) {
            return;
        }
        // Never the home page's subtree: on a site in a subfolder its path is not "/", and below it is the whole site.
        if ($tree && trim($path, '/') !== trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/')) {
            self::deleteTree($dir);
            return;
        }
        foreach ((array) glob($dir . 'index*.html') as $file) {
            wp_delete_file((string) $file);
        }
    }

    /** Deletes the cached pages whose path matches a wildcard entry such as /blog/(.*). */
    private static function purgePattern(string $pattern): void
    {
        $home    = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $pattern = '/' . ltrim($pattern, '/');
        $regex   = '#^' . preg_quote($home, '#') . str_replace('#', '\\#', $pattern) . '$#';
        // Only the folder before the first wildcard is walked.
        $literal = substr($pattern, 0, strcspn($pattern, '*()[]+|\\.?'));
        $start   = $home . substr($literal, 0, (int) strrpos($literal, '/') + 1);
        $root    = RequestKey::dir(DropIn::cacheDir(), DropIn::host(), '/');
        $base    = RequestKey::dir(DropIn::cacheDir(), DropIn::host(), $start);
        if (! is_dir($base) || str_contains($start, '..') || @preg_match($regex, '') === false) {
            return;
        }
        $dirs = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($dirs as $dir) {
            $path = '/' . substr($dir->getPathname(), strlen($root)) . '/';
            if ($dir->isDir() && (preg_match($regex, $path) === 1 || preg_match($regex, rtrim($path, '/')) === 1)) {
                foreach ((array) glob($dir->getPathname() . '/index*.html') as $file) {
                    wp_delete_file((string) $file);
                }
            }
        }
    }

    public static function deleteTree(string $dir): void
    {
        $root = realpath(DropIn::cacheDir());
        $real = realpath($dir);
        if ($root === false || $real === false || ! str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return;
        }
        try {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : wp_delete_file($item->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
            }
        } catch (\UnexpectedValueException $e) {
            // Another purge removed part of the tree first; what is left goes with the next purge.
        }
        @rmdir($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
    }
}
