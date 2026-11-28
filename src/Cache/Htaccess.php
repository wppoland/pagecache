<?php
/**
 * Apache rules between "# BEGIN Rapida" markers in the site .htaccess: browser caching, gzip,
 * cross-origin fonts. Written on activation and settings save, removed on deactivation. Servers
 * without .htaccess (nginx) are left alone. The rules are modelled on WP Rocket's (WP Media,
 * GPL-2.0-or-later).
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Cache;

use Rapida\Settings;

defined('ABSPATH') || exit;

final class Htaccess
{
    private const MARKER = 'Rapida';

    /** @return array<int, string> */
    public static function rules(): array
    {
        return [
            '<IfModule mod_mime.c>',
            '    AddType font/woff2 .woff2',
            '    AddType font/woff .woff',
            '    AddType font/ttf .ttf',
            '    AddType image/avif .avif',
            '    AddType image/webp .webp',
            '</IfModule>',
            '<IfModule mod_deflate.c>',
            '    AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml application/xml application/javascript text/javascript application/json image/svg+xml font/ttf font/otf application/rss+xml',
            '</IfModule>',
            '<IfModule mod_expires.c>',
            '    ExpiresActive On',
            '    ExpiresDefault "access plus 1 month"',
            '    ExpiresByType text/html "access plus 0 seconds"',
            '    ExpiresByType application/json "access plus 0 seconds"',
            '    ExpiresByType application/xml "access plus 0 seconds"',
            '    ExpiresByType text/css "access plus 1 year"',
            '    ExpiresByType application/javascript "access plus 1 year"',
            '    ExpiresByType text/javascript "access plus 1 year"',
            '    ExpiresByType image/jpeg "access plus 4 months"',
            '    ExpiresByType image/png "access plus 4 months"',
            '    ExpiresByType image/gif "access plus 4 months"',
            '    ExpiresByType image/webp "access plus 4 months"',
            '    ExpiresByType image/avif "access plus 4 months"',
            '    ExpiresByType image/svg+xml "access plus 4 months"',
            '    ExpiresByType image/x-icon "access plus 1 year"',
            '    ExpiresByType video/mp4 "access plus 4 months"',
            '    ExpiresByType font/woff2 "access plus 1 year"',
            '    ExpiresByType font/woff "access plus 1 year"',
            '    ExpiresByType font/ttf "access plus 1 year"',
            '</IfModule>',
            '<IfModule mod_headers.c>',
            '    <FilesMatch "\.(woff2?|ttf|otf|eot|svg)$">',
            '        Header set Access-Control-Allow-Origin "*"',
            '    </FilesMatch>',
            '    <FilesMatch "\.(css|js)$">',
            '        Header set Cache-Control "public, max-age=31536000, immutable"',
            '    </FilesMatch>',
            '</IfModule>',
            'FileETag None',
        ];
    }

    public static function write(): void
    {
        self::put(Settings::on('htaccess_rules') ? self::rules() : []);
    }

    /** Drops the whole block, markers included (insert_with_markers() would keep empty markers). */
    public static function remove(): void
    {
        // Not self::file(): WP-CLI does not know the web server, and the block must go on any deactivation.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $file = get_home_path() . '.htaccess';
        if (! is_file($file) || ! is_writable($file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
            return;
        }
        $contents = (string) file_get_contents($file);
        $cleaned  = (string) preg_replace('/\R?# BEGIN ' . self::MARKER . '\R.*?# END ' . self::MARKER . '\R?/s', "\n", $contents);
        if ($cleaned !== $contents) {
            file_put_contents($file, ltrim($cleaned, "\n"), LOCK_EX);
        }
    }

    /** @param array<int, string> $lines */
    private static function put(array $lines): void
    {
        $file = self::file();
        if ($file === null) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        insert_with_markers($file, self::MARKER, $lines);
    }

    /** The site .htaccess on Apache/LiteSpeed when it exists and is writable, else null. */
    private static function file(): ?string
    {
        global $is_apache;
        if (empty($is_apache)) {
            return null;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $file = get_home_path() . '.htaccess';
        // insert_with_markers() creates the file when it is missing, as WordPress does for its own rules.
        return is_file($file) ? (is_writable($file) ? $file : null) : (is_writable(dirname($file)) ? $file : null); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cache files are read by the drop-in before WordPress loads, so they are handled with plain PHP file functions.
    }
}
