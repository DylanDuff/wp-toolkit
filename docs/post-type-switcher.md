# Post Type Switcher

Change a post's type (post, page or any custom post type) from the classic
editor, the block editor, quick edit and bulk edit.

Enabled by the **Post Type Switcher** tweak (`inc/tweaks/post-type-switcher.php`,
Content model area, Tools section, option `ddwpt_post_type_switcher_enabled`).
The module is `DDWPTweaks\Post_Type_Switcher` in
`inc/post-type-switcher/class-post-type-switcher.php`. Assets:

| File | Loads on | Does |
|---|---|---|
| `assets/js/post-type-switcher.js` | `post.php`, `post-new.php`, `edit.php` | Classic editor Edit/OK/Cancel toggle; moves the quick and bulk edit fields into the inline edit rows |
| `assets/js/post-type-switcher-editor.js` | Block editor (`enqueue_block_editor_assets`) | Post type row in the Summary panel (`PluginPostStatusInfo`), no build step |
| `assets/css/post-type-switcher.css` | Both | Publish box icon, Summary row and popover |

Inspired by JJJ's [Post Type Switcher](https://github.com/JJJ/post-type-switcher)
(GPL), rewritten rather than copied: one switch path for every UI, vanilla JS
instead of a compiled bundle, and the fixes listed below.

## Using it

- **Classic editor:** "Post type: Page  Edit" in the Publish box. Pick a type,
  OK, then Update. The type changes as the post saves.
- **Block editor:** a Post type row in the Summary panel. Picking a type asks
  for confirmation, saves unsaved edits first (and stops if that save fails),
  switches over AJAX, then reloads the edit screen, which may open a different
  editor if the new type doesn't use the block editor.
- **Quick edit:** a Post type select in the right-hand column. After Update the
  row shows the post until the list reloads.
- **Bulk edit:** the same select with "No Change" as the default.

The control only shows when there is somewhere to switch to.

## Settings

| Setting | Option | Notes |
|---|---|---|
| Post types | `ddwpt_post_type_switcher_post_types` | JSON list. Posts of a ticked type can switch to any other ticked type. Defaults (on first `admin_init`) to every type with public pages, like the standalone plugin. |

The list offers every `show_ui` type except media, ACF's internal `acf-*` types
and WordPress internals (`wp_block`, `wp_template`, `wp_navigation` and so on).
`ddwpt_post_type_switcher_types` filters the final list.

## Permissions

A user can switch a post when they can `edit_post` it and can publish both
its current type and the new type (`cap->publish_posts`), and both types are
enabled. `Post_Type_Switcher::targets_for()` computes this once and every UI
and the save paths use it, so a hand-made request can't reach a type the UI
wouldn't offer.

## How a switch happens

Everything goes through `Post_Type_Switcher::switch_type($post_id, $type)`:

1. Checks the target against `targets_for()`.
2. Saves with `wp_update_post()` (not `set_post_type()`), so the slug is made
   unique within the new type and `save_post` listeners (caches, search
   indexes, ACF) see the change. A `$switching` flag stops our own
   `save_post` handler re-entering.
3. Drops `post_parent` when the new type isn't hierarchical or the parent
   isn't of the new type, so a page that becomes a post doesn't keep a page
   parent.
4. Records `pts_original_type` (first type, deleted once you switch back to
   it) and `pts_previous_type` (last type, deleted once you switch back).
5. Updates `_menu_item_object` on nav menu items that link to the post.
6. Fires `post_type_after_switch( $new_type, $old_type, $post_id )`.

**Form paths** (classic editor, quick edit, bulk edit) submit
`ddwpt_pts_post_type` and the `ddwpt_pts_nonce` nonce with the post. A
`save_post` handler at priority 99 (after ACF saves fields) switches only the
post the request is about: `post_ID` for the editor and quick edit, the
`post[]` list for bulk edit. Any other post saved in the same request is left
alone. Autosaves and revisions are ignored.

**Block editor** posts to `admin-ajax.php?action=ddwpt_switch_post_type`
(nonce `ddwpt_post_type_switcher`) and gets back the edit URL.

Quick and bulk edit fields print as `<template>`s on `admin_footer-edit.php`,
after footer scripts, so the script waits for `DOMContentLoaded`. Every row on
`edit.php` shares the screen's post type, so one template serves all rows.

## What stays and what doesn't

- Stays: ID, slug (unless the new type already uses it), content, status,
  author, dates, custom fields (ACF, Bricks data), featured image, comments.
- Term relationships stay in the database even when the new type doesn't use
  that taxonomy, so switching back restores them.
- Child posts are not switched. A page with children that becomes another type
  leaves its children pointing at a parent of another type.
- Attachments can't be switched, to or from.
- Permalinks change with the type (`/about/` → `/2026/12/about/`, say). No
  redirect is added; add one in Redirection if the old URL was live.

## Compatibility with the standalone plugin

Kept from JJJ's plugin so site code keeps working:

| Kept | Why |
|---|---|
| Meta keys `pts_original_type`, `pts_previous_type` | History of switched posts |
| Action `post_type_after_switch` with the same arguments | Site code and integrations |
| WPML translation sync | Translations switch with the post and `icl_translations.element_type` follows |

Not kept: the `pts_post_type_filter` and `pts_get_post_types_filter` filters
(the settings list replaces them), the `pts_allowed_pages` filter and the
hidden Type column on list tables.

Two differences in timing: the action fires after the post is saved (the
plugin fired it from `wp_insert_post_data` on form saves, before the save),
and the block editor saves unsaved edits before switching instead of
discarding them.

**While the standalone plugin is active** (its global `Post_Type_Switcher`
class exists) the tweak idles and its card says so, so a post isn't offered
two switchers. Deactivating the plugin turns the tweak on and shows a one-off
admin notice. The plugin had no settings, so there is nothing to migrate.
