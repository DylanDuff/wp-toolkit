<?php

namespace DDWPTweaks;

use DateTimeImmutable;
use WP_Error;
use WP_Post;
use WP_Query;

defined('ABSPATH') || exit;

/**
 * Share Preview: a shareable link to an unpublished post, page or custom post
 * type, each with its own expiry, revocable at any time.
 *
 * Folded in from the standalone "Share Preview" plugin (Pixite, 1.3.0). Meta
 * keys, the `sp` query var, the `share_preview` AJAX action, hooks and the
 * script handle are unchanged, so links made with the plugin keep working.
 * Settings moved to toolkit options and are migrated from
 * `share_preview_settings`. See docs/share-preview.md.
 */
final class Share_Preview
{
    public const OPTION_ENABLED = 'ddwpt_share_preview_enabled';
    public const OPTION_TYPES   = 'ddwpt_share_preview_post_types';
    public const OPTION_DAYS    = 'ddwpt_share_preview_default_days';
    public const OPTION_BASE    = 'ddwpt_share_preview_base';

    /** Option the standalone plugin kept its settings in. */
    public const LEGACY_OPTION = 'share_preview_settings';

    public const META_TOKEN   = '_share_preview_token';
    public const META_EXPIRES = '_share_preview_expires'; // Unix timestamp. 0 means never.
    public const META_LIVE    = '_share_preview_published_code'; // Kept after publishing, only to redirect old links.
    public const META_OWNER   = '_share_preview_post_id'; // The post the link was made for. A copied post won't match.
    public const META_KEYS    = [self::META_TOKEN, self::META_EXPIRES, self::META_LIVE, self::META_OWNER];

    public const QUERY_VAR    = 'sp';
    public const CODE_LENGTH  = 12;
    public const AJAX_ACTION  = 'share_preview';
    public const DEFAULT_BASE = 'preview';
    public const DEFAULT_DAYS = '7';

    /** Nested page on the toolkit settings page that lists every link. */
    public const LIST_PAGE = 'site/share-preview-links';

    /** Statuses a preview can be shown for. Published posts redirect to their real URL. */
    public const PREVIEW_STATUSES = ['draft', 'pending', 'future'];

    /**
     * Page cache plugins and hosts, by the constant they define. They mostly
     * honour no-cache headers and DONOTCACHEPAGE, but not all setups do.
     */
    private const PAGE_CACHES = [
        'WP Rocket'                  => 'WP_ROCKET_VERSION',
        'W3 Total Cache'             => 'W3TC',
        'WP Super Cache'             => 'WPCACHEHOME',
        'LiteSpeed Cache'            => 'LSCWP_V',
        'FlyingPress'                => 'FLYING_PRESS_VERSION',
        'WP Fastest Cache'           => 'WPFC_WP_CONTENT_BASENAME',
        'Breeze'                     => 'BREEZE_VERSION',
        'Hummingbird'                => 'WPHB_VERSION',
        'Cache Enabler'              => 'CACHE_ENABLER_VERSION',
        'SiteGround Speed Optimizer' => 'SiteGround_Optimizer\VERSION',
        'Cloudflare'                 => 'CLOUDFLARE_PLUGIN_DIR',
        'Kinsta cache'               => 'KINSTAMU_VERSION',
        'WP Engine cache'            => 'WPE_APIKEY',
    ];

    /** Post ID that passed the token check on this request. */
    private static int $previewing = 0;

    /** True while this class writes its own meta, so the copy guard lets it through. */
    private static bool $writing = false;

    /** Whether init() ran: off, or paused while the standalone plugin is active, means no. */
    private static bool $booted = false;

    public static function init(): void
    {
        self::$booted = true;
        add_action('add_meta_boxes', [self::class, 'add_meta_box'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_assets']);
        add_action('wp_ajax_' . self::AJAX_ACTION, [self::class, 'ajax']);
        add_action('transition_post_status', [self::class, 'on_status_change'], 10, 3);
        add_filter('display_post_states', [self::class, 'post_state'], 10, 2);
        add_action('init', [self::class, 'add_rewrite_rule']);
        add_action('update_option_' . self::OPTION_TYPES, [self::class, 'post_types_changed'], 10, 2);

        // Copies of a post must not carry its link (issue: duplicated tokens).
        add_filter('add_post_metadata', [self::class, 'guard_copied_meta'], 10, 3);
        add_filter('update_post_metadata', [self::class, 'guard_copied_meta'], 10, 3);
        add_filter('duplicate_post_excludelist_filter', [self::class, 'exclude_meta_keys']);
        add_filter('pll_copy_post_metas', [self::class, 'exclude_meta_keys']);

        // WP Rocket writes this into its config the next time it regenerates it.
        add_filter('rocket_cache_reject_uri', [self::class, 'rocket_reject_uri']);

        if (!is_admin()) {
            add_filter('query_vars', [self::class, 'query_vars']);
            add_filter('request', [self::class, 'resolve_request']);
            add_action('pre_get_posts', [self::class, 'maybe_preview']);
        }
    }

    /* -----------------------------------------------------------------
     * Settings
     * -------------------------------------------------------------- */

    /** Resolved settings: post_types (array), default_days ('7' or 'never'), base. */
    public static function settings(): array
    {
        $types = get_option(self::OPTION_TYPES, false);
        $types = $types === false ? self::viewable_post_types() : json_decode((string) $types, true);

        return [
            'post_types'   => is_array($types) ? $types : [],
            'default_days' => self::sanitize_days(get_option(self::OPTION_DAYS, self::DEFAULT_DAYS)),
            'base'         => self::sanitize_base(get_option(self::OPTION_BASE, self::DEFAULT_BASE)),
        ];
    }

    /** Every post type with public pages, except media. */
    public static function viewable_post_types(): array
    {
        $types = [];
        foreach (get_post_types([], 'objects') as $type) {
            if ($type->name !== 'attachment' && is_post_type_viewable($type)) {
                $types[] = $type->name;
            }
        }
        return $types;
    }

    /** Checkbox options for the settings card: name => "Label (name)". */
    public static function post_type_options(): array
    {
        $options = [];
        foreach (self::viewable_post_types() as $name) {
            $options[$name] = get_post_type_object($name)->labels->name . ' (' . $name . ')';
        }
        return $options;
    }

    public static function enabled_post_types(): array
    {
        /** Filter the post types that can be shared. */
        return (array) apply_filters('share_preview_post_types', self::settings()['post_types']);
    }

    /**
     * Accepts its own output: WordPress sanitizes an option twice on its
     * first save (core #21989), so 'never' must survive a second pass.
     */
    public static function sanitize_days($value): string
    {
        if (in_array($value, ['never', 0, '0'], true)) {
            return 'never';
        }
        return (string) max(1, min(365, absint($value)));
    }

    public static function sanitize_base($value): string
    {
        $base = sanitize_title((string) $value);
        return $base === '' ? self::DEFAULT_BASE : $base;
    }

    /** JSON list of post types, limited to viewable ones. */
    public static function sanitize_types($value): string
    {
        $types = is_array($value) ? $value : json_decode((string) $value, true);
        $types = array_map('sanitize_key', is_array($types) ? $types : []);
        return wp_json_encode(array_values(array_intersect($types, self::viewable_post_types())));
    }

    /** Turning a post type off kills its links, so turning it back on can't revive them. */
    public static function post_types_changed($old, $new): void
    {
        $old     = json_decode((string) $old, true);
        $new     = json_decode((string) $new, true);
        $removed = array_diff(is_array($old) ? $old : [], is_array($new) ? $new : []);
        if (!$removed) {
            return;
        }

        $ids = get_posts([
            'post_type'        => array_values($removed),
            'post_status'      => array_keys(get_post_stati()),
            'meta_key'         => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery
            'fields'           => 'ids',
            'numberposts'      => -1,
            'suppress_filters' => true,
        ]);
        foreach ($ids as $id) {
            self::revoke_link((int) $id);
        }
    }

    /** Names of active page caches, plus Cloudflare when this request came through it. */
    public static function detected_page_caches(): array
    {
        $found = [];
        foreach (self::PAGE_CACHES as $name => $constant) {
            if (defined($constant)) {
                $found[] = $name;
            }
        }
        if (!empty($_SERVER['HTTP_CF_RAY']) && !in_array('Cloudflare', $found, true)) {
            $found[] = 'Cloudflare';
        }
        return $found;
    }

    /* -----------------------------------------------------------------
     * Links: create, read, revoke
     * -------------------------------------------------------------- */

    public static function expiry_choices(): array
    {
        return [
            '1'      => '1 day',
            '3'      => '3 days',
            '7'      => '7 days',
            '14'     => '14 days',
            '30'     => '30 days',
            '90'     => '90 days',
            'never'  => 'Never expires',
            'custom' => 'Pick a date…',
        ];
    }

    /**
     * Turn an expiry choice into a timestamp. 0 means never.
     * A picked date runs to the end of that day in the site's time zone.
     */
    public static function expiry_timestamp(string $choice, string $date = '')
    {
        if ($choice === 'never') {
            return 0;
        }

        if ($choice === 'custom') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone());
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                return new WP_Error('sp_bad_date', 'Pick a valid date.');
            }
            if ($parsed->getTimestamp() <= time()) {
                return new WP_Error('sp_past_date', 'Pick a date in the future.');
            }
            return $parsed->getTimestamp();
        }

        $days = absint($choice);
        if ($days < 1 || $days > 3650) {
            return new WP_Error('sp_bad_expiry', 'Pick an expiry.');
        }
        // Same time of day N days from now, in the site's time zone, so a
        // daylight saving change doesn't make the link end an hour early or late.
        return (new DateTimeImmutable('now', wp_timezone()))->modify('+' . $days . ' days')->getTimestamp();
    }

    /**
     * Was the link data on this post made for this post? Duplicate-post
     * plugins can copy every custom field, so a copy may carry the original's
     * code. Only the post named in META_OWNER may use it.
     */
    public static function owns_link(int $post_id): bool
    {
        return (int) get_post_meta($post_id, self::META_OWNER, true) === $post_id;
    }

    public static function get_token(int $post_id): string
    {
        return self::owns_link($post_id) ? (string) get_post_meta($post_id, self::META_TOKEN, true) : '';
    }

    public static function get_expires(int $post_id): int
    {
        return (int) get_post_meta($post_id, self::META_EXPIRES, true);
    }

    public static function is_expired(int $post_id): bool
    {
        $expires = self::get_expires($post_id);
        return $expires > 0 && $expires <= time();
    }

    public static function has_active_link(int $post_id): bool
    {
        return self::get_token($post_id) !== '' && !self::is_expired($post_id);
    }

    /** Set or delete (null) this class's meta, past the copy guard. */
    private static function write_meta(int $post_id, array $values): void
    {
        self::$writing = true;
        foreach ($values as $key => $value) {
            if ($value === null) {
                delete_post_meta($post_id, $key);
            } else {
                update_post_meta($post_id, $key, $value);
            }
        }
        self::$writing = false;
    }

    public static function create_link(int $post_id, int $expires): string
    {
        $token = self::new_code();
        self::write_meta($post_id, [
            self::META_TOKEN   => $token,
            self::META_EXPIRES => $expires,
            self::META_OWNER   => $post_id,
            self::META_LIVE    => null,
        ]);
        return $token;
    }

    public static function set_expiry(int $post_id, int $expires): void
    {
        self::write_meta($post_id, [self::META_EXPIRES => $expires]);
    }

    /** A random code of lowercase letters and digits, about 62 bits. */
    public static function new_code(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $code  = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= $chars[random_int(0, 35)];
        }
        return $code;
    }

    public static function revoke_link(int $post_id): void
    {
        self::write_meta($post_id, [self::META_TOKEN => null, self::META_EXPIRES => null]);
    }

    /**
     * End a link because its post left the preview statuses. Publishing keeps
     * the code only to redirect to the live page; trashing forgets it.
     */
    private static function retire_link(int $post_id, string $status): void
    {
        $token = self::get_token($post_id);
        if ($status === 'publish' && $token !== '') {
            self::write_meta($post_id, [self::META_LIVE => $token]);
        }
        if ($status === 'trash') {
            self::write_meta($post_id, [self::META_LIVE => null]);
        }
        self::revoke_link($post_id);
    }

    /**
     * The readable part of the link: the post's slug, or its title for
     * drafts that don't have a slug yet.
     */
    public static function link_slug(WP_Post $post): string
    {
        $slug = $post->post_name ?: sanitize_title($post->post_title);
        // Plain letters, digits and dashes only, so the link is easy to read and paste.
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(remove_accents(rawurldecode($slug))));
        $slug = trim(substr($slug, 0, 60), '-');
        return $slug === '' ? 'draft' : $slug;
    }

    /** The shareable URL: /preview/post-slug-code */
    public static function get_link(WP_Post $post): string
    {
        $token = self::get_token($post->ID);
        if ($token === '') {
            return '';
        }

        $path = self::link_slug($post) . '-' . $token;

        if (get_option('permalink_structure')) {
            $url = home_url(user_trailingslashit(self::settings()['base'] . '/' . $path));
        } else {
            $url = add_query_arg(self::QUERY_VAR, $path, home_url('/'));
        }

        /** Filter the shareable preview URL. */
        return (string) apply_filters('share_preview_link', $url, $post);
    }

    /**
     * Find the post a code belongs to. Only a post the link was made for
     * counts, and a code that more than one post claims is refused rather
     * than served from whichever row the database returns first.
     */
    public static function find_post_by_code(string $code): ?WP_Post
    {
        global $wpdb;
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value = %s LIMIT 20",
                self::META_TOKEN,
                self::META_LIVE,
                $code
            )
        );

        $owners = array_values(array_filter(array_map('intval', $ids), [self::class, 'owns_link']));
        return count($owners) === 1 ? get_post($owners[0]) : null;
    }

    /** A post can be shared if its type is on, it's been saved, and it isn't live yet. */
    public static function can_share(WP_Post $post): bool
    {
        return in_array($post->post_type, self::enabled_post_types(), true)
            && in_array($post->post_status, self::PREVIEW_STATUSES, true);
    }

    /**
     * Making a link puts the draft in front of anyone, so it takes the right
     * to publish this post type, not just to edit the post. Filter with
     * `share_preview_capability`.
     */
    public static function create_capability(WP_Post $post): string
    {
        $type = get_post_type_object($post->post_type);
        $cap  = $type ? $type->cap->publish_posts : 'publish_posts';
        return (string) apply_filters('share_preview_capability', $cap, $post);
    }

    public static function user_can_create(WP_Post $post): bool
    {
        return current_user_can('edit_post', $post->ID) && current_user_can(self::create_capability($post), $post->ID);
    }

    /** Any status outside the preview statuses ends the link, so it can't come back later. */
    public static function on_status_change(string $new_status, string $old_status, WP_Post $post): void
    {
        if ($new_status === $old_status || in_array($new_status, self::PREVIEW_STATUSES, true)) {
            return;
        }
        if (!get_post_meta($post->ID, self::META_TOKEN, true) && $new_status !== 'trash') {
            return;
        }
        self::retire_link($post->ID, $new_status);
    }

    /**
     * One-off tidy-up of data the standalone plugin could leave behind: link
     * meta copied onto other posts, and live tokens on posts that are
     * trashed, private or published.
     */
    public static function clean_up_meta(): void
    {
        global $wpdb;
        $keys = implode(',', array_fill(0, count(self::META_KEYS), '%s'));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_status,
                    MAX(CASE WHEN m.meta_key = %s THEN m.meta_value END) AS owner,
                    MAX(CASE WHEN m.meta_key = %s THEN 1 ELSE 0 END) AS has_token
                FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
                WHERE m.meta_key IN ($keys)
                GROUP BY p.ID, p.post_status",
                self::META_OWNER,
                self::META_TOKEN,
                ...self::META_KEYS
            )
        );

        foreach ($rows as $row) {
            $id = (int) $row->ID;
            if ((int) $row->owner !== $id) {
                self::write_meta($id, array_fill_keys(self::META_KEYS, null));
            } elseif ($row->has_token && !in_array($row->post_status, self::PREVIEW_STATUSES, true)) {
                self::retire_link($id, $row->post_status);
            }
        }
    }

    /* -----------------------------------------------------------------
     * Keeping copies from inheriting a link
     * -------------------------------------------------------------- */

    /**
     * Refuse any write of this class's meta that it didn't make itself.
     * Clone tools, Rewrite & Republish, WPML and Polylang sync and importers
     * all go through add/update_post_meta, so this covers the ones the
     * exclude-list filters below don't know about.
     */
    public static function guard_copied_meta($check, $object_id, $meta_key)
    {
        if (self::$writing || !in_array($meta_key, self::META_KEYS, true)) {
            return $check;
        }
        return false;
    }

    /** For Yoast Duplicate Post's and Polylang's lists of meta keys to skip. */
    public static function exclude_meta_keys($keys)
    {
        $keys = (array) $keys;
        // Polylang passes the keys to copy, Duplicate Post the keys to skip.
        return current_filter() === 'pll_copy_post_metas'
            ? array_values(array_diff($keys, self::META_KEYS))
            : array_values(array_unique(array_merge($keys, self::META_KEYS)));
    }

    public static function rocket_reject_uri($uris): array
    {
        $uris   = (array) $uris;
        $uris[] = '/' . self::settings()['base'] . '/(.*)';
        return $uris;
    }

    /* -----------------------------------------------------------------
     * Editor box
     * -------------------------------------------------------------- */

    public static function add_meta_box(string $post_type, $post): void
    {
        if (!$post instanceof WP_Post || !in_array($post_type, self::enabled_post_types(), true)) {
            return;
        }
        if ($post->post_status === 'publish') {
            return;
        }

        add_meta_box('share-preview', 'Share preview', [self::class, 'render_meta_box'], $post_type, 'side', 'high');
    }

    public static function render_meta_box(WP_Post $post): void
    {
        echo '<div class="sp-box" data-post-id="' . esc_attr((string) $post->ID) . '">';
        echo self::render_box_inner($post); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
        echo '</div>';
    }

    public static function render_box_inner(WP_Post $post): string
    {
        ob_start();
        $token = self::get_token($post->ID);

        if ($post->post_status === 'auto-draft') {
            echo '<p>Save a draft first, then you can share a preview link.</p>';
            return (string) ob_get_clean();
        }

        if (!self::can_share($post)) {
            echo '<p>Preview links are only for posts that aren\'t published yet.</p>';
            // A link left over from before can still be turned off.
            if ($token !== '') {
                self::render_revoke_row(false);
            }
            return (string) ob_get_clean();
        }

        $can_create = self::user_can_create($post);
        $default    = self::settings()['default_days'];

        if ($token === '') {
            if (!$can_create) {
                echo '<p>Only people who can publish this can share a preview link. Ask an editor to make one.</p>';
                return (string) ob_get_clean();
            }
            echo '<p>Anyone with the link can see this draft, without logging in.</p>';
            self::render_expiry_picker($default);
            echo '<p><button type="button" class="button button-primary" data-sp-op="create">Create link</button></p>';
            return (string) ob_get_clean();
        }

        $expired = self::is_expired($post->ID);

        if ($expired) {
            echo '<p class="sp-status sp-expired"><strong>This link has expired.</strong> ';
            echo $can_create
                ? 'Set a new expiry to turn it back on. The link stays the same.</p>'
                : 'Ask an editor to turn it back on.</p>';
        } else {
            $link = self::get_link($post);
            echo '<p><input type="text" class="widefat sp-url" readonly value="' . esc_attr($link) . '" aria-label="Preview link"></p>';
            echo '<p class="sp-row"><button type="button" class="button" data-sp-op="copy">Copy link</button> ';
            echo '<a class="button" href="' . esc_url($link) . '" target="_blank" rel="noopener">Open</a></p>';
            echo '<p class="sp-status">' . esc_html(self::describe_expiry(self::get_expires($post->ID))) . '</p>';
        }

        if ($can_create) {
            echo '<details class="sp-change"' . ($expired ? ' open' : '') . '><summary>Change expiry</summary>';
            self::render_expiry_picker($default);
            echo '<p><button type="button" class="button" data-sp-op="update">Save expiry</button></p>';
            echo '</details>';
        }

        self::render_revoke_row($can_create);
        return (string) ob_get_clean();
    }

    private static function render_revoke_row(bool $with_regenerate): void
    {
        echo '<p class="sp-row sp-danger">';
        if ($with_regenerate) {
            echo '<button type="button" class="button-link" data-sp-op="regenerate" data-sp-confirm="' . esc_attr('Make a new link? The current link will stop working.') . '">New link</button>';
            echo ' &middot; ';
        }
        echo '<button type="button" class="button-link button-link-delete" data-sp-op="revoke" data-sp-confirm="' . esc_attr('Turn off this link? Anyone who has it will lose access.') . '">Turn off link</button>';
        echo '</p>';
    }

    private static function render_expiry_picker(string $default): void
    {
        $id = wp_unique_id('sp-expiry-');
        echo '<p><label for="' . esc_attr($id) . '">Expires after</label><br>';
        echo '<select id="' . esc_attr($id) . '" class="sp-expiry">';
        foreach (self::expiry_choices() as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($default, (string) $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p>';
        echo '<p class="sp-date-wrap" hidden><input type="date" class="sp-date" min="' . esc_attr(wp_date('Y-m-d')) . '" aria-label="Expiry date"></p>';
    }

    public static function describe_expiry(int $expires): string
    {
        if ($expires === 0) {
            return 'Never expires.';
        }
        return sprintf(
            'Expires %1$s (in %2$s).',
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), $expires),
            human_time_diff(time(), $expires)
        );
    }

    public static function enqueue_assets(string $hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php', 'tools_page_ddwptweaks'], true)) {
            return;
        }
        wp_enqueue_style('share-preview', DDWPT_URL . 'assets/css/share-preview.css', [], DDWPT_VERSION);
        wp_enqueue_script('share-preview', DDWPT_URL . 'assets/js/share-preview.js', [], DDWPT_VERSION, true);
        wp_localize_script('share-preview', 'sharePreview', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => self::AJAX_ACTION,
            'nonce'   => wp_create_nonce(self::AJAX_ACTION),
            'copied'  => 'Copied',
            'revoked' => 'Turned off',
            'error'   => 'Something went wrong. Try again.',
        ]);
    }

    public static function ajax(): void
    {
        check_ajax_referer(self::AJAX_ACTION, 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        $post    = get_post($post_id);
        $op      = sanitize_key($_POST['op'] ?? '');

        if (!$post || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'You can\'t change this post.'], 403);
        }

        // Reading the box and turning a link off need no more than edit
        // rights, whatever state the post is in, so a stray link can always be killed.
        if (!in_array($op, ['render', 'revoke'], true)) {
            if (!self::can_share($post)) {
                wp_send_json_error(['message' => 'This post can\'t be shared.'], 400);
            }
            if (!self::user_can_create($post)) {
                wp_send_json_error(['message' => 'Only people who can publish this can share a preview link.'], 403);
            }
        }

        $choice = sanitize_text_field(wp_unslash($_POST['expiry'] ?? ''));
        $date   = sanitize_text_field(wp_unslash($_POST['date'] ?? ''));

        switch ($op) {
            case 'render':
                break;

            case 'create':
            case 'update':
                $expires = self::expiry_timestamp($choice, $date);
                if (is_wp_error($expires)) {
                    wp_send_json_error(['message' => $expires->get_error_message()], 400);
                }
                if ($op === 'create' || self::get_token($post_id) === '') {
                    self::create_link($post_id, $expires);
                } else {
                    self::set_expiry($post_id, $expires);
                }
                break;

            case 'regenerate':
                $expires = self::get_expires($post_id);
                if (self::is_expired($post_id)) {
                    $expires = (int) self::expiry_timestamp(self::settings()['default_days']);
                }
                self::create_link($post_id, $expires);
                break;

            case 'revoke':
                self::revoke_link($post_id);
                break;

            default:
                wp_send_json_error(['message' => 'Unknown action.'], 400);
        }

        wp_send_json_success(['html' => self::render_box_inner(get_post($post_id))]);
    }

    public static function post_state(array $states, WP_Post $post): array
    {
        if (self::has_active_link($post->ID) && self::can_share($post)) {
            $states['share_preview'] = 'Shared preview';
        }
        return $states;
    }

    /* -----------------------------------------------------------------
     * Toolkit settings page: Shared previews
     * -------------------------------------------------------------- */

    /** Every post with a link, in any status or type, so leftovers can be turned off too. */
    public static function render_links_page(): void
    {
        $enabled = self::$booted;
        $posts   = get_posts([
            'post_type'        => array_values(get_post_types()),
            'post_status'      => array_keys(get_post_stati()),
            'numberposts'      => 500,
            'meta_key'         => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery
            'orderby'          => 'modified',
            'order'            => 'DESC',
            'suppress_filters' => true,
        ]);
        $posts = array_filter($posts, static fn($p) => self::get_token($p->ID) !== '' && current_user_can('edit_post', $p->ID));
        ?>
        <div class="ddwpt-card sp-links" data-search="Shared previews preview links">
            <div class="ddwpt-card-header">
                <div class="ddwpt-card-info">
                    <h3 class="ddwpt-card-title">Shared previews</h3>
                    <p class="ddwpt-card-desc">Every post with a preview link. Links turn off by themselves when the post is published, trashed or made private.</p>
                </div>
            </div>
            <div class="ddwpt-card-body ddwpt-card-body-flush">
                <?php if (!$enabled): ?>
                <p class="sp-links-note">Turn on Share Preview (and deactivate the standalone plugin, if it's active) to manage links here.</p>
                <?php endif; ?>
                <table class="widefat striped sp-links-table">
                    <thead>
                        <tr><th>Title</th><th>Type</th><th>Status</th><th>Expiry</th><th>Link</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$posts): ?>
                        <tr><td colspan="5">No preview links yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($posts as $p): ?>
                        <?php
                        $live    = self::can_share($p);
                        $expired = self::is_expired($p->ID);
                        $type    = get_post_type_object($p->post_type);
                        $status  = get_post_status_object($p->post_status);
                        ?>
                        <tr>
                            <td><a href="<?php echo esc_url((string) get_edit_post_link($p->ID)); ?>"><strong><?php echo esc_html(get_the_title($p) ?: '(no title)'); ?></strong></a></td>
                            <td><?php echo esc_html($type ? $type->labels->singular_name : $p->post_type); ?></td>
                            <td><?php echo esc_html($status ? $status->label : $p->post_status); ?><?php echo $live ? '' : ' <em>(link inactive)</em>'; ?></td>
                            <td><?php echo $expired ? '<em>Expired</em>' : esc_html(self::describe_expiry(self::get_expires($p->ID))); ?></td>
                            <td class="sp-links-actions">
                                <?php if ($live && !$expired): ?>
                                <a href="<?php echo esc_url(self::get_link($p)); ?>" target="_blank" rel="noopener">Open</a>
                                <?php endif; ?>
                                <?php if ($enabled): ?>
                                <button type="button" class="button-link button-link-delete" data-sp-revoke="<?php echo esc_attr((string) $p->ID); ?>" data-sp-confirm="<?php echo esc_attr('Turn off this link? Anyone who has it will lose access.'); ?>">Turn off</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }

    /* -----------------------------------------------------------------
     * Front end: show the preview
     * -------------------------------------------------------------- */

    public static function add_rewrite_rule(): void
    {
        $base = preg_quote(self::settings()['base'], '#');
        add_rewrite_rule('^' . $base . '/([^/]+)/([0-9]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]&page=$matches[2]', 'top');
        add_rewrite_rule('^' . $base . '/([^/]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = self::QUERY_VAR;
        return $vars;
    }

    /**
     * Turn /preview/post-slug-code into a normal single-post request.
     * Only the code matters: the slug is there to make the link readable,
     * so links keep working if the post's slug changes.
     */
    public static function resolve_request(array $vars): array
    {
        if (empty($vars[self::QUERY_VAR])) {
            return $vars;
        }

        self::prevent_caching();

        $value = strtolower((string) $vars[self::QUERY_VAR]);
        $code  = preg_match('/(?:^|-)([a-z0-9]{' . self::CODE_LENGTH . '})$/', $value, $m) ? $m[1] : '';
        $post  = $code === '' ? null : self::find_post_by_code($code);

        // Once it's live, the link sends people to the real page.
        if ($post && $post->post_status === 'publish' && is_post_publicly_viewable($post)) {
            wp_safe_redirect(get_permalink($post), 302);
            exit;
        }

        if (!$post || !hash_equals(self::get_token($post->ID), $code)) {
            self::stop('This preview link isn\'t valid. It may have been turned off or replaced.', 404);
        }

        if (!self::can_share($post)) {
            self::stop('This preview link isn\'t valid.', 404);
        }

        if (self::is_expired($post->ID)) {
            self::stop('This preview link has expired. Ask the person who sent it for a new one.', 410);
        }

        self::$previewing = $post->ID;

        $new = $post->post_type === 'page'
            ? ['page_id' => $post->ID]
            : ['p' => $post->ID, 'post_type' => $post->post_type];

        // Keep the page number for posts split with a page break.
        if (!empty($vars['page'])) {
            $new['page'] = $vars['page'];
        }

        return $new;
    }

    public static function maybe_preview(WP_Query $query): void
    {
        if (!self::$previewing || !$query->is_main_query()) {
            return;
        }

        $post = get_post(self::$previewing);

        $query->set('post_status', self::PREVIEW_STATUSES);

        add_filter('posts_results', [self::class, 'show_as_published'], 10, 2);
        add_filter('wp_robots', [self::class, 'robots'], 999);
        nocache_headers(); // send_headers has already run by this point.
        add_filter('redirect_canonical', '__return_false');
        self::remove_canonical_tags();
        add_filter('wp_link_pages_link', [self::class, 'keep_token_on_page_links'], 10, 2);

        // The post now looks published, so its permalink would be a broken
        // pretty URL (no slug yet) or its future address. Point every
        // permalink for it, og:url and share buttons included, at the preview.
        foreach (['post_link', 'page_link', 'post_type_link'] as $hook) {
            add_filter($hook, [self::class, 'preview_permalink'], 999, 2);
        }

        // Comments on a draft fail with comment_on_draft, so don't offer the form.
        add_filter('comments_open', [self::class, 'close_for_preview'], 999, 2);
        add_filter('pings_open', [self::class, 'close_for_preview'], 999, 2);

        /** Fires when a shared preview is about to be shown. */
        do_action('share_preview_show', $post);
    }

    /** @param WP_Post|int $post */
    public static function preview_permalink($link, $post)
    {
        $id = $post instanceof WP_Post ? $post->ID : (int) $post;
        if ($id !== self::$previewing) {
            return $link;
        }
        $preview = self::get_link(get_post($id));
        return $preview !== '' ? $preview : $link;
    }

    public static function close_for_preview($open, $post_id)
    {
        $id = $post_id instanceof WP_Post ? $post_id->ID : (int) $post_id;
        return $id === self::$previewing ? false : $open;
    }

    /** Keep previews out of search engines, and don't let them follow links. */
    public static function robots(array $robots): array
    {
        unset($robots['follow'], $robots['index'], $robots['max-image-preview']);
        $robots['noindex']   = true;
        $robots['nofollow']  = true;
        $robots['noarchive'] = true;
        return $robots;
    }

    /**
     * A preview has no real address yet, so it shouldn't claim one.
     * Removes WordPress's canonical and shortlink tags (the shortlink shows
     * the post ID), and asks the common SEO plugins to do the same and to
     * print our noindex, nofollow rather than their own robots values.
     */
    private static function remove_canonical_tags(): void
    {
        remove_action('wp_head', 'rel_canonical');
        remove_action('wp_head', 'wp_shortlink_wp_head', 10);
        remove_action('template_redirect', 'wp_shortlink_header', 11);
        remove_action('wp_head', 'rest_output_link_wp_head', 10);
        remove_action('template_redirect', 'rest_output_link_header', 11);
        remove_action('wp_head', 'wp_oembed_add_discovery_links');
        add_filter('get_canonical_url', '__return_false', 999);

        // Yoast SEO.
        add_filter('wpseo_canonical', '__return_false', 999);
        add_filter('wpseo_opengraph_url', '__return_false', 999);
        add_filter('wpseo_robots', static fn() => 'noindex, nofollow, noarchive', 999);
        add_filter('wpseo_robots_array', static fn() => ['index' => 'noindex', 'follow' => 'nofollow', 'noarchive' => 'noarchive'], 999);
        // Rank Math.
        add_filter('rank_math/frontend/canonical', '__return_false', 999);
        add_filter('rank_math/frontend/robots', static fn() => ['index' => 'noindex', 'follow' => 'nofollow', 'archive' => 'noarchive'], 999);
        // All in One SEO.
        add_filter('aioseo_canonical_url', '__return_empty_string', 999);
        add_filter('aioseo_robots_meta', static fn() => ['noindex' => 'noindex', 'nofollow' => 'nofollow', 'noarchive' => 'noarchive'], 999);
        // SEOPress. It prints its own robots tag ("index, follow" by default), so drop it and keep ours.
        add_filter('seopress_titles_canonical', '__return_empty_string', 999);
        add_filter('seopress_titles_robots', '__return_empty_string', 999);
    }

    /**
     * Ask every layer not to store this response: a cached preview would
     * outlive turning the link off. Covers headers, DONOTCACHEPAGE (WP Rocket,
     * W3TC, WP Super Cache, Cache Enabler and others) and LiteSpeed. Edge
     * caches that ignore all of these need /preview/* excluded by hand.
     */
    private static function prevent_caching(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        do_action('litespeed_control_set_nocache', 'share preview');
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow, noarchive', true);
        }
    }

    /**
     * WordPress hides drafts from logged-out visitors. Present the one
     * post that passed the token check as published, for this request only.
     */
    public static function show_as_published(array $posts, WP_Query $query): array
    {
        if (!$query->is_main_query()) {
            return $posts;
        }
        foreach ($posts as $post) {
            if ((int) $post->ID === self::$previewing) {
                $post->post_status = 'publish';
            }
        }
        return $posts;
    }

    /** For posts split with a page break, point page links at the preview, not the draft. */
    public static function keep_token_on_page_links(string $link, $page): string
    {
        $post = get_post(self::$previewing);
        if (!$post) {
            return $link;
        }
        $url  = self::get_link($post);
        $page = (int) $page;
        if ($page > 1) {
            $url = get_option('permalink_structure') ? user_trailingslashit(trailingslashit($url) . $page) : add_query_arg('page', $page, $url);
        }
        return (string) preg_replace('/href=(["\'])(.*?)\1/', 'href="' . esc_url($url) . '"', $link, 1);
    }

    private static function stop(string $message, int $status): void
    {
        self::prevent_caching();
        wp_die(esc_html($message), 'Preview unavailable', ['response' => $status]);
    }
}
