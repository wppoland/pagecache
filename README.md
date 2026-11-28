# Rapida

Page cache for WordPress and WooCommerce: a drop-in that serves stored pages before WordPress loads,
purging that follows content, stock and settings changes, sitemap preload and browser caching rules.

- **Plugin page:** https://plogins.com/rapida/
- **Author:** [WPPoland.com](https://wppoland.com)
- **WordPress.org contributor:** motylanogha

## Develop

```
composer install
for f in tests/*-test.php; do php "$f" || echo "FAIL $f"; done
composer cs && composer analyse
scripts/build-zip.sh
```
