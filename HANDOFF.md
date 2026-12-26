# HANDOFF: Rapida FREE (wp.org edition)

## Goal
Rapida FREE on wordpress.org (slug rapida). MVP first, full FREE set after approval. Plan: plogins docs/plans/rapida-free-2026-11-28.md.

## Current state
- 1.0.1 submitted; pended 2026-12-03 (AUTOPREREVIEW: name vs Rapid Cache, logged-in cache, generated PHP config, ob_start, multisite config).
- 1.0.2 fixes the technical points: PR #3 (fix/wporg-review-1), zip /tmp/submit/rapida-1.0.2.zip, Plugin Check 0, tests/phpstan/phpcs green, HIT/MISS/BYPASS checked on WP 7.1.5.
- Name/slug open: owner decides (new slug means new text domain).
- Local main has an unpushed commit staging glotpress-import translations (21 locales incl. ro, sv): not ours, left untouched, must not ship.
- Plugin Check 0 errors in folder `rapida`; tests: `for f in tests/*-test.php; do php $f; done`.

- 1.0.9 (2026-12-26, review 7, PR #16): WP_CACHE line goes after declare(strict_types=1); hits replay security headers (X-Frame-Options etc.). Zip /tmp/submit/rapida-1.0.9.zip. Runtime-tested on WP + PHP 8.3, WP_DEBUG: activation with strict_types wp-config, MISS/HIT, clean deactivation, empty debug.log. Header replay covered by unit test only.
- 1.0.8 (2026-12-22, PR #15): request path split by hand (parse_url rewrites the bytes of Polish letters on PHP 8.4+, two addresses could share one cache file), X-Forwarded-Proto only behind a trusted proxy (filter rapida_trust_forwarded_proto), the "another page cache plugin" notice re-checked before it is shown. Zip /tmp/submit/rapida-1.0.8.zip. Ported from paid rapida#58 and #62. Unit tests green, not runtime-tested.
- 1.0.7 (2026-12-21, review 6): origin Vary: Cookie or User-Agent is no longer covered, such pages are not stored. Zip /tmp/submit/rapida-1.0.7.zip; reply draft in Gmail. Not runtime-tested (Docker down), unit tests green.

## Next steps
1. Owner: paid Rapida release with `Update URI` before FREE goes live.
2. After approval: build the full FREE set on next (list in the plan, section 3).

## Rules that bite here
- Same identity as the paid plugin on purpose (namespace, option, drop-in marker). Never rename them.
- wp-env mounts this folder as `pagecache`; never run `wp plugin uninstall` there (deletes the checkout).
- In the container the site answers on 80, not 8995: preload tests need the apache Listen 8995 rig.
