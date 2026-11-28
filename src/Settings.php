<?php
/**
 * Settings under the option `rapida_settings`.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida;

defined('ABSPATH') || exit;

final class Settings
{
    public const OPTION = 'rapida_settings';

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        // Page cache.
        'cache_mobile'            => 1,
        'do_caching_mobile_files' => 1,
        'cache_logged_user'       => 0,
        'purge_cron_interval'     => 10,
        'purge_cron_unit'         => 'HOUR_IN_SECONDS',
        'cache_reject_uri'        => [],
        'cache_reject_cookies'    => [],
        'cache_reject_ua'         => [],
        'cache_query_strings'     => [],
        'cache_dynamic_cookies'   => [],
        'cache_mandatory_cookies' => [],
        'cache_search'            => 0,
        'cache_purge_pages'       => [],
        'htaccess_rules'          => 1,
        // Preload.
        'manual_preload'          => 1,
        'preload_excluded_uri'    => [],
        'preload_sitemaps'        => [],
        'preload_speed'           => 30,
        'preload_schedule'        => 'disable',
    ];

    /** Allowed values of the choice settings. */
    public const CHOICES = [
        'purge_cron_unit'  => ['HOUR_IN_SECONDS', 'MINUTE_IN_SECONDS', 'DAY_IN_SECONDS'],
        'preload_schedule' => ['disable', 'daily', 'weekly'],
    ];

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    /**
     * List-valued setting, passed through $filter when one is given.
     *
     * @return array<int, string>
     */
    public static function list(string $key, ?string $filter = null): array
    {
        $value = array_values(array_filter(array_map('strval', (array) self::get($key)), static fn (string $v): bool => $v !== ''));
        return $filter === null ? $value : (array) apply_filters($filter, $value); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- callers pass rapida_* filter names.
    }

    public static function on(string $key): bool
    {
        return ! empty(self::get($key));
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$cache ??= array_merge(self::DEFAULTS, (array) get_option(self::OPTION, []));
    }

    /**
     * Saves the known keys from $values. Keys this plugin does not know (an add-on's, or another
     * edition's) are kept as they are stored.
     *
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        update_option(self::OPTION, self::clean($values, (array) get_option(self::OPTION, [])));
        self::$cache = null;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function clean(array $values, array $stored): array
    {
        $clean = array_diff_key($stored, self::DEFAULTS);
        foreach (self::DEFAULTS as $key => $default) {
            $value = $values[$key] ?? (is_array($default) ? [] : (is_int($default) ? 0 : $default));
            if (is_array($default)) {
                // Not sanitize_text_field: it strips %xx, which encoded non-ASCII URL patterns need.
                $value       = is_array($value) ? $value : preg_split('/\R/', (string) $value);
                $clean[$key] = array_values(array_filter(array_map(static fn ($v): string => trim(wp_strip_all_tags((string) $v, true)), (array) $value), static fn (string $v): bool => $v !== ''));
            } elseif (is_int($default)) {
                $clean[$key] = max(0, (int) $value);
            } else {
                $value       = trim(sanitize_text_field((string) $value));
                $clean[$key] = in_array($value, self::CHOICES[$key] ?? [$value], true) ? $value : $default;
            }
        }
        return $clean;
    }

    public static function lifespan(): int
    {
        $units = ['MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400];
        return (int) self::get('purge_cron_interval') * ($units[strtoupper((string) self::get('purge_cron_unit'))] ?? 3600);
    }
}
