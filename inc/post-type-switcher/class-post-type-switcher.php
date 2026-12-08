<?php

namespace DDWPTweaks;

defined('ABSPATH') || exit;

/**
 * Post Type Switcher: change a post's type from the classic editor, the
 * block editor, quick edit and bulk edit.
 *
 * Inspired by JJJ's Post Type Switcher (GPL). Its meta keys and its
 * post_type_after_switch action are kept so site code written against it
 * keeps working. See docs/post-type-switcher.md.
 */
final class Post_Type_Switcher
{
    public const OPTION_ENABLED = 'ddwpt_post_type_switcher_enabled';
    public const OPTION_TYPES   = 'ddwpt_post_type_switcher_post_types';

    public const FIELD        = 'ddwpt_pts_post_type';
    public const NONCE_FIELD  = 'ddwpt_pts_nonce';
    public const NONCE_ACTION = 'ddwpt_post_type_switcher';
    public const AJAX_ACTION  = 'ddwpt_switch_post_type';

    /** Same keys as the standalone plugin. */
    public const META_ORIGINAL = 'pts_original_type';
    public const META_PREVIOUS = 'pts_previous_type';

    /** True while switch_type() saves, so its own save_post is ignored. */
    private static bool $switching = false;

    public static function init(): void
    {
        add_action('post_submitbox_misc_actions', [self::class, 'render_classic_field']);
        add_action('save_post', [self::class, 'save_from_form'], 99, 2);
        add_action('admin_footer-edit.php', [self::class, 'render_list_templates']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_admin']);
        add_action('enqueue_block_editor_assets', [self::class, 'enqueue_block_editor']);
        add_action('wp_ajax_' . self::AJAX_ACTION, [self::class, 'ajax']);
        add_action('post_type_after_switch', [self::class, 'sync_wpml'], 10, 3);
    }

    // Post types --------------------------------------------------------------

    /** Every type with an admin screen, less media and WordPress/ACF internals. */
    public static function available_post_types(): array
    {
        $types = [];
        foreach (get_post_types(['show_ui' => true], 'objects') as $type) {
            if ($type->name === 'attachment' || str_starts_with($type->name, 'acf-')) {
                continue;
            }
            if (!empty($type->_builtin) && !in_array($type->name, ['post', 'page'], true)) {
                continue;
            }
            $types[] = $type->name;
        }
        return $types;
    }

    /** What the list starts as: types with public pages, like the standalone plugin. */
    public static function default_post_types(): array
    {
        return array_values(array_filter(self::available_post_types(), 'is_post_type_viewable'));
    }

    /** Checkbox options for the settings card: name => "Label (name)". */
    public static function post_type_options(): array
    {
        $options = [];
        foreach (self::available_post_types() as $name) {
            $options[$name] = get_post_type_object($name)->labels->name . ' (' . $name . ')';
        }
        return $options;
    }

    /** JSON list of post types, limited to available ones. */
    public static function sanitize_types($value): string
    {
        $types = is_array($value) ? $value : json_decode((string) $value, true);
        $types = array_map('sanitize_key', is_array($types) ? $types : []);
        return wp_json_encode(array_values(array_intersect($types, self::available_post_types())));
    }

    /** Types a post can be switched from and to. */
    public static function enabled_post_types(): array
    {
        $saved = get_option(self::OPTION_TYPES);
        $types = $saved === false ? self::default_post_types() : json_decode((string) $saved, true);
        $types = array_values(array_intersect(is_array($types) ? $types : [], self::available_post_types()));

        /** Filter the post types that can be switched between. */
        return (array) apply_filters('ddwpt_post_type_switcher_types', $types);
    }

    // Permissions -------------------------------------------------------------

    /** Whether the current user may change this post's type at all. */
    public static function can_switch_from(\WP_Post $post): bool
    {
        $type = get_post_type_object($post->post_type);
        return $type
            && in_array($post->post_type, self::enabled_post_types(), true)
            && current_user_can('edit_post', $post->ID)
            && current_user_can($type->cap->publish_posts);
    }

    /**
     * The types this post can become, current type first: name => singular
     * label. Empty when the user can't switch it, or there is nowhere to go.
     */
    public static function targets_for(\WP_Post $post): array
    {
        if (!self::can_switch_from($post)) {
            return [];
        }
        $targets = [$post->post_type => get_post_type_object($post->post_type)->labels->singular_name];
        foreach (self::enabled_post_types() as $name) {
            $type = get_post_type_object($name);
            if ($type && current_user_can($type->cap->publish_posts)) {
                $targets[$name] = $type->labels->singular_name;
            }
        }
        return count($targets) > 1 ? $targets : [];
    }

    // Switching ---------------------------------------------------------------

    /**
     * Change a post's type. The one path every UI uses.
     *
     * Saves through wp_update_post() so the slug is made unique within the
     * new type and save hooks (caches, ACF, search indexes) see the change.
     * A parent that isn't of the new type is dropped, menu items that point
     * at the post follow it, and the old type is kept in meta.
     */
    public static function switch_type(int $post_id, string $type)
    {
        $post = get_post($post_id);
        $type = sanitize_key($type);

        if (!$post || $post->post_type === 'revision') {
            return new \WP_Error('pts_missing', 'That post doesn\'t exist.');
        }
        if ($post->post_type === $type) {
            return true;
        }
        if (!array_key_exists($type, self::targets_for($post))) {
            return new \WP_Error('pts_forbidden', 'You can\'t change this post to that type.');
        }

        $old    = $post->post_type;
        $update = ['ID' => $post_id, 'post_type' => $type];

        if ($post->post_parent) {
            $parent = get_post($post->post_parent);
            if (!is_post_type_hierarchical($type) || !$parent || $parent->post_type !== $type) {
                $update['post_parent'] = 0;
            }
        }

        self::$switching = true;
        $result = wp_update_post(wp_slash($update), true);
        self::$switching = false;

        if (is_wp_error($result)) {
            return $result;
        }

        self::remember_types($post_id, $old, $type);
        self::retarget_menu_items($post_id, $type);

        /**
         * Fires after a post's type changes. Same name and arguments as the
         * standalone plugin's action.
         *
         * @param string $type    New post type.
         * @param string $old     Old post type.
         * @param int    $post_id Post ID.
         */
        do_action('post_type_after_switch', $type, $old, $post_id);

        return true;
    }

    /** pts_original_type holds the first type, pts_previous_type the last; both go once you switch back. */
    private static function remember_types(int $post_id, string $old, string $new): void
    {
        $original = get_post_meta($post_id, self::META_ORIGINAL, true);
        if ($original === '') {
            update_post_meta($post_id, self::META_ORIGINAL, $old);
        } elseif ($original === $new) {
            delete_post_meta($post_id, self::META_ORIGINAL);
        }

        if (get_post_meta($post_id, self::META_PREVIOUS, true) === $new) {
            delete_post_meta($post_id, self::META_PREVIOUS);
        } else {
            update_post_meta($post_id, self::META_PREVIOUS, $old);
        }
    }

    /** Menu items name the object type they link to; keep it in step. */
    private static function retarget_menu_items(int $post_id, string $type): void
    {
        $items = get_posts([
            'post_type'      => 'nav_menu_item',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [
                ['key' => '_menu_item_type', 'value' => 'post_type'],
                ['key' => '_menu_item_object_id', 'value' => (string) $post_id],
            ],
        ]);
        foreach ($items as $item_id) {
            update_post_meta($item_id, '_menu_item_object', $type);
        }
    }

    /**
     * Classic editor, quick edit and bulk edit submit the chosen type with the
     * post. Only the post (or posts) the request is about are switched, so a
     * save_post fired for some other post in the same request is left alone.
     */
    public static function save_from_form(int $post_id, \WP_Post $post): void
    {
        if (self::$switching || empty($_REQUEST[self::FIELD]) || empty($_REQUEST[self::NONCE_FIELD])) {
            return;
        }
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
            return;
        }
        if (!self::request_targets($post_id)) {
            return;
        }

        $type = sanitize_key(wp_unslash($_REQUEST[self::FIELD]));
        if ($type !== $post->post_type) {
            self::switch_type($post_id, $type);
        }
    }

    private static function request_targets(int $post_id): bool
    {
        if (isset($_REQUEST['bulk_edit'])) {
            return in_array($post_id, array_map('intval', (array) ($_REQUEST['post'] ?? [])), true);
        }
        return (int) ($_REQUEST['post_ID'] ?? 0) === $post_id;
    }

    /** Block editor: switch over AJAX, then the page reloads into the new type's editor. */
    public static function ajax(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        $result  = self::switch_type($post_id, sanitize_key(wp_unslash($_POST['post_type'] ?? '')));

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 403);
        }
        wp_send_json_success(['url' => get_edit_post_link($post_id, 'raw')]);
    }

    /** WPML keeps one post per language: switch the translations with it. */
    public static function sync_wpml(string $type, string $old, int $post_id): void
    {
        global $wpdb, $sitepress;
        static $syncing = false;

        if ($syncing || !is_a($sitepress, 'SitePress')) {
            return;
        }

        $table = $wpdb->prefix . 'icl_translations';
        $trid  = $wpdb->get_var($wpdb->prepare("SELECT trid FROM {$table} WHERE element_id = %d AND element_type = %s", $post_id, 'post_' . $old));
        if (!$trid) {
            return;
        }

        $syncing = true;
        foreach ($wpdb->get_col($wpdb->prepare("SELECT element_id FROM {$table} WHERE trid = %d", $trid)) as $id) {
            $id = (int) $id;
            if ($id !== $post_id && get_post_type($id) === $old) {
                self::switch_type($id, $type);
            }
        }
        $wpdb->update($table, ['element_type' => 'post_' . $type], ['trid' => $trid]);
        $syncing = false;
    }

    // UI ----------------------------------------------------------------------

    private static function render_select(array $targets, string $selected, bool $bulk = false): void
    {
        echo '<select name="' . esc_attr(self::FIELD) . '" class="ddwpt-pts-select">';
        if ($bulk) {
            echo '<option value="">&mdash; No Change &mdash;</option>';
        }
        foreach ($targets as $name => $label) {
            echo '<option value="' . esc_attr($name) . '"' . selected($selected, $name, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        // No id: the list's templates print this field twice.
        echo '<input type="hidden" name="' . esc_attr(self::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(self::NONCE_ACTION)) . '">';
    }

    /** "Post type: Page  Edit" row in the classic editor's Publish box. */
    public static function render_classic_field(\WP_Post $post): void
    {
        $targets = self::targets_for($post);
        if (!$targets) {
            return;
        }
        echo '<div class="misc-pub-section ddwpt-pts">';
        echo 'Post type: <strong class="ddwpt-pts-label">' . esc_html($targets[$post->post_type]) . '</strong> ';
        echo '<a href="#" class="ddwpt-pts-edit hide-if-no-js" role="button"><span aria-hidden="true">Edit</span><span class="screen-reader-text">Edit post type</span></a>';
        echo '<div class="ddwpt-pts-fields hide-if-js"><p>';
        self::render_select($targets, $post->post_type);
        echo ' <a href="#" class="ddwpt-pts-ok hide-if-no-js button">OK</a> <a href="#" class="ddwpt-pts-cancel hide-if-no-js button-cancel">Cancel</a>';
        echo '</p><p class="description">Switches when you save.</p></div>';
        echo '</div>';
    }

    /**
     * Quick and bulk edit fields for the posts list, as templates the script
     * moves into the inline edit rows. Every row on edit.php shares the
     * screen's post type, so one template serves every row.
     */
    public static function render_list_templates(): void
    {
        $screen = get_current_screen();
        $type   = $screen ? $screen->post_type : '';
        if (!$type || !post_type_exists($type)) {
            return;
        }
        // A stand-in post of the screen's type: targets only depend on the type.
        $targets = self::targets_for(new \WP_Post((object) ['ID' => 0, 'post_type' => $type]));
        if (!$targets) {
            return;
        }
        foreach (['quick' => false, 'bulk' => true] as $mode => $bulk) {
            echo '<template id="ddwpt-pts-' . $mode . '"><label class="ddwpt-pts-inline"><span class="title">Post type</span><span class="input-text-wrap">';
            self::render_select($targets, $bulk ? '' : $type, $bulk);
            echo '</span></label></template>';
        }
    }

    public static function enqueue_admin(string $hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php', 'edit.php'], true)) {
            return;
        }
        wp_enqueue_style('ddwpt-post-type-switcher', DDWPT_URL . 'assets/css/post-type-switcher.css', [], DDWPT_VERSION);
        wp_enqueue_script('ddwpt-post-type-switcher', DDWPT_URL . 'assets/js/post-type-switcher.js', [], DDWPT_VERSION, true);
    }

    public static function enqueue_block_editor(): void
    {
        $post = get_post();
        if (!$post) {
            return;
        }
        $targets = self::targets_for($post);
        if (!$targets) {
            return;
        }

        wp_enqueue_style('ddwpt-post-type-switcher', DDWPT_URL . 'assets/css/post-type-switcher.css', [], DDWPT_VERSION);
        wp_enqueue_script(
            'ddwpt-post-type-switcher-editor',
            DDWPT_URL . 'assets/js/post-type-switcher-editor.js',
            ['wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data'],
            DDWPT_VERSION,
            true
        );

        $options = [];
        foreach ($targets as $name => $label) {
            $options[] = ['value' => $name, 'label' => $label];
        }
        wp_localize_script('ddwpt-post-type-switcher-editor', 'ddwptPostTypeSwitcher', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => self::AJAX_ACTION,
            'nonce'   => wp_create_nonce(self::NONCE_ACTION),
            'postId'  => $post->ID,
            'current' => $post->post_type,
            'types'   => $options,
        ]);
    }
}
