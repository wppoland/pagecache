=== Rapida - Page Cache and Preload ===
Contributors: motylanogha
Tags: cache, page cache, caching, performance, woocommerce
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Page cache served before WordPress loads, with sitemap preload, WooCommerce-safe purging and browser caching rules.

== Description ==

Rapida stores each page as a static HTML file and serves it from a small drop-in before WordPress loads. It keeps the cache correct when content, stock or settings change, and warms pages from the sitemap so the first visitor does not wait.

= Page cache =

* Works on Apache, LiteSpeed and nginx: pages are served by PHP from `wp-content/cache/rapida`, no server rules needed.
* A separate copy for phones when the theme prints different HTML on phones.
* Lifespan: cached pages are rebuilt after a set time, or kept until content changes.
* Never cache chosen URLs, cookies or browsers; cache chosen query parameters as separate copies; a copy per value of a chosen cookie (currency, language).
* Tracking parameters such as `utm_source`, `gclid` and `fbclid` are ignored, so ad traffic hits the cache.
* Every response carries an `X-Rapida-Cache` header: `HIT`, `MISS` or `BYPASS` with the reason.

= WooCommerce =

* Cart, checkout and account pages are never cached, and visitors with something in the cart or a shop session always get a fresh page.
* A stock quantity change clears the product page; a change between in stock and out of stock also clears its categories and the shop page.
* Product and variation saves clear the product, its categories and the pages that list it.
* With "Geolocate (with page caching support)" each location hash gets its own copy.

= Clearing the cache =

* A saved post clears its page, the home page, its archives, terms, author, date archives and the previous and next post. Unpublishing or a new address also clears the old one.
* Menus, widgets, the theme, the customizer and site-wide settings clear everything.
* Extra URLs to clear with every post change, with `(.*)` patterns.
* "Clear cache" and "Clear this page" in the admin bar.

= Preload =

* After a full clear and when pages expire, the site is warmed from its sitemap (WordPress, Yoast SEO and Rank Math sitemaps are found automatically), or from the home page links when there is no sitemap.
* Pages that were cached before a clear are warmed first.
* Set the pages per minute; warming pauses while the server is busy. Daily or weekly re-warm, status and a stop button.

= Browser caching =

* On Apache and LiteSpeed a marked block in `.htaccess` sets browser cache lifetimes and compression for static files. It is removed when Rapida is deactivated.

= WP-CLI =

* `wp rapida purge [--url=<url>]`, `wp rapida preload [--stop]`, `wp rapida config`, `wp rapida status`.

Rapida does not connect to any external service and sends no data anywhere.

== Installation ==

1. Deactivate any other page cache plugin first. Rapida will not activate next to WP Rocket.
2. Install and activate Rapida. It writes `wp-content/advanced-cache.php` and adds `define( 'WP_CACHE', true );` to `wp-config.php`.
3. Open Settings, Rapida. Load a page in a private window twice and look for `X-Rapida-Cache: HIT` in the response headers.

If `wp-config.php` is not writable, add `define( 'WP_CACHE', true );` to it yourself; the settings screen says so.

== Frequently Asked Questions ==

= Why does a page show BYPASS? =

The header names the reason: `cookie` (logged in, cart or session cookie), `query` (a query parameter that is not cached), `uri` (an excluded URL), `woocommerce` (cart, checkout or account) and so on. Add `?norapida` to a URL to see the page without Rapida.

= Does it work with Redis or another object cache? =

Yes. Rapida never writes `object-cache.php` and never flushes the object cache when it clears pages.

= Can I run it together with another page cache plugin? =

No. Two plugins cannot share `advanced-cache.php`. Rapida refuses to activate while WP Rocket is active and does not overwrite a drop-in that belongs to another plugin.

= How do I clear the cache from my own code? =

`do_action( 'rapida_purge_cache' );` clears the whole cache at the end of the request.

= What is removed when I deactivate or delete it? =

Deactivation removes Rapida's drop-in, its `WP_CACHE` line, its `.htaccess` block, the cached pages and its scheduled tasks. Deleting the plugin also removes its settings. Nothing that belongs to another plugin is touched.

== Changelog ==

= 1.0.2 =
* Logged-in visitors always get a fresh page; the cache is for anonymous visitors only.
* Settings for the cache are stored as data under wp-content/cache/rapida, one file per site, so subdirectory sites keep their own.
* The page is captured through the WordPress 6.9 template output buffer. Requires WordPress 6.9.

= 1.0.1 =
* First release: page cache, WooCommerce-safe clearing, sitemap preload, browser caching rules and WP-CLI commands.
