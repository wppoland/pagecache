# HANDOFF: Rapida FREE (wp.org edition)

## Goal
Rapida FREE on wordpress.org (slug rapida). MVP first, full FREE set after approval. Plan: plogins docs/plans/rapida-free-2026-11-28.md.

## Current state
- APPROVED and live on wp.org (slug rapida) since 1.0.9. 1.0.10 (PR feat/wporg-artwork) adds the listing artwork only: `.wordpress-org/` icon, banners, 3 screenshots, `blueprints/blueprint.json` (Live Preview), readme `== Screenshots ==`. No code change.
- Banner: rendered with a temp copy of plogins `scripts/screenshots/render-wporg-assets.mjs` plus a `rapida` CONFIG entry (accent #0b6e4f from paid Rapida admin.css, kicker "for WordPress"); the entry is not in the monorepo yet. Icon: the old dark-tile template with a page-and-bolt glyph, accent #10b981, drawn outside the generator (it no longer writes icons).
- Screenshots: real Settings > Rapida and the admin bar menu on WP 7.2, PHP 8.3, plain Docker on port 8994, 1.0.9 build. Cache checked there: MISS, HIT, BYPASS reason=search.
- Release: `cd ~/local/plogins && PLOGINS_PLUGINS_DIR=$HOME/local/plogins-plugins bash scripts/release/wporg-release.sh rapida`.
- Plugin Check 0 errors in folder `rapida`; tests: `for f in tests/*-test.php; do php $f; done`.
- Local main once had an unpushed commit staging glotpress-import translations (21 locales incl. ro, sv): not ours, must not ship.

## Next steps
1. Add the `rapida` entry to the monorepo banner generator so the banner can be re-rendered there.
2. Build the full FREE set on next (list in the plan, section 3).
3. Owner: paid Rapida release with `Update URI`.

## Rules that bite here
- Same identity as the paid plugin on purpose (namespace, option, drop-in marker). Never rename them.
- wp-env mounts this folder as `pagecache`; never run `wp plugin uninstall` there (deletes the checkout).
- In the container the site answers on 80, not 8995: preload tests need the apache Listen 8995 rig.
