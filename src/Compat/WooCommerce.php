<?php
/**
 * WooCommerce: a separate cache copy per geolocation hash (?v=) when the shop uses
 * "Geolocate (with page caching support)". Cart, checkout, account and cart cookies are handled
 * in Cache\DropIn, Cache\RequestKey and Cache\Writer; purging on stock and price in Cache\Purger.
 *
 * @package Rapida
 */

declare(strict_types=1);

namespace Rapida\Compat;

use Rapida\Cache\DropIn;
use Rapida\Contract\HasHooks;

defined('ABSPATH') || exit;

final class WooCommerce implements HasHooks
{
    public function registerHooks(): void
    {
        add_filter('rapida_cache_query_strings', [$this, 'geolocation']);
        add_action('update_option_woocommerce_default_customer_address', [DropIn::class, 'writeConfig']);
        // Cart, checkout and account paths go into the drop-in config, so it follows when they change.
        foreach (['woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id'] as $option) {
            add_action('update_option_' . $option, [DropIn::class, 'writeConfig']);
            add_action('add_option_' . $option, [DropIn::class, 'writeConfig']);
        }
    }

    /**
     * @param array<int, string> $params
     * @return array<int, string>
     */
    public function geolocation(array $params): array
    {
        if (get_option('woocommerce_default_customer_address') === 'geolocation_ajax') {
            $params[] = 'v';
        }
        return $params;
    }
}
