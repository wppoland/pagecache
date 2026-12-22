<?php
/**
 * Run: php tests/path-split-test.php
 * Two addresses differing only in a Polish letter must not share one cache file, and the proxy
 * header must not decide the scheme unless the site trusts it.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../src/Cache/RequestKey.php';

use Rapida\Cache\RequestKey;

$fails = 0;
$cfg   = ['host' => 'shop.test', 'cache_dir' => '/tmp/rapida-test', 'reject_uri' => [], 'secret' => 's'];
$file  = static fn (string $uri, array $extra = [], array $with = []): ?string => RequestKey::cacheFile(
    array_merge(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.test', 'HTTPS' => 'on', 'REQUEST_URI' => $uri], $extra),
    [],
    $with
);

// A1: "/ksiązka/" and "/ksi_zka/" are different pages. parse_url() turned the first into the second.
$withLetter = $file("/ksi\xc4\x85zka/", [], $cfg);
$withScore  = $file('/ksi_zka/', [], $cfg);
if ($withLetter === null || $withLetter === $withScore) {
    $fails++;
    echo "FAIL A1 a Polish letter in the path collapsed onto another address\n";
}

// A2: the query is cut off the path, the fragment too.
if (! is_string($file('/strona/', [], $cfg)) || $file('/strona/', [], $cfg) !== $file('/strona/#tu', [], $cfg)) {
    $fails++;
    echo "FAIL A2 the fragment changed the cache file\n";
}

// A3: X-Forwarded-Proto only counts behind a trusted proxy.
$plain = ['HTTPS' => '', 'HTTP_X_FORWARDED_PROTO' => 'https'];
if (str_contains((string) $file('/strona/', $plain, $cfg), '-https')) {
    $fails++;
    echo "FAIL A3 an untrusted proxy header picked the https copy\n";
}
$trusted = $cfg + ['trust_proxy' => true];
if (! str_contains((string) $file('/strona/', $plain, $trusted), '-https')) {
    $fails++;
    echo "FAIL A3 a trusted proxy header was ignored\n";
}

echo $fails === 0 ? "ok\n" : "FAILS: $fails\n";
exit($fails === 0 ? 0 : 1);
