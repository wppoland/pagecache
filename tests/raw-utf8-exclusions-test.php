<?php
/**
 * Run: php tests/raw-utf8-exclusions-test.php
 * A "never cache" entry typed with Polish letters has to hold for the percent-encoded path a
 * browser sends. Whole path: settings save, the config the drop-in reads, the request.
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('WP_CONTENT_DIR', sys_get_temp_dir() . '/rapida-utf8-' . getmypid());
    define('RAPIDA_DIR', dirname(__DIR__) . '/');
    $options = ['rapida_cache_token' => str_repeat('a', 32)];
    function get_option(string $k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
    function update_option(string $k, $v, $a = null): bool { $GLOBALS['options'][$k] = $v; return true; }
    function apply_filters(string $h, $v, ...$a) { return $v; }
    function home_url(string $p = ''): string { return 'https://shop.test' . $p; }
    function wp_parse_url(string $u, int $c = -1) { return parse_url($u, $c); }
    function wp_mkdir_p(string $d): bool { return is_dir($d) || mkdir($d, 0777, true); }
    function wp_json_encode($v) { return json_encode($v); }
    function wp_strip_all_tags(string $s, bool $breaks = false): string { return strip_tags($s); }
    function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }

    require __DIR__ . '/../src/Settings.php';
    require __DIR__ . '/../src/Cache/RequestKey.php';
    require __DIR__ . '/../src/Cache/DropIn.php';

    use Rapida\Cache\DropIn;
    use Rapida\Cache\RequestKey;
    use Rapida\Settings;

    $fails = 0;
    $check = static function (string $label, $actual, $expected) use (&$fails): void {
        if ($actual !== $expected) {
            $fails++;
            echo "FAIL $label: got " . var_export($actual, true) . ', want ' . var_export($expected, true) . "\n";
        }
    };

    $save = static function (string $list): array {
        Settings::save(['cache_reject_uri' => $list]);
        DropIn::writeConfig();
        return json_decode((string) file_get_contents(DropIn::configFile()), true);
    };
    $why = static function (array $cfg, string $uri): ?string {
        RequestKey::cacheFile(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.test', 'HTTPS' => 'on', 'REQUEST_URI' => $uri], [], $cfg, $reason);
        return $reason;
    };

    foreach (['/książka/', '/ksi%C4%85%C5%BCka/', '/ksi%c4%85%c5%bcka/'] as $pattern) {
        $cfg = $save("/promo/(.*)\n" . $pattern);
        foreach (['/ksi%C4%85%C5%BCka/', '/ksi%c4%85%c5%bcka/'] as $uri) {
            $check("$pattern bypasses $uri", $why($cfg, $uri), 'uri');
        }
        $check("$pattern keeps another page", $why($cfg, '/ksi%C4%85%C5%BCki/'), null);
        $check("$pattern keeps the plain spelling", $why($cfg, '/ksiazka/'), null);
        $check("$pattern keeps the pattern next to it", $why($cfg, '/promo/a/'), 'uri');
    }
    $check('unencoded request still bypasses', $why($save('/książka/'), '/książka/'), 'uri');

    // Entries without Polish letters mean what they meant: they see only the path as sent.
    $cfg = $save("/x/.{1,3}/\n/a%20b/");
    $check('ASCII entry ignores the decoded path', $why($cfg, '/x/%C4%85/'), null);
    $check('ASCII escape in an entry still matches', $why($cfg, '/a%20b/'), 'uri');

    // The file name still comes from the path as sent.
    $file = RequestKey::cacheFile(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.test', 'REQUEST_URI' => '/%C5%82%C3%B3d%C5%BA/'], [], $cfg);
    $check('cache file keyed by the original path', str_ends_with((string) $file, '/shop.test/%c5%82%c3%b3d%c5%ba/index.html'), true);

    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(WP_CONTENT_DIR, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
    }
    rmdir(WP_CONTENT_DIR);

    echo $fails === 0 ? "raw-utf8-exclusions: OK\n" : "raw-utf8-exclusions: $fails failed\n";
    exit($fails === 0 ? 0 : 1);
}
