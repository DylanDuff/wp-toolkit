# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

Modular WordPress admin plugin. Core concept: self-contained **tweaks** (PHP files in `inc/tweaks/`) that each define a settings form and a callback. The tweak loader wires everything together — no tweak touches the loader or UI code.

Admin-only apart from the custom Bricks elements in `inc/elements/` and the Zag Filters module in `inc/zag-filters/`, which enqueue frontend JS/CSS (and vendored runtimes) on pages that render them, and Share Preview (`inc/share-preview/`), which serves `/preview/*` links to drafts.

**Slug:** `wp-toolkit` | **Namespace:** `DDWPTweaks` | **Admin URL:** `Tools → WP Toolkit`

---

## Issue tracking

Work in progress, known gaps and follow-ups are tracked as **GitHub issues** on `DylanDuff/wp-toolkit` — not in a TODO file and not in code comments. File one rather than leaving a `TODO:` behind.

```bash
gh issue list
gh issue create --title "..." --label enhancement --body "..."
```

---

## Release

```bash
bash release.sh 1.2.3 "Changelog entry describing the change"
bash release.sh minor "First entry" "Second entry"   # patch|minor|major also accepted
```

Or, with no local `gh` login (agents included), start the **Release** workflow (`.github/workflows/release.yml`) with inputs `bump` and `changelog` (one entry per line): from the Actions tab, `gh workflow run release.yml -f bump=patch -f changelog="…"`, or the GitHub MCP `actions_run_trigger` tool. It runs this same script on a runner with the workflow's own token, so there is one release path, not two.

Run from a clean `main`. Bumps `Version:` in `plugin.php`, packages a ZIP, commits/pushes, creates a GitHub release with the ZIP as an asset. A changelog entry argument is required. `Version:` header in `plugin.php` is the single source of truth — read at runtime with `get_file_data()`, not a constant.

Only these paths are packaged: `plugin.php`, `assets/`, `inc/`, `plugin-update-checker/`.

---

## Architecture

### Entry Point
`plugin.php` — bootstraps the plugin, wires the update checker, requires core classes, and calls `Plugin::get_instance()`.

### Core Classes (`inc/`)
| File | Class | Role |
|---|---|---|
| `class-plugin.php` | `Plugin` | Admin menu, settings page render, asset enqueueing, AJAX export/import |
| `class-tweak-loader.php` | `Tweak_Loader` | Loads + validates tweaks, auto-prefixes option IDs, fires callbacks on `init` |
| `class-knowledge-base.php` | `Knowledge_Base` | Markdown-based KB; sidebar menu or dashboard panel mode |
| `class-bricks-tags.php` | `Bricks_Tags` | Registers string-valued Bricks dynamic tags (list + all three render filters) for tweaks |

### Tweaks (`inc/tweaks/`)

Each file returns a PHP array. Two tweak types exist:

**Standard tweak** — has settings fields and a callback that registers hooks:
```php
<?php
return [
    'id'       => 'ddwpt_my_tweak',
    'label'    => 'My Tweak',
    'tab'      => 'general',
    'settings' => [
        ['id' => 'enabled', 'type' => 'checkbox', 'label' => 'Enable', 'description' => '...'],
    ],
    'callback' => function ( $settings ) {
        if ( ! $settings['enabled'] ) return;
        // hook registrations here
    },
];
```

**Render-only tweak** — no settings, no callback; renders informational UI by calling `$plugin->render_info_card()`. Used for info panels that don't save any options:
```php
<?php
return [
    'id'     => 'ddwpt_my_info',
    'tab'    => 'ai',
    'render' => function ( \DDWPTweaks\Plugin $plugin ) {
        $plugin->render_info_card(
            'Title',
            'Optional description with <a href="#">links</a> allowed.',
            [
                ['label' => 'Field',      'html'  => '<code>some value</code>'],
                ['label' => 'Wide field', 'full'  => true, 'html' => '<table>...</table>'],
            ],
            ['label' => 'Active', 'class' => 'is-active'] // optional badge
        );
    },
];
```

`render_info_card()` signature: `(string $title, string $desc = '', array $fields = [], array $badge = [])`. Fields accept `label`+`html` for a two-column row, or `full => true`+`html` for a full-width block. Badge classes: `is-active`, `is-inactive`, `is-missing`.

Render tweaks appear after the save button in their tab. Settings tweaks get a save button above them; render tweaks get none.

**ID prefixing rule:** The loader auto-prefixes unprefixed setting IDs with the tweak's own `id`. So `ddwpt_my_tweak` + field `id: 'enabled'` → stored as `ddwpt_my_tweak_enabled`. The callback receives both the short key and the full key.

**ALLOWED_TWEAKS whitelist:** New tweak files must be added to the `ALLOWED_TWEAKS` constant in `class-tweak-loader.php` or they are silently ignored.

### Field Types
| Type | Storage | Notes |
|---|---|---|
| `checkbox` | `'1'` or `''` | Field with `id: 'enabled'` renders as card header toggle |
| `text` | string | — |
| `select` | string | Requires `options` array |
| `multiselect` | JSON array | — |
| `checkboxes` | JSON array | — |
| `media` | URL string | WP media picker |
| `sortable` | JSON `{order, hidden}` | jQuery UI Sortable; drag-to-reorder |
| `wysiwyg` | HTML string | TinyMCE |

### Custom field types

A tweak can define its own field type: render it on `ddwpt_render_field_{type}` (args `$field, $value, $field_id`; output a hidden input named `$field_id`) and give the setting a `sanitize` callable, which overrides the type-based sanitizer for both saving and import. `seo-schema.php` (`schema_templates`) is the example.

A setting with `'show_if' => ['other_field' => ['a', 'b']]` only shows while that sibling holds one of those values (see `docs/tweak-system.md`).

### Areas and sections
A tweak's `tab` is its **area** and `group` its **section** (presentation only; option keys never depend on them). Areas: `site → admin → content → builder → integrations → seo → ai → settings`, with sections, labels, icons and ledes in `Settings_Layout::AREAS` (`inc/class-settings-layout.php`). The `ai` area is always present. Tweaks also take `description` (one short line), `tags` (badges), `requires` (plugin names, hide the card while missing), `labs` (shown only with Experiments on), `abilities` (Read/Write chip rows), `pages` / a setting's `page` (nested pages) and `position`. See `docs/settings-layout.md`.

### Renaming an option key
Never rename a saved option key without a migration: add it to `Migrations::RENAMED_OPTIONS` and bump `Migrations::VERSION` (`inc/class-migrations.php`). Migrations run on `plugins_loaded` before tweaks load, and settings import translates old keys. See `docs/settings-layout.md#migrations`.

---

## Admin UI

- Settings page: `tools.php?page=ddwptweaks`
- Overview hub, flat area sidebar with search (`/` or Cmd/Ctrl+K), segmented section switcher and nested pages; each tweak = card. Hidden cards (Labs, missing plugin) stay in the form so saving keeps their values
- `_enabled` checkbox field on a tweak drives the card header toggle
- JS lives in `assets/js/settings.js` (jQuery + vanilla); CSS in `assets/css/settings.css`
- Icons: Lucide SVGs from `assets/icons/` inlined via `Plugin::inline_icon()`

### Export / Import
AJAX-based. Nonces: `ddwptweaks_export_nonce` / `ddwptweaks_import_nonce`. See `docs/settings-export-import.md`.

---

## ACF Integrations

Several tweaks register ACF options pages or field groups — guard with `class_exists('ACF')`.

**Filter timing:** ACF settings filters (e.g. `acf/settings/enable_acf_ai`) must fire before `acf/init`, which means they must be registered at file-load time (outside the `return []` array), not inside the callback. See `ai-acf-field-abilities.php` for the pattern:

```php
// Runs at plugins_loaded when the file is required — before acf/init.
if ( get_option('ddwpt_ai_acf_field_abilities_acf_native') ) {
    add_filter('acf/settings/enable_acf_ai', '__return_true');
}

return [ 'id' => 'ddwpt_ai_acf_field_abilities', ... ];
```

---

## AI & MCP area (`inc/tweaks/ai-mcp-info.php`)

Render-only tweak that draws the AI setup card at the top of the area (MCP Adapter status, live ability counts from `Plugin::get_ability_summary()`, a checklist, and the endpoint and client config once `mcp-adapter` is active) and owns the Registered Abilities nested page (every `wp_get_abilities()` entry with namespace filter and search). Ability tweaks below it declare an `abilities` list so their cards show Read/Write chip rows; keep it in step with what the file registers.

**WordPress Abilities API** (`wp_get_abilities()`, requires WP 6.9+): returns an array of `WP_Ability` objects. Access data via getter methods — **not** properties:
- `$ability->get_name()`
- `$ability->get_label()`
- `$ability->get_description()`
- `$ability->get_category()`

### Registering abilities (`inc/tweaks/ai-site-instructions.php` pattern)

Abilities must be registered on `wp_abilities_api_init` (not `init`). The correct pattern is to hook at file-load time and check the saved option — the same approach used for ACF filters:

```php
// Runs at plugins_loaded when the file is required — before wp_abilities_api_init fires.
if (get_option('ddwpt_my_tweak_enabled')) {
    add_action('wp_abilities_api_init', static function () {
        wp_register_ability('wp-toolkit/my-ability', [
            'label'               => 'My Ability',
            'description'         => 'What this ability does.',
            'category'            => 'site',     // core categories: 'site', 'user'
            'input_schema'        => [            // required even for no-arg abilities — see docs/ai-abilities.md
                'type'                 => ['object', 'null'],
                'properties'           => [],
                'additionalProperties' => false,
            ],
            'output_schema'       => ['type' => 'string', 'description' => '...'],
            'execute_callback'    => static function () { return '...'; },
            'permission_callback' => static function () { return current_user_can('read'); },
            'meta'                => [
                'show_in_rest' => true,
                'mcp'          => ['public' => true], // required or mcp-adapter silently excludes it from tool discovery
            ],
        ]);
    });
}
```

Ability names must match `/^[a-z0-9-]+\/[a-z0-9-]+$/`. Categories must be registered on `wp_abilities_api_categories_init` before use; core provides `site` and `user`. The tweak `callback` can be a no-op when registration is handled at file-load time.

**`meta.mcp.public` and `input_schema` are both easy to forget and fail silently** (the ability just never shows up as an MCP tool, or errors out on empty-arg calls). See `docs/ai-abilities.md` for why, plus the full pattern used by the content abilities in `ai-content-abilities.php`.

---

## Bricks Builder Integrations

Tweaks under the `bricks` tab. Custom Bricks elements live in `inc/elements/` as classes; companion JS in `elements/js/`, vendored third-party runtimes in `elements/js/vendor/`. All Bricks code must guard with `defined('BRICKS_VERSION')`.

Two builder behaviours are undocumented upstream and fail silently — see `docs/bricks-elements.md`:

- **`public $scripts = ['myInitFn']`** is the only way element JS re-runs after a builder re-render. A `<script>` emitted from `render()` works on the frontend and is inert in the canvas.
- **A control with a `css` key does not trigger a re-render** (stylesheet is patched in place), so `$scripts` won't fire for it. Controls that change a JS runtime option must therefore *not* declare `css`. `'rerender' => true` forces one either way.

Bricks builds `Setup::$control_options` on `init` before tweak callbacks run, so `bricks/setup/control_options` filters must be added at file-load time (same pattern as the ACF filters below). `bricks-term-order.php` is the example: it adds `term_order` to `termsOrderBy` for term query loops.

Simple string-valued dynamic tags go through `\DDWPTweaks\Bricks_Tags::register()` rather than hand-wired filters (`bricks-dynamic-tags.php`, `linked-author.php`); see `docs/bricks-builder-tweaks.md`.

### Zag Filters (`inc/zag-filters/`, `inc/tweaks/bricks-zag-filters.php`)

Seven Zag.js query filter elements folded in from the standalone "Zag Filters for Bricks" plugin. **Drop-in replacement:** element names (`zag-*`), element setting keys, the `Zag` PHP namespace, hooks, handles and CSS/data attributes are deliberately unchanged, so never rename them. The tweak loads `bootstrap.php` at file-load time only when `ZAG_FILE` is undefined (standalone plugin inactive), and deactivating the standalone plugin switches the tweak on. Frontend source is `src/zag-filters/`, built to the committed `inc/zag-filters/assets/zag-filters.js` with `pnpm build`; `release.sh` refuses a stale bundle. Tests: `pnpm test`. Read `docs/zag-filters/README.md` before touching the query bridge: it impersonates native Bricks filter elements and is the most fragile code in the plugin.

Third-party runtimes are vendored or CDN-loaded per element, deliberately: vendor when nothing users author depends on the version (Embla), stay on a CDN when the runtime must track upstream export formats (Rive, Unicorn Studio, Mapbox). Always pin an exact version.

---

## Structured Data (`inc/seo/`, `inc/tweaks/seo-schema.php`)

SEO tab (moved out of Experimental in 1.5.19; option names unchanged). Per-post-type JSON-LD templates with Bricks-style `{tag:filter|arg @fallback:'x'}` tokens (`Schema_Syntax`; the earlier `{{source|transform:arg}}` form still renders and the editor migrates it on load), edited in one editor with Visual, JSON and Preview modes plus presets. The template JSON is the only stored format; Visual mode is a view onto it. MCP agents read and write templates through `ai-schema-abilities.php` (in the AI & MCP area), which reuses `seo_schema_save_template()` and `seo_schema_preview()`. See `docs/seo-schema.md` before touching the renderer or editor. Renderer tests run without WordPress: `php tests/schema/run.php` (stubs in `tests/schema/bootstrap.php`; add a `test-*.php` file per area).

---

## Share Preview (`inc/share-preview/`, `inc/tweaks/share-preview.php`)

Expiring preview links for drafts, folded in from the standalone "Share Preview" plugin. Meta keys (`_share_preview_*`), the `sp` query var, hooks, the `share_preview` AJAX action and the `share-preview` handle are unchanged, so never rename them. The tweak idles while the plugin's global `Share_Preview` class exists, and migrates `share_preview_settings` once it is gone. All link meta writes go through `Share_Preview::write_meta()`: other writes of those keys are refused, which is what keeps copied posts from sharing a link. Tests: `php tests/share-preview/run.php`. See `docs/share-preview.md`.

---

## Post Type Switcher (`inc/post-type-switcher/`, `inc/tweaks/post-type-switcher.php`)

Change a post's type from the classic editor, block editor, quick edit and bulk edit, inspired by JJJ's Post Type Switcher. Every UI goes through `Post_Type_Switcher::switch_type()`, which checks `targets_for()` (edit the post, publish both types, both enabled). Meta keys `pts_original_type` / `pts_previous_type` and the `post_type_after_switch` action are kept from the plugin, so never rename them. The tweak idles while the plugin's global `Post_Type_Switcher` class exists. See `docs/post-type-switcher.md`.

---

## Dependencies

| Dependency | Required | Notes |
|---|---|---|
| WordPress | Yes | 6.9+ recommended for AI tab abilities list |
| ACF PRO | No | Multiple tweaks; guard with `class_exists('ACF')` |
| Bricks Builder | No | 6+ tweaks; guard with `defined('BRICKS_VERSION')` |
| Redirection | No | AI redirect-management abilities; guard with `defined('REDIRECTION_VERSION')` |
| Fluent Forms | No | `fluentforms-mirror` CPT mirror; guard with `defined('FLUENTFORM')` |
| Shopify store | No | `acf-shopify-products` field types need a shop domain + Storefront API token; stands down while the standalone ACF Shopify Product Field plugin (`ASPF_PLUGIN_FILE`) is active |

`plugin-update-checker/` is vendored (YahnisElsts v5.6+). Do not remove.

---

## Knowledge Base (`inc/knowledge/`)

Markdown articles auto-discovered from the directory. `manifest.php` provides index metadata. Two display modes (toggled via the `knowledge-base` tweak): **Sidebar** (default) or **Dashboard** (replaces WP welcome panel). See `docs/knowledge-base.md`.

---

## Docs (`docs/`)

| File | Covers |
|---|---|
| `tweak-system.md` | Full tweak definition reference, all field types |
| `bricks-elements.md` | Custom element architecture, builder re-render rules, vendored vs CDN policy |
| `knowledge-base.md` | KB article authoring, display modes |
| `settings-export-import.md` | Export/import security and portability |
| `ai-abilities.md` | Registered AI abilities, MCP visibility gotchas, whitelist mechanism |
| `seo-schema.md` | Structured Data tweak: template tokens, transforms, directives, editor, SEO plugin conflicts |
| `fluent-forms-mirror.md` | Fluent Forms → `ff_form` CPT mirror for Bricks query loops and popups, sync triggers |
| `bricks-builder-tweaks.md` | `Bricks_Tags` helper, extra dynamic tags, WP Social Ninja review loop source, component property groups in Gutenberg, extra HTML tags |
| `linked-author.md` | Team member as post author: filters, `{linked_author:field}` tag |
| `settings-layout.md` | Settings page areas, sections, tweak layout keys, ability rows, nested pages, option key migrations |
| `acf-admin-screens.md` | ACF tab error highlighting, tidier term edit screens and left tabs on term screens |
| `zag-filters/` | Zag Filters elements: drop-in compatibility, filter impersonation, frontend, build; one file per element |
| `acf-site-options.md` | Site Options page fields, announcement bar timer mode (schedule window, gating, caching) |
| `acf-shopify-products.md` | Shopify Product(s) ACF field types, Storefront API client, Bricks loop tags, migration from the standalone plugin |
| `share-preview.md` | Share Preview links for drafts: drop-in compatibility with the standalone plugin, settings migration, copy guard, page caching |
| `post-type-switcher.md` | Post Type Switcher: switch paths (editor, block editor, quick/bulk edit), permissions, what a switch keeps, compatibility with JJJ's plugin |

Keep docs current when features change materially.
