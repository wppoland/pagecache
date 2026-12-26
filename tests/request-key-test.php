<?php
/**
 * Run: php tests/request-key-test.php
 */

declare(strict_types=1);

require __DIR__ . '/../src/Cache/RequestKey.php';

use Rapida\Cache\RequestKey;

$cfg    = ['host' => 'shop.test', 'cache_dir' => '/c', 'mobile' => true, 'cache_query' => ['lang'], 'reject_uri' => ['/koszyk/'], 'reject_cookies' => [], 'reject_ua' => ['facebookexternalhit']];
$base   = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.test', 'HTTPS' => 'on', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh)'];
$req    = static fn (string $uri, array $extra = [], array $cookies = []) => RequestKey::cacheFile(['REQUEST_URI' => $uri] + $extra + $base, $cookies, $cfg);
$fails  = 0;
$why    = null;
$check  = static function (string $label, $actual, $expected) use (&$fails): void {
    if ($actual !== $expected) {
        $fails++;
        echo "FAIL $label: got " . var_export($actual, true) . ', want ' . var_export($expected, true) . "\n";
    }
};

$check('home', $req('/'), '/c/shop.test/index-https.html');
$check('page', $req('/sklep/produkt-a/'), '/c/shop.test/sklep/produkt-a/index-https.html');
$check('tracking query ignored', $req('/?utm_source=x&fbclid=y'), '/c/shop.test/index-https.html');
$check('unknown query bypasses', $req('/?s=chair'), null);
$check('add-to-cart bypasses', $req('/?add-to-cart=12'), null);
$check('allowed query cached apart', $req('/?lang=de') !== null && $req('/?lang=de') !== $req('/'), true);
$check('array query bypasses', $req('/?lang[]=de'), null);
$check('POST bypasses', $req('/', ['REQUEST_METHOD' => 'POST']), null);
$check('basic auth bypasses', $req('/', ['HTTP_AUTHORIZATION' => 'Basic dTpw']), null);
$check('bearer via redirect bypasses', $req('/', ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer x']), null);
$check('php auth user bypasses', $req('/', ['PHP_AUTH_USER' => 'u']), null);
RequestKey::cacheFile(['REQUEST_URI' => '/', 'HTTP_AUTHORIZATION' => 'Basic x'] + $base, [], $cfg, $why);
$check('auth reason', $why, 'auth');
$check('other host bypasses', $req('/', ['HTTP_HOST' => 'evil.test']), null);
$check('bad host bypasses', $req('/', ['HTTP_HOST' => 'shop.test/../x']), null);
$check('dotdot bypasses', $req('/a/../../etc/'), null);
$check('null byte bypasses', $req("/a\0b/"), null);
$check('feed bypasses', $req('/feed/'), null);
$check('wp-json bypasses', $req('/wp-json/wc/store/cart'), null);
$check('sitemap xml bypasses', $req('/sitemap_index.xml'), null);
$check('rejected uri bypasses', $req('/koszyk/'), null);
$check('logged in bypasses', $req('/', [], ['wordpress_logged_in_abc' => '1']), null);
$check('cart cookie bypasses', $req('/', [], ['woocommerce_items_in_cart' => '1']), null);
$check('woo session bypasses', $req('/', [], ['wp_woocommerce_session_abc' => '1']), null);
$check('harmless cookie kept', $req('/', [], ['cookieyes-consent' => 'yes']), '/c/shop.test/index-https.html');
$check('rejected UA bypasses', $req('/', ['HTTP_USER_AGENT' => 'facebookexternalhit/1.1']), null);
$check('phone gets mobile', $req('/', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Mobile/15E148']), '/c/shop.test/index-mobile-https.html');
$check('ipad gets desktop', $req('/', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPad; CPU OS 17_0) Mobile/15E148']), '/c/shop.test/index-https.html');
$check('http gets plain', $req('/', ['HTTPS' => 'off']), '/c/shop.test/index.html');
$check('percent case folded', $req('/kategoria/%C5%82%C3%B3d%C5%BA/'), '/c/shop.test/kategoria/%c5%82%c3%b3d%c5%ba/index-https.html');
$check('broken pattern bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/'] + $base, [], ['reject_uri' => ['(']] + $cfg), null);

// B2: tracking families and the filtered list from the config.
$check('hubspot and tiktok params ignored', $req('/?hsa_acc=1&hsa_cam=2&_hsenc=x&ttclid=y&sfmc_id=3&mtm_group=z'), '/c/shop.test/index-https.html');
$check('config list replaces the default', RequestKey::cacheFile(['REQUEST_URI' => '/?gclid=1'] + $base, [], ['ignored_query' => ['foo']] + $cfg), null);
$check('config list ignores its own names', RequestKey::cacheFile(['REQUEST_URI' => '/?foo=1'] + $base, [], ['ignored_query' => ['foo']] + $cfg), '/c/shop.test/index-https.html');

// B1: cookie variants only for allowlisted names, plain short values, bounded file names.
$dcfg = ['dynamic_cookies' => ['wmc_current_currency']] + $cfg;
$cur  = static fn (array $cookies, string $uri = '/') => RequestKey::cacheFile(['REQUEST_URI' => $uri] + $base, $cookies, $dcfg, $GLOBALS['why']);
$eur  = $cur(['wmc_current_currency' => 'EUR']);
$check('cookie variant gets its own file', is_string($eur) && preg_match('#^/c/shop\.test/index-https-c[0-9a-f]{12}\.html$#', $eur) === 1, true);
$check('other value other file', $cur(['wmc_current_currency' => 'PLN']) !== $eur, true);
$check('no cookie keeps the plain copy', $cur([]), '/c/shop.test/index-https.html');
$check('unlisted cookie makes no variant', $cur(['some_currency' => 'EUR']), '/c/shop.test/index-https.html');
$check('long value bypasses', $cur(['wmc_current_currency' => str_repeat('A', 257)]), null);
$check('base64 value cached', is_string($cur(['wmc_current_currency' => base64_encode('{"country":"PL","currency_code":"PLN"}')])), true);
$check('markup value bypasses', $cur(['wmc_current_currency' => '<b>']), null);
$check('reason names the cookie value, not the value', $GLOBALS['why'], 'cookie-value');
$check('path trick value stays in the hash', preg_match('#^/c/shop\.test/index-https-c[0-9a-f]{12}\.html$#', (string) $cur(['wmc_current_currency' => '../../x'])), 1);
$check('array value bypasses', $cur(['wmc_current_currency' => ['a']]), null);
$check('variant with allowed query', is_string($q = $cur(['wmc_current_currency' => 'EUR'], '/?lang=de')) && RequestKey::isVariant($q) && $q !== $eur, true);
$check('variant detected', RequestKey::isVariant((string) $eur), true);
$check('plain copy is not a variant', RequestKey::isVariant('/c/shop.test/index-mobile-https.html'), false);
$check('query copy is a variant', RequestKey::isVariant((string) $req('/?lang=de')), true);
$mcfg = ['mandatory_cookies' => ['consent']] + $cfg;
$check('mandatory cookie missing bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/'] + $base, [], $mcfg, $why), null);
$check('mandatory reason', $why, 'mandatory-cookie');
$check('mandatory cookie present caches', RequestKey::cacheFile(['REQUEST_URI' => '/'] + $base, ['consent' => 'yes'], $mcfg), '/c/shop.test/index-https.html');

// B3: reasons are fixed words.
RequestKey::cacheFile(['REQUEST_URI' => '/wp-json/x'] + $base, [], $cfg, $why);
$check('reason uri', $why, 'uri');
RequestKey::cacheFile(['REQUEST_URI' => '/'] + $base, ['wordpress_logged_in_x' => 'secret-session'], $cfg, $why);
$check('reason cookie', $why, 'cookie');
RequestKey::cacheFile(['REQUEST_URI' => '/'] + $base, [], $cfg, $why);
$check('no reason on a cacheable request', $why, null);

// B4: canonical tree.
$check('same path within', RequestKey::within('/sklep/a/', '/sklep/a/'), true);
$check('paged within', RequestKey::within('/kat/x/page/2/', '/kat/x/'), true);
$check('percent case within', RequestKey::within('/k/%C5%82/', '/k/%c5%82/'), true);
$check('other case outside', RequestKey::within('/Hello-World/', '/hello-world/'), false);
$check('sibling prefix outside', RequestKey::within('/hello-world-2/', '/hello-world/'), false);
$check('home holds all', RequestKey::within('/x/', '/'), true);

// B6: header allowlist, never Set-Cookie.
$line = RequestKey::headerLine(['Set-Cookie: s=1', 'Link: </a.css>; rel=preload', 'X-Robots-Tag: noindex', 'X-Powered-By: PHP', "Content-Language: pl\r\nSet-Cookie: x=1"]);
$check('header line round trip', RequestKey::parseHeaderLine($line), ['Link: </a.css>; rel=preload', 'X-Robots-Tag: noindex']);
$check('security headers replayed', RequestKey::parseHeaderLine(RequestKey::headerLine(['X-Frame-Options: SAMEORIGIN', 'X-Content-Type-Options: nosniff', 'Referrer-Policy: same-origin', 'Strict-Transport-Security: max-age=31536000'])), ['X-Frame-Options: SAMEORIGIN', 'X-Content-Type-Options: nosniff', 'Referrer-Policy: same-origin', 'Strict-Transport-Security: max-age=31536000']);
$check('no replayable headers, no line', RequestKey::headerLine(['Set-Cookie: s=1']), '');
$check('forged line still filtered', RequestKey::parseHeaderLine('<!--rapida-headers ' . base64_encode(json_encode(['Set-Cookie: a=1', 'Link: <x>'])) . " -->\n"), ['Link: <x>']);
$check('html first line is not a header line', RequestKey::parseHeaderLine("<!DOCTYPE html>\n"), null);
$check('vary and cache-control replayed', RequestKey::parseHeaderLine(RequestKey::headerLine(['Vary: Accept-Encoding', 'Cache-Control: max-age=600'])), ['Vary: Accept-Encoding', 'Cache-Control: max-age=600']);
$check('vary on encoding covered', RequestKey::varyCovered('Vary: Accept-Encoding'), true);
$check('vary on cookie not covered', RequestKey::varyCovered('Vary: Accept-Encoding, Cookie'), false);
$check('vary on language not covered', RequestKey::varyCovered('Vary: Accept-Language'), false);
$check('vary star not covered', RequestKey::varyCovered('Vary: *'), false);
$check('vary on user agent not covered', RequestKey::varyCovered('Vary: User-Agent'), false);
$check('vary always names cookie', RequestKey::vary([], []), 'Vary: Cookie');
$check('vary adds user agent for mobile copies', RequestKey::vary([], ['mobile' => true]), 'Vary: Cookie, User-Agent');
$check('vary merges origin without duplicates', RequestKey::vary(['Vary: Accept-Encoding, cookie', 'Link: <x>'], ['mobile' => true]), 'Vary: Cookie, User-Agent, Accept-Encoding');

// B9: search only on the home path, short plain words, opt-in.
$scfg = ['search' => true] + $cfg;
$check('search off bypasses', $req('/?s=chair'), null);
$check('search on caches apart', is_string($s = RequestKey::cacheFile(['REQUEST_URI' => '/?s=krzes%C5%82o+bia%C5%82e'] + $base, [], $scfg)) && RequestKey::isVariant($s), true);
$check('search markup bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/?s=%3Cscript%3E'] + $base, [], $scfg), null);
$check('long search bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/?s=' . str_repeat('a', 101)] + $base, [], $scfg), null);
$check('search off home path bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/blog/?s=chair'] + $base, [], $scfg), null);
$check('search plus other param bypasses', RequestKey::cacheFile(['REQUEST_URI' => '/?s=chair&post_type=product'] + $base, [], $scfg), null);

echo $fails === 0 ? "request-key: OK\n" : "request-key: $fails failed\n";
exit($fails === 0 ? 0 : 1);
