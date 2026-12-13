<?php
/**
 * Rapida page cache drop-in (RAPIDA_DROPIN). Copied to wp-content/advanced-cache.php by Rapida
 * and removed on deactivation. Serves cached HTML before WordPress loads.
 *
 * @package Rapida
 */

defined('ABSPATH') || exit;

(static function (): void {
    // wp-cli and wp-cron.php (which ends the response before loading WordPress) load this file too:
    // there is nothing to serve, and a header would only fill the error log.
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    // Runs before WordPress loads, so no sanitising functions exist yet: values are checked against strict patterns instead.
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated by the pattern below.
    if (preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host) !== 1 || str_contains($host, '..')) {
        return;
    }
    // Per-site JSON config written by DropIn::writeConfig(). A WordPress in a subdirectory
    // (/blog) has its own file named host~segment: the longest matching path wins.
    // WP_CONTENT_DIR is the only location known this early: the drop-in runs before WordPress loads.
    // The cache sits in one folder with a random name (see DropIn::cacheDir()); glob finds it.
    $found = glob(WP_CONTENT_DIR . '/cache/rapida/*/_config', GLOB_ONLYDIR);
    $found = $found === false ? [] : preg_grep('#/cache/rapida/[a-f0-9]{32}/_config$#', $found);
    if (count($found) !== 1) {
        return;
    }
    $dir      = reset($found) . '/';
    $segments = array_values(array_filter(explode('/', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH)), static fn (string $s): bool => $s !== '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- each segment is checked against a strict pattern below.
    $config   = '';
    for ($i = min(3, count($segments)); $i >= 0 && $config === ''; $i--) {
        $parts = array_slice($segments, 0, $i);
        $file  = $dir . implode('~', array_merge([str_replace(':', '_', $host)], $parts)) . '.json';
        if (preg_grep('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $parts) === $parts && is_file($file)) {
            $config = $file;
        }
    }
    if ($config === '') {
        return;
    }
    $cfg  = json_decode((string) file_get_contents($config), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- runs before WordPress loads.
    $code = is_array($cfg) ? (string) ($cfg['request_key_file'] ?? '') : '';
    // Only the plugin's own request-key class, never another file named in the data.
    if (! str_ends_with($code, '/src/Cache/RequestKey.php') || str_contains($code, '..') || ! is_file($code)) {
        return;
    }
    require_once $code;

    $file = \Rapida\Cache\RequestKey::cacheFile($_SERVER, $_COOKIE, $cfg, $reason);
    if ($file === null) {
        header('X-Rapida-Cache: BYPASS; reason=' . $reason);
        return;
    }
    $mtime = is_file($file) ? (int) filemtime($file) : 0;
    $fh    = $mtime > 0 && (empty($cfg['lifespan']) || $mtime + (int) $cfg['lifespan'] >= time()) ? @fopen($file, 'rb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- runs before WordPress loads, no WordPress functions exist yet.
    if ($fh === false) {
        header('X-Rapida-Cache: MISS');
        return;
    }
    // A stored copy may start with one line of allowlisted headers (see Writer::store()).
    $replay = \Rapida\Cache\RequestKey::parseHeaderLine((string) fgets($fh, 131072));
    if ($replay === null) {
        rewind($fh);
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('X-Rapida-Cache: HIT');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    foreach ((array) $replay as $line) {
        if (stripos($line, 'vary:') !== 0) {
            header($line, false);
        }
    }
    header(\Rapida\Cache\RequestKey::vary((array) $replay, $cfg));
    $since = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed as a date.
    if ($since !== false && $since >= $mtime) {
        http_response_code(304);
        exit;
    }
    fpassthru($fh);
    exit;
})();
