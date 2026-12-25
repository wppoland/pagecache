<?php
/**
 * Decides whether a request may be served from or stored in the page cache, and where the file
 * lives. Pure PHP, no WordPress calls: the advanced-cache.php drop-in loads it before WordPress.
 *
 * The ignored tracking parameters, the default rejected cookies and the feed and embed URL patterns
 * follow the lists in WP Rocket (WP Media, GPL-2.0-or-later).
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Cache;

final class RequestKey
{
    /** Tracking parameters that never change the page. */
    public const IGNORED_QUERY = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_expid', 'utm_term', 'utm_content', 'utm_id',
        'utm_source_platform', 'utm_creative_format', 'utm_marketing_tactic', 'mtm_source', 'mtm_medium',
        'mtm_campaign', 'mtm_keyword', 'mtm_cid', 'mtm_content', 'pk_source', 'pk_medium', 'pk_campaign',
        'pk_keyword', 'pk_cid', 'pk_content', 'fb_action_ids', 'fb_action_types', 'fb_source', 'fbclid',
        'campaignid', 'adgroupid', 'adid', 'gclid', 'age-verified', 'ao_noptimize', 'usqp', 'cn-reloaded',
        '_ga', 'sscid', 'gclsrc', '_gl', 'mc_cid', 'mc_eid', '_bta_tid', '_bta_c', 'trk_contact', 'trk_msg',
        'trk_module', 'trk_sid', 'gdfms', 'gdftrk', 'gdffi', '_ke', '_kx', 'redirect_log_mongo_id',
        'redirect_mongo_id', 'sb_referer_host', 'mkwid', 'pcrid', 'ef_id', 's_kwcid', 'msclkid', 'dm_i',
        'epik', 'pp', 'gbraid', 'wbraid', 'ssp_iabi', 'ssp_iaba', 'gad', 'vgo_ee', 'gad_source',
        'gad_campaignid', 'srsltid', 'gadid', 'fbadid', '_hsenc', '_hsmi', '__hssc', '__hstc', '__hsfp',
        'hsCtaTracking', 'ttclid', 'li_fat_id', 'twclid', 'igshid', 'yclid', 'dclid', 'rdt_cid', 'mkt_tok',
    ];

    /** Tracking parameter families: any name starting with one of these never changes the page. */
    public const IGNORED_QUERY_PREFIX = ['utm_', 'mtm_', 'pk_', 'hsa_', 'sfmc_'];

    /**
     * Response headers a cached copy may replay, including the security headers PHP may send
     * (a hit must keep clickjacking and sniffing protection). Never Set-Cookie: a stored cookie
     * would go to every visitor. Content-Security-Policy pages are never stored (per-response nonce).
     */
    public const REPLAY_HEADERS = [
        'link', 'x-robots-tag', 'content-language', 'vary', 'cache-control',
        'x-frame-options', 'x-content-type-options', 'referrer-policy', 'permissions-policy',
        'strict-transport-security', 'cross-origin-opener-policy', 'cross-origin-embedder-policy',
        'cross-origin-resource-policy', 'x-xss-protection',
    ];

    /** Shared copies (cookie, query or search variants) one URL may hold, so visitors cannot fill the disk. */
    public const MAX_VARIANTS = 50;

    /** Cookies that mean the visitor sees personal content. Regex fragments, matched at the name start. */
    public const REJECT_COOKIES = [
        'wordpress_logged_in_', 'wp-postpass_', 'wptouch_switch_toggle', 'comment_author_',
        'woocommerce_items_in_cart', 'wp_woocommerce_session_',
    ];

    /** URIs never cached. Regex fragments matched against the path. */
    public const REJECT_URI = [
        '/(?:.+/)?feed(?:/(?:.+/?)?)?$', '/(?:.+/)?embed/', '/wp-json(/|$)', '/wp-admin(/|$)',
        '/wp-login\.php', '/xmlrpc\.php', '\.(?:xml|xsl|txt|php)$',
    ];

    /**
     * Absolute path of the cache file for this request, or null when it must bypass the cache.
     * $reason then holds a short fixed word for the X-Rapida-Cache header (never a path or value).
     *
     * @param array<string, mixed>  $server $_SERVER.
     * @param array<string, string> $cookies $_COOKIE.
     * @param array<string, mixed>  $cfg Config written by DropIn::writeConfig().
     */
    public static function cacheFile(array $server, array $cookies, array $cfg, ?string &$reason = null): ?string
    {
        $reason = null;
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return self::bypass($reason, 'method');
        }

        // HTTP authentication (Basic, Bearer, Digest): a page may be personalised by
        // the credentials without a WordPress login, so it is never served from or stored in the cache.
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_DIGEST'] as $auth) {
            if (($server[$auth] ?? '') !== '') {
                return self::bypass($reason, 'auth');
            }
        }

        $host = self::host((string) ($server['HTTP_HOST'] ?? ''));
        if ($host === null || $host !== ($cfg['host'] ?? null)) {
            return self::bypass($reason, 'host');
        }

        $uri   = (string) ($server['REQUEST_URI'] ?? '/');
        // Split by hand, not with parse_url(): since PHP 8.4 it rewrites bytes it reads as control
        // characters, and 0x85 is the second byte of "a with an ogonek". A path carrying one came
        // back changed, so two addresses differing only in such a letter shared one cache file.
        $cut   = strcspn($uri, '?#');
        $path  = substr($uri, 0, $cut);
        $rest  = substr($uri, $cut);
        $query = $rest !== '' && $rest[0] === '?' ? substr($rest, 1, strcspn($rest, '#') - 1) : '';
        if ($path === '' || str_contains($uri, "\0") || ! self::safePath($path)) {
            return self::bypass($reason, 'path');
        }

        if (self::matchesPath($path, array_merge(self::REJECT_URI, (array) ($cfg['reject_uri'] ?? [])))) {
            return self::bypass($reason, 'uri');
        }

        $cookiePattern = array_merge(self::REJECT_COOKIES, (array) ($cfg['reject_cookies'] ?? []));
        $dynamic       = (array) ($cfg['dynamic_cookies'] ?? []);
        $variant       = [];
        foreach ($cookies as $name => $value) {
            $name = (string) $name;
            if (self::matchesAny($name, $cookiePattern, true)) {
                return self::bypass($reason, 'cookie');
            }
            if (in_array($name, $dynamic, true)) {
                // The visitor chooses the value: it is only hashed into the name, still capped to plain
                // text (codes, base64) of limited length; anything else gets a fresh page.
                if (! is_string($value) || preg_match('#^[A-Za-z0-9_.,:+/=-]{1,256}$#', $value) !== 1) {
                    return self::bypass($reason, 'cookie-value');
                }
                $variant[$name] = $value;
            }
        }
        foreach ((array) ($cfg['mandatory_cookies'] ?? []) as $name) {
            if (! isset($cookies[(string) $name])) {
                return self::bypass($reason, 'mandatory-cookie');
            }
        }

        $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
        if (self::matchesAny($ua, (array) ($cfg['reject_ua'] ?? []))) {
            return self::bypass($reason, 'user-agent');
        }

        $cacheQuery = (array) ($cfg['cache_query'] ?? []);
        // Search results only on the home path (purged with it), only short plain words.
        if (! empty($cfg['search']) && $path === '/') {
            $cacheQuery[] = 's';
        }
        $suffix = self::querySuffix($query, $cacheQuery, (array) ($cfg['ignored_query'] ?? self::IGNORED_QUERY));
        if ($suffix === null) {
            return self::bypass($reason, 'query');
        }
        if ($variant !== []) {
            ksort($variant);
            $suffix = '-c' . substr(md5(http_build_query($variant)), 0, 12) . $suffix;
        }

        $name = 'index';
        if (! empty($cfg['mobile']) && self::isMobile($ua)) {
            $name .= '-mobile';
        }
        if (self::isHttps($server, ! empty($cfg['trust_proxy']))) {
            $name .= '-https';
        }

        return self::dir((string) $cfg['cache_dir'], $host, $path) . $name . $suffix . '.html';
    }

    /** True for a shared copy keyed by a visitor-chosen cookie, query or search value. */
    public static function isVariant(string $file): bool
    {
        return preg_match('/-(?:c[0-9a-f]{12}|[0-9a-f]{32})\.html$/', $file) === 1;
    }

    /** True when $path lies in the cache tree of $canonical, so purging $canonical also clears it. */
    public static function within(string $path, string $canonical): bool
    {
        return str_starts_with(self::dir('', '', $path), self::dir('', '', $canonical));
    }

    /**
     * Allowlisted "Name: value" header lines, safe to store with a page and send again on a hit.
     *
     * @param array<int, mixed> $headers
     * @return array<int, string>
     */
    public static function replayable(array $headers): array
    {
        $keep = [];
        foreach ($headers as $header) {
            $header = (string) $header;
            $name   = strtolower(trim(strstr($header, ':', true) ?: ''));
            if (in_array($name, self::REPLAY_HEADERS, true) && strlen($header) <= 4096 && preg_match('/[\r\n\0]/', $header) !== 1) {
                $keep[] = $header;
            }
        }
        return array_slice($keep, 0, 20);
    }

    /**
     * True when an origin Vary header names only Accept-Encoding (the server compresses on output),
     * so one stored copy is right for everyone who gets it. Cookie and User-Agent are not covered:
     * the cache keys on a few configured cookies and on mobile or desktop only, so a page that
     * varies on the full value is never stored. "*" or a field such as Accept-Language is not either.
     */
    public static function varyCovered(string $header): bool
    {
        $known = ['', 'accept-encoding'];
        foreach (explode(',', strtolower(substr($header, (int) strpos($header, ':') + 1))) as $field) {
            if (! in_array(trim($field), $known, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Vary header for a cached copy: the origin's Vary values plus what this cache keys on
     * (cookies always, the user agent when mobile pages are cached apart), so a proxy or CDN
     * downstream never hands one visitor's variant to another.
     *
     * @param array<int, string> $replay Stored headers.
     * @param array<string, mixed> $cfg  Drop-in config.
     */
    public static function vary(array $replay, array $cfg): string
    {
        $fields = ['Cookie'];
        if (! empty($cfg['mobile'])) {
            $fields[] = 'User-Agent';
        }
        foreach ($replay as $header) {
            if (strtolower(trim((string) strstr($header, ':', true))) === 'vary') {
                $fields = array_merge($fields, array_map('trim', explode(',', substr($header, (int) strpos($header, ':') + 1))));
            }
        }
        $unique = [];
        foreach ($fields as $field) {
            if ($field !== '' && ! isset($unique[strtolower($field)])) {
                $unique[strtolower($field)] = $field;
            }
        }
        return 'Vary: ' . implode(', ', $unique);
    }

    /**
     * First line of a cache file that carries replayable headers ("" when there are none).
     *
     * @param array<int, mixed> $headers
     */
    public static function headerLine(array $headers): string
    {
        $headers = self::replayable($headers);
        return $headers === [] ? '' : '<!--rapida-headers ' . base64_encode((string) json_encode($headers)) . " -->\n";
    }

    /** @return array<int, string>|null Headers stored on the line, or null when it is not a header line. */
    public static function parseHeaderLine(string $line): ?array
    {
        if (preg_match('#^<!--rapida-headers ([A-Za-z0-9+/=]+) -->\n?$#', $line, $m) !== 1) {
            return null;
        }
        return self::replayable((array) json_decode((string) base64_decode($m[1], true), true));
    }

    /** Cache directory for a host and URL path, with a trailing slash. */
    public static function dir(string $cacheDir, string $host, string $path): string
    {
        // Browsers send %C5%82, WordPress permalinks hold %c5%82: one spelling so purge finds the file.
        $path = trim((string) preg_replace_callback('/%[0-9a-f]{2}/i', static fn (array $m): string => strtolower($m[0]), $path), '/');
        return rtrim($cacheDir, '/') . '/' . $host . '/' . ($path === '' ? '' : $path . '/');
    }

    /** Lower-cased host with ":" replaced, or null when it is not a plain host name. */
    public static function host(string $host): ?string
    {
        $host = strtolower($host);
        return preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host) === 1 && ! str_contains($host, '..')
            ? str_replace(':', '_', $host)
            : null;
    }

    public static function isMobile(string $ua): bool
    {
        // Phones only: tablets get the desktop cache, as configured on every site we run.
        return preg_match('/Mobile|iPhone|iPod|Android.*Mobile|Opera Mini|Opera Mobi|BlackBerry|IEMobile|Windows Phone/i', $ua) === 1
            && preg_match('/iPad|Tablet/i', $ua) !== 1;
    }

    /**
     * Anyone can send X-Forwarded-Proto, and it decides which of the two copies a page is stored as,
     * so it counts only where the site says it sits behind a proxy it trusts.
     *
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server, bool $trustProxy = false): bool
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || ($server['SERVER_PORT'] ?? '') === '443'
            || ($trustProxy && strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    }

    private static function bypass(?string &$reason, string $why): ?string
    {
        $reason = $why;
        return null;
    }

    private static function safePath(string $path): bool
    {
        return ! str_contains($path, '..') && ! str_contains($path, "\0") && ! str_contains($path, '\\')
            && preg_match('#^/[^\s<>"\']*$#', $path) === 1;
    }

    /**
     * "" when the query is empty or only tracking params, "-<hash>" for allowed cached params,
     * null when any other param is present (bypass).
     *
     * @param array<int, string> $cacheQuery
     * @param array<int, string> $ignored
     */
    private static function querySuffix(string $query, array $cacheQuery, array $ignored): ?string
    {
        if ($query === '') {
            return '';
        }
        parse_str($query, $params);
        $kept = [];
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (in_array($key, $ignored, true) || self::startsWithAny($key, self::IGNORED_QUERY_PREFIX)) {
                continue;
            }
            if (! in_array($key, $cacheQuery, true) || ! is_scalar($value)) {
                return null;
            }
            if ($key === 's' && preg_match('/^[\p{L}\p{N} -]{1,100}$/u', (string) $value) !== 1) {
                return null;
            }
            $kept[$key] = (string) $value;
        }
        if ($kept === []) {
            return '';
        }
        ksort($kept);
        return '-' . md5(http_build_query($kept));
    }

    /** @param array<int, string> $prefixes */
    private static function startsWithAny(string $subject, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($subject, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True when an entry matches the URL path as sent, or, for an entry typed with non-ASCII
     * letters, with those letters decoded: a browser sends /ksi%C4%85%C5%BCka/ for /książka/.
     * ASCII entries and ASCII escapes such as %2F keep their meaning.
     *
     * @param array<int, string> $patterns
     */
    private static function matchesPath(string $path, array $patterns): bool
    {
        if (self::matchesAny($path, $patterns)) {
            return true;
        }
        $decoded = (string) preg_replace_callback('/%[89a-f][0-9a-f]/i', static fn (array $m): string => rawurldecode($m[0]), $path);
        return $decoded !== $path && self::matchesAny($decoded, array_filter(
            $patterns,
            static fn ($p): bool => preg_match('/[\x80-\xff]/', (string) $p) === 1
        ));
    }

    /** @param array<int, string> $patterns */
    private static function matchesAny(string $subject, array $patterns, bool $anchored = false): bool
    {
        $patterns = array_filter(array_map('strval', $patterns), static fn (string $p): bool => $p !== '');
        if ($patterns === []) {
            return false;
        }
        $regex = '#' . ($anchored ? '^(?:' : '(?:') . implode('|', array_map(
            static fn (string $p): string => str_replace('#', '\#', $p),
            $patterns
        )) . ')#i';
        // A broken pattern from settings counts as a match: bypassing is the safe side.
        return @preg_match($regex, $subject) !== 0;
    }
}
