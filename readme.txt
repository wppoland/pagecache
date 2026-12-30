=== Rapida - Page Cache ===
Contributors: motylanogha
Tags: cache, page cache, caching, performance, woocommerce
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free page cache for WordPress and WooCommerce: any web server, carts never cached, pages cleared when stock changes. No ads, no account.

== Description ==

Rapida stores each page as a static HTML file and serves it from a small drop-in before WordPress loads. It keeps the cache correct when content, stock or settings change.

It does one job, the page cache, on one settings screen. Turn it on and pages are cached; the shop parts that must stay live stay live.

= Rapida compared with other cache plugins =

Each point was checked against the other plugin's own WordPress.org description in December 2026.

* **Works on any web server.** In LiteSpeed Cache, page caching is a LiteSpeed Exclusive feature: it needs a LiteSpeed web server or QUIC.cloud. Rapida caches on Apache, LiteSpeed and nginx, with no server rules to add.
* **A phone copy at no cost.** WP Fastest Cache lists Mobile Cache among its premium features. In Rapida a separate copy for phones is a free setting.
* **Ad and newsletter traffic is served from the cache.** The WP Super Cache FAQ says `utm_source` query strings stop pages being supercached. Rapida ignores `utm_*`, `gclid`, `fbclid` and other tracking parameters when it picks the cached copy, so a visitor from a campaign gets the fast page.
* **Free, not a trial.** WP Rocket has no free edition and is not on WordPress.org. Rapida's page cache is free with no time limit and no locked settings.
* **Less to set up.** W3 Total Cache combines page, object and browser caching, minification and CDN settings in one plugin. Rapida does only the page cache, so a shop owner has a handful of settings instead of many screens.
* **Easy to check.** Every response carries an `X-Rapida-Cache` header: `HIT`, `MISS`, or `BYPASS` with the reason, so you can see why a page was not cached without a debug plugin.

= Built for WooCommerce shops =

* Cart, checkout and account pages are never cached.
* A shopper with something in the cart always gets a fresh page.
* A stock change clears the product page, and a change between in stock and out of stock also clears its categories and the shop page, so nobody sees "in stock" on a sold-out product.
* Product and variation saves clear the product, its categories and the pages that list it.
* Each "Geolocate (with page caching support)" location gets its own copy, so prices and taxes stay right per country.

= Page cache =

* Works on Apache, LiteSpeed and nginx: pages are served by PHP from a folder with a random name under `wp-content/cache/rapida`, no server rules needed.
* A separate copy for phones when the theme prints different HTML on phones.
* Lifespan: cached pages are rebuilt after a set time, or kept until content changes.
* Never cache chosen URLs, cookies or browsers; cache chosen query parameters as separate copies; a copy per value of a chosen cookie (currency, language).
* Tracking parameters such as `utm_source`, `gclid` and `fbclid` are ignored, so ad traffic hits the cache.
* Every response carries an `X-Rapida-Cache` header: `HIT`, `MISS` or `BYPASS` with the reason.

= Clearing the cache =

* A saved post clears its page, the home page, its archives, terms, author, date archives and the previous and next post. Unpublishing or a new address also clears the old one.
* Menus, widgets, the theme, the customizer and site-wide settings clear everything.
* Extra URLs to clear with every post change, with `(.*)` patterns.
* "Clear cache" and "Clear this page" in the admin bar.

Rapida does not connect to any external service and sends no data anywhere.

== Installation ==

1. Deactivate any other page cache plugin first. Rapida will not activate next to WP Rocket.
2. Install and activate Rapida. It writes `wp-content/advanced-cache.php` and adds `define( 'WP_CACHE', true );` to `wp-config.php`.
3. Open Settings, Rapida. Load a page in a private window twice and look for `X-Rapida-Cache: HIT` in the response headers.

If `wp-config.php` is not writable, add `define( 'WP_CACHE', true );` to it yourself; the settings screen says so.

== Frequently Asked Questions ==

= Why does a page show BYPASS? =

The header names the reason: `cookie` (logged in, cart or session cookie), `auth` (HTTP authentication), `query` (a query parameter that is not cached), `uri` (an excluded URL), `woocommerce` (cart, checkout or account) and so on. Add `?norapida` to a URL to see the page without Rapida.

= Does it work with Redis or another object cache? =

Yes. Rapida never writes `object-cache.php` and never flushes the object cache when it clears pages.

= Does it work on multisite? =

No. Rapida is for single-site WordPress and does not activate on a multisite network.

= Can I run it together with another page cache plugin? =

No. Two plugins cannot share `advanced-cache.php`. Rapida refuses to activate while WP Rocket is active and does not overwrite a drop-in that belongs to another plugin.

= How do I clear the cache from my own code? =

`do_action( 'rapida_purge_cache' );` clears the whole cache at the end of the request.

= What is removed when I deactivate or delete it? =

Deactivation removes Rapida's drop-in, its `WP_CACHE` line, the cached pages and its scheduled task. Deleting the plugin also removes its settings. Nothing that belongs to another plugin is touched.

== Screenshots ==

1. Settings, Rapida: the cache status with the number of cached pages, the last clear and a Clear cache button.
2. Pages, browsers and cookies that are never cached, and query parameters and cookies that get their own copy.
3. The Rapida menu in the admin bar: clear the whole cache or only the page you are on.

== Changelog ==

= 1.0.12 =
* Readme: clearer description and a wider comparison with other cache plugins.

= 1.0.11 =
* Readme: how Rapida compares with other page cache plugins.

= 1.0.10 =
* Added: plugin directory icon, banners and screenshots.

= 1.0.9 =
* Fixed: when wp-config.php starts with `declare(strict_types=1);`, the WP_CACHE line is now written after it. Before, the site stopped loading on the next request.
* Fixed: a cached page now also replays the security headers the site sends, such as X-Frame-Options, X-Content-Type-Options, Referrer-Policy and Strict-Transport-Security.
* Fixed: a "never cache" address typed with Polish letters, such as `/książka/`, now also matches the encoded form that browsers send.

= 1.0.8 =
* Fixed: on PHP 8.4 and newer the request path was read with `parse_url()`, which rewrites the byte sequence behind letters such as "a with an ogonek". Two addresses differing only in such a letter could then share one cache file.
* Fixed: the scheme in a cache file name no longer follows an `X-Forwarded-Proto` header unless the site says it sits behind a proxy it trusts (filter `rapida_trust_forwarded_proto`). Anyone can send that header.
* Fixed: "Another page cache plugin is active" stayed on screen for up to a day after that plugin was deleted. The recorded error is re-checked before it is shown and goes as soon as its cause does.
* Fixed: a Polish letter such as "ą" in a list setting no longer breaks the entry into pieces. If a list of yours contains "ą", check it and save it again.

= 1.0.7 =
* Pages whose Vary names Cookie or User-Agent are no longer stored: the cache keys on a few configured cookies and on mobile or desktop only, so one copy could reach the wrong visitor.

= 1.0.6 =
* Cached pages keep the origin Cache-Control and Vary headers and always send Vary: Cookie (plus User-Agent when mobile pages are cached apart), so a proxy or CDN never mixes variants.
* Pages whose Vary names something the cache does not key on, or that send Cache-Control: no-cache, are not stored.

= 1.0.5 =
* Tested with WordPress 7.2.
* Requests with HTTP authentication (Basic, Bearer, Digest) are never served from or stored in the cache, as a page may be personalised by those credentials.

= 1.0.4 =
* Single-site only: Rapida does not activate on a multisite network and pauses itself if a site becomes one.

= 1.0.3 =
* Cached pages and the cache settings live in a folder with a random name, so no cached file has a guessable address.
* Pages sent with a Content-Security-Policy header are not cached, so a per-visitor nonce is never reused.
* Removed sitemap preload, the .htaccess browser caching rules and the WP-CLI commands.

= 1.0.2 =
* Logged-in visitors always get a fresh page; the cache is for anonymous visitors only.
* Settings for the cache are stored as data under wp-content/cache/rapida, one file per site, so subdirectory sites keep their own.
* The page is captured through the WordPress 6.9 template output buffer. Requires WordPress 6.9.

= 1.0.1 =
* First release: page cache, WooCommerce-safe clearing, sitemap preload, browser caching rules and WP-CLI commands.
