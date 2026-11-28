<?php
/**
 * Run: php tests/preload-test.php
 * Preload queue: sitemap sources, home page links, cached pages kept over a full clear, speed,
 * load guard, recrawl schedule, status, stop and the not-cached list.
 *
 */

declare(strict_types=1);

namespace Rapida {
    final class Settings
    {
        public const OPTION = 'rapida_settings';
        public static array $v = [];
        public static function get(string $k): mixed { return self::$v[$k] ?? null; }
        public static function on(string $k): bool { return ! empty(self::$v[$k]); }
        public static function list(string $k, ?string $filter = null): array { $l = (array) (self::$v[$k] ?? []); return $filter === null ? $l : (array) apply_filters($filter, $l); }
        public static function lifespan(): int { return 0; }
    }
}

namespace Rapida\Cache {
    final class DropIn
    {
        public static function cacheDir(): string { return $GLOBALS['root']; }
        public static function host(): string { return 'shop.test'; }
        public static function config(): array { return ['reject_uri' => ['/cart(/|$)']]; }
    }
}

namespace Rapida\Preload {
    function sys_getloadavg() { return [$GLOBALS['load'], 0, 0]; }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('HOUR_IN_SECONDS', 3600);
    $root = sys_get_temp_dir() . '/rapida-preload-' . getmypid();
    $load = 0.1;
    $options = $filters = $events = $fetched = [];
    $site = [];
    function add_action(...$a): void {}
    function add_filter(string $h, callable $f): void { $GLOBALS['filters'][$h][] = $f; }
    function apply_filters(string $h, $v, ...$a) { foreach ($GLOBALS['filters'][$h] ?? [] as $f) { $v = $f($v); } return $v; }
    function get_option(string $k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
    function update_option(string $k, $v, $a = null): bool { $GLOBALS['options'][$k] = $v; return true; }
    function delete_option(string $k): bool { unset($GLOBALS['options'][$k]); return true; }
    function home_url(string $p = ''): string { return 'https://shop.test' . ($p === '' ? '' : '/' . ltrim($p, '/')); }
    function wp_parse_url(string $u, int $c = -1) { return parse_url($u, $c); }
    function user_trailingslashit(string $s): string { return rtrim($s, '/') . '/'; }
    function is_wp_error($x): bool { return $x === null; }
    function wp_remote_retrieve_response_code($r) { return $r['code']; }
    function wp_remote_retrieve_body($r): string { return $r['body']; }
    function wp_remote_get(string $url, array $args) {
        $GLOBALS['fetched'][] = $url;
        [$code, $body, $store] = $GLOBALS['site'][$url] ?? [404, '', false];
        if ($store) { // what the drop-in does on a cacheable page
            $dir = \Rapida\Cache\RequestKey::dir($GLOBALS['root'], 'shop.test', (string) parse_url($url, PHP_URL_PATH));
            @mkdir($dir, 0777, true);
            touch($dir . 'index-https.html');
        }
        return ['code' => $code, 'body' => $body];
    }
    function wp_next_scheduled(string $h) { foreach ($GLOBALS['events'] as $e) { if ($e[0] === $h) { return 1; } } return false; }
    function wp_schedule_single_event(int $t, string $h, array $a = []): void { $GLOBALS['events'][] = [$h, 'once']; }
    function wp_schedule_event(int $t, string $r, string $h): void { $GLOBALS['events'][] = [$h, $r]; }
    function wp_unschedule_hook(string $h): void { $GLOBALS['events'] = array_values(array_filter($GLOBALS['events'], static fn ($e) => $e[0] !== $h)); }

    require __DIR__ . '/../src/Contract/HasHooks.php';
    require __DIR__ . '/../src/Cache/RequestKey.php';
    require __DIR__ . '/../src/Preload/Preloader.php';

    use Rapida\Preload\Preloader;
    use Rapida\Settings;

    $fails = 0;
    $check = static function (string $label, $actual, $expected) use (&$fails): void {
        if ($actual !== $expected) {
            $fails++;
            echo "FAIL $label: got " . var_export($actual, true) . ', want ' . var_export($expected, true) . "\n";
        }
    };
    $queue = static fn (): array => $GLOBALS['options']['rapida_preload_queue'] ?? [];
    $reset = static function () use (&$options, &$events, &$fetched): void { $options = $events = $fetched = []; };
    $p     = new Preloader();
    Settings::$v = ['manual_preload' => 1, 'preload_speed' => 30, 'preload_sitemaps' => ['https://shop.test/custom.xml']];

    // C1: custom sitemap, filter, sitemaps.xml found when the earlier names are missing.
    $site = [
        'https://shop.test/custom.xml'   => [200, '<urlset><loc>https://shop.test/a/</loc></urlset>', false],
        'https://shop.test/legacy.xml'   => [200, '<urlset><loc>https://shop.test/b/</loc></urlset>', false],
        'https://shop.test/sitemaps.xml' => [200, '<sitemapindex><loc>https://shop.test/s1.xml</loc></sitemapindex>', false],
        'https://shop.test/s1.xml'       => [200, '<urlset><loc><![CDATA[https://shop.test/c/]]></loc></urlset>', false],
    ];
    add_filter('rapida_sitemap_preload_list', static fn (array $l): array => array_merge($l, ['https://shop.test/legacy.xml']));
    $check('sitemaps queued', $p->crawlSitemap(), 4);
    $check('sitemap urls', $queue(), ['https://shop.test/', 'https://shop.test/a/', 'https://shop.test/b/', 'https://shop.test/c/']);
    $check('worker scheduled once', $events, [['rapida_preload_batch', 'once']]);

    // C2: no sitemap anywhere, so the home page links are queued (same host only).
    $reset();
    $filters = [];
    Settings::$v['preload_sitemaps'] = [];
    $site = ['https://shop.test/' => [200, '<a href="/o/">o</a><a href="https://shop.test/p/#x">p</a><a href="https://else.test/q/">q</a><a href="/img.jpg">i</a>', false]];
    $p->crawlSitemap();
    $check('home links', $queue(), ['https://shop.test/', 'https://shop.test/o/', 'https://shop.test/p/']);

    // C3: pages cached before a full clear are queued again; per-user and query copies are not.
    $reset();
    foreach (['index-https.html', 'x/index-mobile-https.html', 'y/index-u0123-https.html', 'z/index-https-5d41402abc4b2a76b9719d911017c592.html'] as $f) {
        @mkdir(dirname("$root/shop.test/$f"), 0777, true);
        touch("$root/shop.test/$f");
    }
    Preloader::rememberCached();
    $p->onPurge([], true);
    // Directory walk order depends on the filesystem, so compare as a set.
    $remembered = $queue();
    sort($remembered);
    $check('remembered', $remembered, ['https://shop.test/', 'https://shop.test/x/']);
    $check('full crawl follows', in_array(['rapida_preload_sitemap', 'once'], $events, true), true);

    // C4 + C7: speed limits a tick; 200 + stored is cached, 200 not stored and 404 are listed.
    $reset();
    exec('rm -rf ' . escapeshellarg($root));
    Settings::$v['preload_speed'] = 3;
    $site = ['https://shop.test/1/' => [200, '', true], 'https://shop.test/2/' => [200, '', false], 'https://shop.test/3/' => [404, '', false]];
    Preloader::enqueue(['https://shop.test/1/', 'https://shop.test/2/', 'https://shop.test/3/', 'https://shop.test/4/']);
    $load = 99.0;
    $p->run();
    $check('busy server: nothing fetched', $fetched, []);
    $load = 0.1;
    $p->run();
    $check('speed: 3 per tick', $fetched, ['https://shop.test/1/', 'https://shop.test/2/', 'https://shop.test/3/']);
    $status = Preloader::status();
    $check('status', [$status['queued'], $status['done'], $status['failed']], [1, 1, ['https://shop.test/2/' => 200, 'https://shop.test/3/' => 404]]);
    Settings::$v['cache_mobile'] = Settings::$v['do_caching_mobile_files'] = 1;
    Settings::$v['preload_speed'] = 0;
    $fetched = [];
    $p->run();
    $check('speed 0 still moves one URL', [$fetched, Preloader::status()['queued']], [['https://shop.test/4/'], 0]);
    $site['https://shop.test/6/'] = [200, '', true];
    Settings::$v['preload_speed'] = 4;
    $fetched = [];
    Preloader::enqueue(['https://shop.test/6/', 'https://shop.test/7/', 'https://shop.test/8/']);
    $p->run();
    $check('phone copy counts as a request', $fetched, ['https://shop.test/6/', 'https://shop.test/6/', 'https://shop.test/7/']);

    // A content purge goes first, skips the pagination prefix and keeps the counters.
    Preloader::enqueue(['https://shop.test/9/']);
    $p->onPurge(['https://shop.test/post/', 'https://shop.test/page/'], false);
    $check('content purge first', $queue(), ['https://shop.test/post/', 'https://shop.test/8/', 'https://shop.test/9/']);
    $check('counters kept', Preloader::status()['done'], 2);
    $load = 99.0;
    $p->run();
    $check('busy shown', Preloader::status()['busy'] > 0, true);
    $load = 0.1;

    // C6: stop empties the queue and cancels the tick.
    Preloader::enqueue(['https://shop.test/5/']);
    Preloader::stop();
    $check('stopped', [Preloader::status()['queued'], wp_next_scheduled('rapida_preload_batch')], [0, false]);

    // C5: recrawl follows the setting.
    Settings::$v['preload_schedule'] = 'weekly';
    Preloader::reschedule();
    $check('weekly recrawl', $events, [['rapida_preload_recrawl', 'weekly']]);
    Settings::$v['preload_schedule'] = 'disable';
    Preloader::reschedule();
    $check('recrawl off', $events, []);

    exec('rm -rf ' . escapeshellarg($root));
    echo $fails === 0 ? "ok\n" : '';
    exit($fails === 0 ? 0 : 1);
}
