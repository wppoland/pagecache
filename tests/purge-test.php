<?php
/**
 * Run: php tests/purge-test.php
 * Fires WordPress and WooCommerce hooks in the order core fires them and checks which URLs Purger
 * clears.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida {
    final class Settings
    {
        public const OPTION = 'rapida_settings';

        public static function list(string $key): array
        {
            return $GLOBALS['T']['settings'][$key] ?? [];
        }
    }
}

namespace Rapida\Cache {
    final class DropIn
    {
        public static function cacheDir(): string
        {
            return $GLOBALS['T']['dir'];
        }

        public static function host(): string
        {
            return 'example.test';
        }

        public static function siteKey(): string
        {
            return 'example.test';
        }

        public static function writeConfig(): void
        {
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    const H = 'https://example.test';

    class WP_Post
    {
        public int $ID = 0;
        public string $post_type = 'post';
        public string $post_status = 'publish';
        public string $post_name = '';
        public int $post_parent = 0;
        public int $post_author = 7;
        public string $post_date = '2026-11-19 10:00:00';

        public function __construct(array $props = [])
        {
            foreach ($props as $k => $v) {
                $this->$k = $v;
            }
        }
    }

    class WP_Term
    {
        public function __construct(public int $term_id, public string $slug, public int $parent = 0, public int $term_taxonomy_id = 0)
        {
        }
    }

    class FakeProduct
    {
        public function __construct(private int $id)
        {
        }

        public function get_id(): int
        {
            return $this->id;
        }
    }

    $GLOBALS['hooks'] = [];
    function add_action(string $hook, $cb, int $prio = 10, int $args = 1): void
    {
        $GLOBALS['hooks'][$hook][$prio][] = [$cb, $args];
    }
    function add_filter(string $hook, $cb, int $prio = 10, int $args = 1): void
    {
        add_action($hook, $cb, $prio, $args);
    }
    function apply_filters(string $hook, $value, ...$rest)
    {
        $all = $GLOBALS['hooks'][$hook] ?? [];
        ksort($all);
        foreach ($all as $cbs) {
            foreach ($cbs as [$cb, $n]) {
                $value = $cb(...array_slice(array_merge([$value], $rest), 0, $n));
            }
        }
        return $value;
    }
    function do_action(string $hook, ...$args): void
    {
        $all = $GLOBALS['hooks'][$hook] ?? [];
        ksort($all);
        foreach ($all as $cbs) {
            foreach ($cbs as [$cb, $n]) {
                $cb(...array_slice($args, 0, $n));
            }
        }
    }

    function home_url(string $p = ''): string { return H . $p; }
    function wp_parse_url(string $u, int $c = -1) { return parse_url($u, $c); }
    function get_option(string $k, $d = false) { return $GLOBALS['T']['options'][$k] ?? $d; }
    function get_post($id = null) { return $id === null ? ($GLOBALS['post'] ?? null) : ($id instanceof WP_Post ? $id : ($GLOBALS['T']['posts'][(int) $id] ?? null)); }
    function wp_get_post_parent_id($id): int { return (int) (get_post($id)->post_parent ?? 0); }
    function get_post_ancestors($post): array
    {
        $out = [];
        for ($p = get_post($post); $p && $p->post_parent; $p = get_post($p->post_parent)) {
            $out[] = $p->post_parent;
        }
        return $out;
    }
    function get_permalink($post)
    {
        $p = get_post($post);
        if (! $p) {
            return false;
        }
        if (in_array($p->post_status, ['draft', 'pending', 'auto-draft', 'future'], true)) {
            return H . '/?p=' . $p->ID; // As core: no pretty link before publishing.
        }
        $path = $p->post_name . '/';
        for ($a = $p; $a->post_parent; $a = get_post($a->post_parent)) {
            $path = get_post($a->post_parent)->post_name . '/' . $path;
        }
        return H . '/' . ($p->post_type === 'product' ? 'product/' : '') . $path;
    }
    function get_post_type_object(string $t)
    {
        return in_array($t, ['post', 'page', 'product'], true) ? (object) ['public' => true, 'hierarchical' => $t === 'page'] : (object) ['public' => false, 'hierarchical' => false];
    }
    function get_post_type_archive_link(string $t) { return $t === 'product' ? H . '/shop/' : false; }
    function get_author_posts_url(int $id): string { return H . '/author/a' . $id . '/'; }
    function get_taxonomy(string $t) { return (object) ['name' => $t, 'public' => $t !== 'product_visibility']; }
    function get_object_taxonomies(string $type, string $out = 'names'): array
    {
        $map = ['post' => ['category'], 'product' => ['product_cat', 'product_visibility']];
        return array_map('get_taxonomy', $map[$type] ?? []);
    }
    function wp_get_post_terms(int $id, string $tax): array { return $GLOBALS['T']['terms'][$id][$tax] ?? []; }
    function get_term_by(string $field, $value, string $tax) { return $GLOBALS['T']['tt'][(int) $value] ?? false; }
    function get_ancestors(int $id, string $tax, string $type = ''): array { return $id === 10 ? [11] : []; }
    function get_term_link($term, string $tax = '')
    {
        $id = $term instanceof WP_Term ? $term->term_id : (int) $term;
        return H . '/' . $tax . '/t' . $id . '/';
    }
    function get_adjacent_post($same = false, $ex = '', $previous = true)
    {
        $p = get_post();
        return $p && $p->ID === 1 && $previous ? get_post(4) : null;
    }
    function get_year_link($y): string { return H . "/$y/"; }
    function get_month_link($y, $m): string { return H . "/$y/$m/"; }
    function get_day_link($y, $m, $d): string { return H . "/$y/$m/$d/"; }
    function wp_mkdir_p(string $d): bool { return is_dir($d) || mkdir($d, 0777, true); }
    function wp_is_post_revision($id): bool { return false; }
    function wp_is_post_autosave($id): bool { return false; }
    function wp_delete_file(string $f): void { @unlink($f); }

    require __DIR__ . '/../src/Contract/HasHooks.php';
    require __DIR__ . '/../src/Cache/RequestKey.php';
    require __DIR__ . '/../src/Cache/Purger.php';

    $GLOBALS['T'] = [
        'dir'      => sys_get_temp_dir() . '/rapida-purge-' . getmypid(),
        'options'  => [],
        'settings' => [],
        'posts'    => [
            1  => new WP_Post(['ID' => 1, 'post_name' => 'hello']),
            2  => new WP_Post(['ID' => 2, 'post_type' => 'page', 'post_name' => 'about', 'post_parent' => 3]),
            3  => new WP_Post(['ID' => 3, 'post_type' => 'page', 'post_name' => 'company']),
            4  => new WP_Post(['ID' => 4, 'post_name' => 'older']),
            5  => new WP_Post(['ID' => 5, 'post_type' => 'page', 'post_name' => 'team']),
            20 => new WP_Post(['ID' => 20, 'post_type' => 'product', 'post_name' => 'chair']),
            21 => new WP_Post(['ID' => 21, 'post_type' => 'product_variation', 'post_name' => 'chair-red', 'post_parent' => 20]),
        ],
        'terms'    => [1 => ['category' => [new WP_Term(10, 'news', 11, 100)]], 20 => ['product_cat' => [new WP_Term(30, 'seating', 0, 300)]]],
        'tt'       => [100 => new WP_Term(10, 'news', 11, 100), 101 => new WP_Term(12, 'sport', 0, 101)],
    ];

    $purger = new Rapida\Cache\Purger();
    $purger->registerHooks();
    $GLOBALS['purged'] = null;
    add_action('rapida_purged', static function (array $urls, bool $all): void {
        $GLOBALS['purged'] = ['urls' => $urls, 'all' => $all];
    }, 10, 2);

    /** Ends the request: what was purged. */
    $run = static function () use ($purger): array {
        $GLOBALS['purged'] = ['urls' => [], 'all' => false];
        $purger->flush();
        return $GLOBALS['purged'];
    };

    /** wp_update_post() as core runs it: the row is written, then the hooks fire in this order. */
    $save = static function (WP_Post $after): void {
        $before = clone get_post($after->ID);
        do_action('pre_post_update', $after->ID, []);
        $GLOBALS['T']['posts'][$after->ID] = $after;
        do_action('post_updated', $after->ID, $after, $before);
        do_action('clean_post_cache', $after->ID, $after);
        if ($before->post_status !== $after->post_status) {
            do_action('transition_post_status', $after->post_status, $before->post_status, $after);
        }
        do_action('save_post', $after->ID, $after, true);
        do_action('wp_after_insert_post', $after->ID, $after, true, $before);
    };
    $edit = static fn (int $id, array $props): WP_Post => new WP_Post(array_merge(get_object_vars(get_post($id)), $props));

    $fails = 0;
    $has   = static function (string $label, array $r, array $want, bool $present = true) use (&$fails): void {
        foreach ($want as $url) {
            if (in_array(H . $url, $r['urls'], true) !== $present) {
                $fails++;
                echo "FAIL $label: " . ($present ? 'missing ' : 'unexpected ') . $url . "\n";
            }
        }
    };
    $all = static function (string $label, array $r, bool $want = true) use (&$fails): void {
        if ($r['all'] !== $want) {
            $fails++;
            echo "FAIL $label: full purge " . ($want ? 'expected' : 'not expected') . "\n";
        }
    };

    // A1: unpublishing clears the address the post had.
    $snapshot = $GLOBALS['T']['posts'];
    foreach (['draft', 'pending', 'future'] as $status) {
        $save($edit(1, ['post_status' => $status]));
        $has("A1 publish to $status", $run(), ['/hello/', '/category/t10/', '/']);
        $GLOBALS['T']['posts'] = $snapshot;
    }

    // A2: slug and parent changes clear the old address too.
    $save($edit(1, ['post_name' => 'hello-world']));
    $has('A2 slug', $run(), ['/hello/', '/hello-world/']);
    $save($edit(2, ['post_parent' => 0]));
    $has('A2 parent', $run(), ['/company/about/', '/about/']);
    $GLOBALS['T']['posts'] = $snapshot;

    // A3: a term the post lost (core passes the old term_taxonomy ids), and a term it gained.
    $GLOBALS['T']['terms'][1]['category'] = [new WP_Term(12, 'sport', 0, 101)];
    do_action('set_object_terms', 1, [12], [101], 'category', false, [100]);
    $has('A3 old and new term', $run(), ['/category/t10/', '/category/t11/', '/category/t12/', '/hello/']);
    $GLOBALS['T']['terms'][1]['category'] = [new WP_Term(10, 'news', 11, 100)];
    do_action('set_object_terms', 1, [10], [100], 'category', false, [100]);
    $has('A3 unchanged terms purge nothing', $run(), ['/hello/'], false);

    // A4, A5, A6: options and widgets shown on many pages.
    foreach (['widget_block', 'widget_text', 'sidebars_widgets', 'show_on_front', 'page_on_front', 'page_for_posts', 'blogname', 'blogdescription',
        'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG', 'show_avatars', 'posts_per_page',
        'woocommerce_coming_soon', 'woocommerce_store_pages_only'] as $option) {
        do_action('updated_option', $option, 'a', 'b');
        $all("A4/A5/A6 $option", $run());
    }
    do_action('added_option', 'widget_custom_html', ['x']);
    $all('A4 first widget of a kind', $run());
    do_action('updated_option', '_transient_foo', 'a', 'b');
    $all('unrelated option', $run(), false);

    // A7: editing or deleting a public term: names show in menus and breadcrumbs on every page.
    do_action('edited_term', 10, 100, 'category');
    $all('A7 edit', $run());
    do_action('pre_delete_term', 10, 'category');
    $all('A7 delete', $run());
    do_action('edited_term', 5, 50, 'product_visibility');
    $all('A7 private taxonomy', $run(), false);

    // A8: clean_post_cache (bulk tools, direct row writes) clears the post's own page.
    do_action('clean_post_cache', 1, get_post(1));
    $r = $run();
    $has('A8 own page', $r, ['/hello/']);
    $has('A8 own page only', $r, ['/category/t10/'], false);

    // A9: neighbours, ancestors, date archives, author archive for any public type.
    $save($edit(1, []));
    $has('A9 post', $run(), ['/older/', '/2026/', '/2026/11/', '/2026/11/19/', '/author/a7/']);
    $save($edit(2, []));
    $has('A9 page', $run(), ['/company/', '/company/about/']);
    $save($edit(20, []));
    $has('A9 product author', $run(), ['/author/a7/', '/shop/', '/product_cat/t30/']);

    // A10, A11: filter and actions.
    $seen = [];
    add_filter('rapida_post_purge_urls', static fn (array $u, $p): array => array_merge($u, [H . '/extra/']), 10, 2);
    foreach (['rapida_before_clean_post', 'rapida_after_clean_post'] as $hook) {
        add_action($hook, static function ($post, $urls) use (&$seen, $hook): void {
            $seen[$hook] = $post->ID . ':' . (int) in_array(H . '/extra/', $urls, true);
        }, 10, 3);
    }
    $save($edit(1, []));
    $has('A10 filter', $run(), ['/extra/']);
    ksort($seen);
    if ($seen !== ['rapida_after_clean_post' => '1:1', 'rapida_before_clean_post' => '1:1']) {
        $fails++;
        echo 'FAIL A10 actions: ' . json_encode($seen) . "\n";
    }
    $GLOBALS['T']['terms'][4] = ['category' => [new WP_Term(10, 'news', 11, 100)]];
    \Rapida\Cache\Purger::post(4);
    $has('A11 Purger::post clears related pages', $run(), ['/older/', '/category/t10/', '/2026/']);

    // A12, A15: wc_update_product_stock() during an order: quantity only, then a stock status flip.
    $stock = static function (int $id, bool $flip): void {
        $p    = new FakeProduct($id);
        $var  = get_post($id)->post_type === 'product_variation';
        do_action($var ? 'woocommerce_variation_before_set_stock' : 'woocommerce_product_before_set_stock', $p);
        do_action('clean_post_cache', $id, get_post($id));
        if ($flip) {
            do_action($var ? 'woocommerce_variation_set_stock_status' : 'woocommerce_product_set_stock_status', $id, 'outofstock', $p);
        }
        do_action($var ? 'woocommerce_update_product_variation' : 'woocommerce_update_product', $id, $p);
        do_action($var ? 'woocommerce_variation_set_stock' : 'woocommerce_product_set_stock', $p);
    };
    $stock(20, false);
    $r = $run();
    $has('A12 quantity: product', $r, ['/product/chair/']);
    $has('A12 quantity: product only', $r, ['/shop/', '/product_cat/t30/', '/'], false);
    $stock(21, false);
    $r = $run();
    $has('A12 variation quantity: parent', $r, ['/product/chair/']);
    $has('A12 variation quantity: parent only', $r, ['/shop/'], false);
    $stock(20, true);
    $has('A12 flip', $run(), ['/product/chair/', '/shop/', '/product_cat/t30/']);
    $stock(21, true);
    $has('A12 variation flip', $run(), ['/product/chair/', '/shop/', '/product_cat/t30/']);
    do_action('woocommerce_update_product', 20, new FakeProduct(20));
    $has('A12 other product save still clears archives', $run(), ['/shop/', '/product_cat/t30/']);

    // A13: comment edit, status change and approved insert all end in wp_update_comment_count.
    do_action('wp_update_comment_count', 1, 3, 3);
    $has('A13 comment', $run(), ['/hello/']);

    // A14: wildcard entries in "Also clear these URLs".
    $base = $GLOBALS['T']['dir'] . '/example.test';
    foreach (['blog/a', 'blog/b/c', 'blogroll', 'other', 'product-x', 'products'] as $d) {
        mkdir("$base/$d", 0777, true);
        touch("$base/$d/index-https.html");
    }
    $GLOBALS['T']['settings']['cache_purge_pages'] = ['/blog/(.*)', 'product-(.*)'];
    $save($edit(1, []));
    $run();
    foreach (['blog/a' => false, 'blog/b/c' => false, 'blogroll' => true, 'other' => true, 'product-x' => false, 'products' => true] as $d => $kept) {
        if (is_file("$base/$d/index-https.html") !== $kept) {
            $fails++;
            echo "FAIL A14 $d " . ($kept ? 'deleted' : 'kept') . "\n";
        }
    }
    exec('rm -rf ' . escapeshellarg($GLOBALS['T']['dir']));

    echo $fails === 0 ? "OK\n" : "$fails failed\n";
    exit($fails === 0 ? 0 : 1);
}
