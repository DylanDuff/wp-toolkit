<?php

namespace DDWPTweaks\Tweaks;

use DDWPTweaks\Post_Type_Switcher;

/*
 * Post Type Switcher, inspired by JJJ's Post Type Switcher plugin (GPL).
 *
 * Hooked at file-load time (plugins_loaded), like Share Preview: the block
 * editor and AJAX hooks don't depend on init. The standalone plugin declares
 * a global Post_Type_Switcher class; while it is active it owns the switch
 * and this copy idles, so a post isn't offered two switchers.
 *
 * See docs/post-type-switcher.md.
 */

require_once dirname(__DIR__) . '/post-type-switcher/class-post-type-switcher.php';

$ddwpt_pts_standalone = class_exists('Post_Type_Switcher', false);

if (get_option(Post_Type_Switcher::OPTION_ENABLED) && !$ddwpt_pts_standalone) {
    Post_Type_Switcher::init();
}

// Hand over when the standalone plugin is deactivated.
if ($ddwpt_pts_standalone) {
    add_action('deactivated_plugin', static function ($plugin) {
        $file = (new \ReflectionClass('Post_Type_Switcher'))->getFileName();
        if ($file && $plugin === plugin_basename($file)) {
            update_option(Post_Type_Switcher::OPTION_ENABLED, '1');
            set_transient('ddwpt_post_type_switcher_handover', 1, HOUR_IN_SECONDS);
        }
    });
}

add_action('admin_notices', static function () {
    if (!current_user_can('manage_options') || !get_transient('ddwpt_post_type_switcher_handover')) {
        return;
    }
    delete_transient('ddwpt_post_type_switcher_handover');
    echo '<div class="notice notice-success is-dismissible"><p><strong>WP Toolkit:</strong> '
        . 'Post Type Switcher was deactivated, so the toolkit\'s Post Type Switcher is now on.</p></div>';
});

// Post types register on init, so default the list once they exist.
add_action('admin_init', static function () {
    if (get_option(Post_Type_Switcher::OPTION_TYPES) === false) {
        update_option(Post_Type_Switcher::OPTION_TYPES, wp_json_encode(Post_Type_Switcher::default_post_types()));
    }
});

$ddwpt_pts_summary = 'Change a post\'s type from the editor, quick edit or bulk edit.';
if ($ddwpt_pts_standalone) {
    $ddwpt_pts_summary .= ' <strong>The standalone Post Type Switcher plugin is active, so this copy is idle.</strong> Deactivating it switches this on.';
}

return [
    'id'          => 'ddwpt_post_type_switcher',
    'label'       => 'Post Type Switcher',
    'tab'         => 'content',
    'group'       => 'tools',
    'description' => $ddwpt_pts_summary,
    'tags'        => ['Drop-in'],

    'settings' => [
        [
            'id'          => 'enabled',
            'type'        => 'checkbox',
            'label'       => 'Enable tweak',
            'description' => 'Adds a Post type control to the Publish box (classic editor), the Status panel (block editor), and quick and bulk edit. The slug stays unless the new type already uses it, terms, custom fields and Bricks data stay, and a parent of another type is dropped. Needs permission to publish both types. Replaces the standalone Post Type Switcher plugin.',
        ],
        [
            'id'          => 'post_types',
            'type'        => 'checkboxes',
            'label'       => 'Post types',
            'description' => 'Posts of these types can be switched, to any other ticked type.',
            'options'     => [Post_Type_Switcher::class, 'post_type_options'],
            'sanitize'    => [Post_Type_Switcher::class, 'sanitize_types'],
        ],
    ],

    // Loading happens above, at file-load time.
    'callback' => static function ($settings) {
    },
];
