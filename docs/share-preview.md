# Share Preview

Shareable links to unpublished posts, pages and custom post types. Anyone with
the link sees the draft rendered by the live theme, without logging in. Each
link has its own expiry (or none) and can be turned off at any time.

Enabled by the **Share Preview** tweak (`inc/tweaks/share-preview.php`, Site
area, Content section, option `ddwpt_share_preview_enabled`). The module is
`DDWPTweaks\Share_Preview` in `inc/share-preview/class-share-preview.php`;
admin JS and CSS are `assets/js/share-preview.js` and
`assets/css/share-preview.css`. Tests: `php tests/share-preview/run.php` (no
WordPress needed).

Folded in from the standalone **Share Preview** plugin (Pixite, 1.3.0). Its
own GitHub updater and plugin header were dropped: the toolkit's update flow
covers it.

## Using it

- **Editor box** (side, on every enabled post type except published posts):
  create a link with an expiry (1 to 90 days, never, or a picked date that
  runs to the end of that day in the site's time zone), copy or open it,
  change the expiry, make a new link (the old one stops working) or turn it
  off.
- **Shared previews list**: a nested page on the toolkit settings page
  (`Tools → WP Toolkit`, `#site/share-preview-links`), linked from the card.
  Lists every post holding a link in any status or type, including links that
  are inactive because the post type is off, so any leftover can be turned
  off. There is no separate Tools page any more.
- Drafts with an active link get a "Shared preview" post state in list tables.

Links look like `/preview/post-slug-code`, or `?sp=post-slug-code` with plain
permalinks. Only the 12-character code matters; the slug is cosmetic, so links
survive slug changes. Once the post is published the link 302-redirects to the
live permalink.

## Settings

| Setting | Option | Notes |
|---|---|---|
| Post types | `ddwpt_share_preview_post_types` | JSON list. Defaults to every viewable type except media. Turning a type off revokes its links. |
| Link address | `ddwpt_share_preview_base` | Defaults to `preview`. Changing it (or toggling the tweak) deletes `rewrite_rules` so WordPress rebuilds them, and changes every existing link. |
| Default expiry | `ddwpt_share_preview_default_days` | `'1'` to `'365'` or `'never'`. |

## Drop-in replacement for the standalone plugin

Kept as-is, so existing links and site code keep working:

| Kept | Why |
|---|---|
| Meta keys `_share_preview_token`, `_share_preview_expires`, `_share_preview_published_code`, `_share_preview_post_id` | Every existing link lives in them |
| Query var `sp`, rewrite rules under the same base | The link URLs |
| Filters `share_preview_post_types`, `share_preview_link`; action `share_preview_show` | Site code |
| AJAX action and nonce `share_preview`, script/style handle `share-preview`, JS global `sharePreview`, `.sp-*` classes | Custom admin code and CSS |

**Settings migration.** The plugin kept its settings in one array option,
`share_preview_settings` (`post_types`, `default_days` with `0` for never,
`base`). The first time the tweak file loads without the plugin active, it
copies those into the toolkit options, switches the tweak on and deletes
`rewrite_rules`, then sets `ddwpt_share_preview_migrated`. The legacy option
is left in place.

**Both active at once.** The plugin declares a global `Share_Preview` class.
While it exists the toolkit copy stays idle and the card says so. Deactivating
the plugin (`deactivated_plugin`, matched against the class's file) clears the
migrated flag and shows a one-time notice, so the next request migrates its
current settings and takes over.

**One-off tidy-up.** The same migration step runs `Share_Preview::clean_up_meta()`:
link meta on posts that don't own it (copies) is deleted, and live tokens on
trashed, private or published posts are retired, so none of them come back.

## Behaviour notes (fixes over the plugin's 1.3.0)

1. **"Never expires" on first save.** WordPress sanitizes a new option twice
   (core #21989). `sanitize_days()` accepts its own output, so `never` stays
   `never` instead of becoming 1 day.
2. **Copied meta.** Duplicate Post (incl. Rewrite & Republish), WPML and
   Polylang sync and clone tools copy custom fields. Three layers:
   - `add_post_metadata` / `update_post_metadata` refuse any write of the four
     meta keys that the module didn't make itself (`write_meta()` sets a flag).
     This catches every tool that goes through the meta API.
   - The keys are added to `duplicate_post_excludelist_filter` and removed
     from `pll_copy_post_metas`.
   - A copy written straight to the database still fails `owns_link()`
     (`_share_preview_post_id` names the original), and `find_post_by_code()`
     refuses a code that more than one post owns.
3. **Links coming back to life.** Any status change out of
   `draft`/`pending`/`future` retires the link (publish keeps the code only for
   the redirect; trash forgets it). Turning a post type off revokes its links.
   The `revoke` AJAX op skips the shareable check, and the box offers
   "Turn off link" on a non-shareable post that still holds one.
4. **Capability.** Creating, re-timing or regenerating a link takes the post
   type's `publish_posts` capability, not only `edit_post`. Filter:
   `share_preview_capability` (`$cap, WP_Post $post`). Contributors see an
   existing link and can turn it off, but can't make one.
5. **Faked `publish` status.** During a preview, `post_link`, `page_link` and
   `post_type_link` return the preview URL for that post (so og:url and share
   buttons don't point at a broken or future URL), canonical and shortlink
   output is removed, SEO plugins get noindex/nofollow (Yoast `wpseo_robots`
   and `wpseo_robots_array`, Rank Math, AIOSEO, SEOPress), and
   `comments_open` / `pings_open` are false for it.
6. **Page caches.** See below.
7. **Rewrite rules on deactivation.** The toolkit's deactivation hook deletes
   `rewrite_rules` instead of flushing (a flush writes back rules added on
   `init` of the same request). Toggling the tweak does the same.
8. **Block editor.** Meta boxes aren't re-rendered on save, so the JS
   subscribes to `core/editor` and, when a non-autosave save finishes,
   re-fetches each box with the `render` AJAX op.

## Page caching

A cached preview outlives turning the link off or its expiry. Every preview
request (and the error pages) sends `nocache_headers()`, defines
`DONOTCACHEPAGE`, fires `litespeed_control_set_nocache`, and adds
`/{base}/(.*)` to WP Rocket's `rocket_cache_reject_uri`. That covers most
caching plugins.

It doesn't cover caches that ignore origin headers: Cloudflare "Cache
Everything" rules and some host-level caches. **Exclude `/preview/*` (or your
base) from page caching there.** The settings card detects common cache
plugins and hosts (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed,
FlyingPress, WP Fastest Cache, Breeze, Hummingbird, Cache Enabler, SiteGround,
Cloudflare plugin or a `CF-Ray` header, Kinsta, WP Engine) and shows a
warning on the Link address field when it finds one. The list is
`Share_Preview::PAGE_CACHES`.
