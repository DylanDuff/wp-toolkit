<?php

namespace DDWPTweaks\Tweaks;

use DDWPTweaks\Share_Preview;

/*
 * Share Preview, folded in from the standalone "Share Preview" plugin.
 *
 * Loaded at file-load time (plugins_loaded), not in the callback: the module
 * adds its own init hooks (rewrite rules) and the callback runs on init. The
 * standalone plugin declares a global Share_Preview class, so its presence
 * tells us it is still active; it then owns the links and this copy idles.
 *
 * See docs/share-preview.md.
 */

require_once dirname(__DIR__) . '/share-preview/class-share-preview.php';

const SHARE_PREVIEW_MIGRATED = 'ddwpt_share_preview_migrated';

$ddwpt_sp_standalone = class_exists('Share_Preview', false);

/*
 * First load without the standalone plugin (or after handing over from it):
 * copy its settings so the link address, and every link, stays the same,
 * switch the tweak on, and tidy link data it could leave on copied, trashed
 * or private posts.
 */
if (!$ddwpt_sp_standalone && !get_option(SHARE_PREVIEW_MIGRATED)) {
    $legacy = get_option(Share_Preview::LEGACY_OPTION);

    if (is_array($legacy)) {
        if (isset($legacy['post_types'])) {
            update_option(Share_Preview::OPTION_TYPES, wp_json_encode(array_values((array) $legacy['post_types'])));
        }
        if (isset($legacy['default_days'])) {
            update_option(Share_Preview::OPTION_DAYS, Share_Preview::sanitize_days($legacy['default_days']));
        }
        if (isset($legacy['base'])) {
            update_option(Share_Preview::OPTION_BASE, Share_Preview::sanitize_base($legacy['base']));
        }
        update_option(Share_Preview::OPTION_ENABLED, '1');
        delete_option('rewrite_rules');
    }

    Share_Preview::clean_up_meta();
    update_option(SHARE_PREVIEW_MIGRATED, '1', false);
}

if (get_option(Share_Preview::OPTION_ENABLED) && !$ddwpt_sp_standalone) {
    Share_Preview::init();
}

// Hand over when the standalone plugin is deactivated: the next request migrates its settings.
if ($ddwpt_sp_standalone) {
    add_action('deactivated_plugin', static function ($plugin) {
        $file = (new \ReflectionClass('Share_Preview'))->getFileName();
        if ($file && $plugin === plugin_basename($file)) {
            delete_option(SHARE_PREVIEW_MIGRATED);
            set_transient('ddwpt_share_preview_handover', 1, HOUR_IN_SECONDS);
        }
    });
}

add_action('admin_notices', static function () {
    if (!current_user_can('manage_options') || !get_transient('ddwpt_share_preview_handover')) {
        return;
    }
    delete_transient('ddwpt_share_preview_handover');
    echo '<div class="notice notice-success is-dismissible"><p><strong>WP Toolkit:</strong> '
        . 'Share Preview was deactivated, so the toolkit\'s Share Preview is now on with the same settings. Existing preview links keep working.</p></div>';
});

// Turning the tweak on or off, or changing the link address, changes the rewrite rules.
foreach ([Share_Preview::OPTION_ENABLED, Share_Preview::OPTION_BASE] as $ddwpt_sp_option) {
    add_action('update_option_' . $ddwpt_sp_option, static fn() => delete_option('rewrite_rules'));
    add_action('add_option_' . $ddwpt_sp_option, static fn() => delete_option('rewrite_rules'));
}

// Post types register on init, so default the list to every viewable type once they exist.
add_action('admin_init', static function () {
    if (get_option(Share_Preview::OPTION_TYPES) === false) {
        update_option(Share_Preview::OPTION_TYPES, wp_json_encode(Share_Preview::viewable_post_types()));
    }
});

$ddwpt_sp_description = 'Share a link to an unpublished post, page or custom post type. Each link has its own expiry, or none, and can be turned off at any time from the editor or the Shared previews list. Creating a link needs permission to publish that post type. Replaces the standalone Share Preview plugin.';

// The card shows this line rather than the toggle's description.
$ddwpt_sp_summary = 'Shareable, expiring preview links for drafts. <a href="#' . Share_Preview::LIST_PAGE . '">Shared previews →</a>';
if ($ddwpt_sp_standalone) {
    $ddwpt_sp_summary .= ' <strong>The standalone Share Preview plugin is active, so this copy is idle.</strong> Deactivating it switches this on with its settings.';
}

$ddwpt_sp_base = Share_Preview::sanitize_base(get_option(Share_Preview::OPTION_BASE, Share_Preview::DEFAULT_BASE));

$ddwpt_sp_base_description = 'The word at the start of every link: <code>' . esc_html(trailingslashit(home_url()) . $ddwpt_sp_base) . '/post-slug-code</code>. Changing it changes every existing link.';
if (!get_option('permalink_structure')) {
    $ddwpt_sp_base_description .= ' Your site uses plain permalinks, so links look like <code>?sp=post-slug-code</code> instead.';
}
$ddwpt_sp_caches = Share_Preview::detected_page_caches();
if ($ddwpt_sp_caches) {
    $ddwpt_sp_base_description .= ' <strong>Page cache found (' . esc_html(implode(', ', $ddwpt_sp_caches)) . '):</strong> previews are sent with no-cache headers and <code>DONOTCACHEPAGE</code>, but exclude <code>/' . esc_html($ddwpt_sp_base) . '/*</code> from page caching (and from any Cloudflare "Cache Everything" rule or host cache), or a turned-off or expired link can keep showing a cached copy.';
}

return [
    'id'          => 'ddwpt_share_preview',
    'label'       => 'Share Preview',
    'tab'         => 'site',
    'group'       => 'content',
    'description' => $ddwpt_sp_summary,
    'tags'        => ['Frontend', 'Drop-in'],

    'settings' => [
        [
            'id'          => 'enabled',
            'type'        => 'checkbox',
            'label'       => 'Enable tweak',
            'description' => $ddwpt_sp_description,
        ],
        [
            'id'          => 'post_types',
            'type'        => 'checkboxes',
            'label'       => 'Post types',
            'description' => 'Turn previews on for these types. Only types with public pages are listed. Turning a type off turns off its links.',
            'options'     => [Share_Preview::class, 'post_type_options'],
            'sanitize'    => [Share_Preview::class, 'sanitize_types'],
        ],
        [
            'id'          => 'base',
            'type'        => 'text',
            'label'       => 'Link address',
            'default'     => Share_Preview::DEFAULT_BASE,
            'description' => $ddwpt_sp_base_description,
            'sanitize'    => [Share_Preview::class, 'sanitize_base'],
        ],
        [
            'id'          => 'default_days',
            'type'        => 'select',
            'label'       => 'Default expiry',
            'default'     => Share_Preview::DEFAULT_DAYS,
            'options'     => array_diff_key(Share_Preview::expiry_choices(), ['custom' => true]),
            'description' => 'Picked by default when someone creates a link. They can change it for each post.',
            'sanitize'    => [Share_Preview::class, 'sanitize_days'],
        ],
    ],

    'pages' => [
        [
            'id'     => 'share-preview-links',
            'label'  => 'Shared previews',
            'render' => [Share_Preview::class, 'render_links_page'],
        ],
    ],

    // Loading happens above, at file-load time.
    'callback' => static function ($settings) {
    },
];
