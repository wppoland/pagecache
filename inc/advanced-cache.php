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
    $config = WP_CONTENT_DIR . '/rapida-config/' . str_replace(':', '_', $host) . '.php';
    if (! is_file($config)) {
        return;
    }
    $cfg = include $config;
    if (! is_array($cfg) || ! is_file((string) ($cfg['request_key_file'] ?? ''))) {
        return;
    }
    require_once $cfg['request_key_file'];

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
        header($line, false);
    }
    $since = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed as a date.
    if ($since !== false && $since >= $mtime) {
        http_response_code(304);
        exit;
    }
    fpassthru($fh);
    exit;
})();
