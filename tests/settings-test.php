<?php
/**
 * Run: php tests/settings-test.php
 * Settings::clean(): known keys sanitised by type, unknown stored keys (an add-on's or another
 * edition's) kept, choice settings limited to their values.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
function wp_strip_all_tags(string $s, bool $breaks = false): string { return strip_tags($s); }
function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
require __DIR__ . '/../src/Settings.php';

use Rapida\Settings;

$fails = 0;
$check = static function (string $label, $actual, $expected) use (&$fails): void {
    if ($actual !== $expected) {
        $fails++;
        echo "FAIL $label: got " . var_export($actual, true) . ', want ' . var_export($expected, true) . "\n";
    }
};

$stored = ['minify_css' => 1, 'delay_js_exclusions' => ['gtag'], 'cache_mobile' => 1, 'cloudflare_api_token' => 'secret'];
$clean  = Settings::clean(['cache_reject_uri' => "/promo/(.*)\n\n /a%C5%82/ \n<b>x</b>", 'purge_cron_interval' => '-5', 'purge_cron_unit' => 'YEAR'], $stored);

$check('unknown keys kept', [$clean['minify_css'], $clean['delay_js_exclusions'], $clean['cloudflare_api_token']], [1, ['gtag'], 'secret']);
$check('unticked switch saved as 0', $clean['cache_mobile'], 0);
$check('list split, trimmed, tags stripped, encoding kept', $clean['cache_reject_uri'], ['/promo/(.*)', '/a%C5%82/', 'x']);
$check('number never negative', $clean['purge_cron_interval'], 0);
$check('unknown choice falls back to default', $clean['purge_cron_unit'], 'HOUR_IN_SECONDS');
$check('known choice kept', Settings::clean(['purge_cron_unit' => 'DAY_IN_SECONDS'], [])['purge_cron_unit'], 'DAY_IN_SECONDS');
// "ą" is C4 85 in UTF-8, and \R without the u flag treats the byte 85 as a line break.
$check('list split on CRLF, CR and LF only', Settings::clean(['cache_reject_uri' => "/mąka/\r\n\r\n/łąka/\r/książka/\n\n/b/"], [])['cache_reject_uri'], ['/mąka/', '/łąka/', '/książka/', '/b/']);
$check('every default key present', array_diff_key(Settings::DEFAULTS, $clean), []);

echo $fails === 0 ? "settings: OK\n" : "settings: $fails failed\n";
exit($fails === 0 ? 0 : 1);
