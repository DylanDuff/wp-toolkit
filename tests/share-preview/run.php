<?php

/**
 * Share Preview tests, run without WordPress: php tests/share-preview/run.php
 * Covers link lifecycle, copied meta, statuses, capabilities and settings
 * sanitizing against an in-memory stand-in for posts, meta and hooks.
 * Exits non-zero when any check fails.
 */

define('ABSPATH', __DIR__);
define('DDWPT_URL', 'https://example.com/wp-content/plugins/wp-toolkit/');
define('DDWPT_VERSION', 'test');

class WP_Error
{
    public function __construct(public string $code = '', public string $message = '') {}
    public function get_error_message() { return $this->message; }
}

class WP_Post
{
    public $ID;
    public $post_type   = 'post';
    public $post_status = 'draft';
    public $post_name   = '';
    public $post_title  = '';

    public function __construct(array $fields)
    {
        foreach ($fields as $key => $value) $this->$key = $value;
    }
}

class WP_Query {}

// Hooks -------------------------------------------------------------------
$GLOBALS['sp_hooks'] = [];
$GLOBALS['sp_current'] = [];
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['sp_hooks'][$hook][] = [$callback, $args]; return true; }
function add_action($hook, $callback, $priority = 10, $args = 1) { return add_filter($hook, $callback, $priority, $args); }
function remove_action() { return true; }
function is_admin() { return true; }
function current_filter() { return end($GLOBALS['sp_current']); }
function apply_filters($hook, $value, ...$args)
{
    $GLOBALS['sp_current'][] = $hook;
    foreach ($GLOBALS['sp_hooks'][$hook] ?? [] as [$callback, $count]) {
        $value = $callback(...array_slice(array_merge([$value], $args), 0, max(1, $count)));
    }
    array_pop($GLOBALS['sp_current']);
    return $value;
}
function do_action($hook, ...$args) { apply_filters($hook, ...($args ?: [null])); }

// Posts, meta and options -------------------------------------------------
$GLOBALS['sp_posts']   = [];
$GLOBALS['sp_meta']    = [];
$GLOBALS['sp_options'] = [];
$GLOBALS['sp_caps']    = ['edit_post' => true, 'publish_posts' => true];

function get_post($id) { return $GLOBALS['sp_posts'][(int) $id] ?? null; }
function get_post_meta($id, $key, $single = true) { return $GLOBALS['sp_meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value)
{
    $hook  = isset($GLOBALS['sp_meta'][$id][$key]) ? 'update_post_metadata' : 'add_post_metadata';
    $check = apply_filters($hook, null, $id, $key, $value, false);
    if ($check !== null) return $check;
    $GLOBALS['sp_meta'][$id][$key] = (string) $value;
    return true;
}
function add_post_meta($id, $key, $value) { return update_post_meta($id, $key, $value); }
function delete_post_meta($id, $key) { unset($GLOBALS['sp_meta'][$id][$key]); return true; }
function get_option($key, $default = false) { return $GLOBALS['sp_options'][$key] ?? $default; }
function current_user_can($cap) { return !empty($GLOBALS['sp_caps'][$cap]); }
function get_post_type_object($type) { return (object) ['name' => $type, 'cap' => (object) ['publish_posts' => 'publish_posts'], 'labels' => (object) ['name' => ucfirst($type) . 's']]; }
function get_post_types($args = [], $output = 'names')
{
    $names = ['post' => 'post', 'page' => 'page', 'attachment' => 'attachment'];
    return $output === 'objects' ? array_map('get_post_type_object', $names) : $names;
}
function is_post_type_viewable($type) { return true; }
function wp_timezone() { return new DateTimeZone('Australia/Sydney'); }
function absint($v) { return abs((int) $v); }
function sanitize_title($v) { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $v)), '-'); }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
function remove_accents($v) { return $v; }
function wp_json_encode($v) { return json_encode($v); }
function home_url($path = '') { return 'https://example.com' . $path; }
function user_trailingslashit($path) { return rtrim($path, '/') . '/'; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }

class SP_Test_DB
{
    public $postmeta = 'wp_postmeta';
    public $posts    = 'wp_posts';
    private $last    = [];

    public function prepare($sql, ...$args) { $this->last = $args; return $sql; }

    /** Only the find_post_by_code query: posts holding a code as token or live code. */
    public function get_col($sql)
    {
        [$token_key, $live_key, $code] = $this->last;
        $ids = [];
        foreach ($GLOBALS['sp_meta'] as $id => $meta) {
            if (($meta[$token_key] ?? null) === $code || ($meta[$live_key] ?? null) === $code) $ids[] = (string) $id;
        }
        return $ids;
    }
}
$GLOBALS['wpdb'] = new SP_Test_DB();

require dirname(__DIR__, 2) . '/inc/share-preview/class-share-preview.php';

use DDWPTweaks\Share_Preview as SP;

$failures = 0;
$count    = 0;
function check(string $name, $expected, $actual): void
{
    global $failures, $count;
    $count++;
    if ($expected === $actual) return;
    $failures++;
    echo "FAIL $name\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
}

function post(int $id, array $fields = []): WP_Post
{
    return $GLOBALS['sp_posts'][$id] = new WP_Post(['ID' => $id] + $fields);
}

function status(WP_Post $post, string $status): void
{
    $old = $post->post_status;
    $post->post_status = $status;
    SP::on_status_change($status, $old, $post);
}

SP::init();
$GLOBALS['sp_options'][SP::OPTION_TYPES] = '["post","page"]';

// 1. Settings sanitizers accept their own output (WordPress sanitizes twice on first save).
check('days: never', 'never', SP::sanitize_days('never'));
check('days: never survives a second pass', 'never', SP::sanitize_days(SP::sanitize_days('never')));
check('days: legacy 0 is never', 'never', SP::sanitize_days(0));
check('days: clamps', '365', SP::sanitize_days('900'));
check('days: number survives a second pass', '14', SP::sanitize_days(SP::sanitize_days('14')));
check('base: empty falls back', 'preview', SP::sanitize_base(''));
check('types: unknown types dropped', '["page"]', SP::sanitize_types('["page","nope"]'));
check('types: idempotent', '["page"]', SP::sanitize_types(SP::sanitize_types('["page"]')));

// Link lifecycle.
$draft = post(1, ['post_name' => 'hello-world']);
$token = SP::create_link(1, 0);
check('create: token stored', $token, SP::get_token(1));
check('create: link', 'https://example.com/?sp=hello-world-' . $token, SP::get_link($draft));
check('find: owner found', 1, SP::find_post_by_code($token)?->ID);

// 2. Copied meta.
$copy = post(2);
foreach (SP::META_KEYS as $key) {
    add_post_meta(2, $key, get_post_meta(1, $key));
}
check('copy: guard refused every key', [], $GLOBALS['sp_meta'][2] ?? []);
check('copy: duplicate post excludelist', SP::META_KEYS, apply_filters('duplicate_post_excludelist_filter', []));
check('copy: polylang copy list', ['_thumbnail_id'], apply_filters('pll_copy_post_metas', array_merge(['_thumbnail_id'], SP::META_KEYS)));

// A copy written straight to the database (bypassing the guard) still can't serve the code.
$GLOBALS['sp_meta'][2] = $GLOBALS['sp_meta'][1];
check('copy: raw copy does not own the link', '', SP::get_token(2));
check('copy: code still finds the original only', 1, SP::find_post_by_code($token)?->ID);
// Two posts both claiming the code: refuse.
$GLOBALS['sp_meta'][2][SP::META_OWNER] = '2';
check('copy: ambiguous code refused', null, SP::find_post_by_code($token));
unset($GLOBALS['sp_meta'][2]);

// 3. Leaving the preview statuses ends the link for good.
status($draft, 'trash');
check('trash: token gone', '', SP::get_token(1));
status($draft, 'draft');
check('restore: link stays dead', null, SP::find_post_by_code($token));

$token = SP::create_link(1, 0);
status($draft, 'private');
check('private: token gone', '', SP::get_token(1));

$token = SP::create_link(1, 0);
status($draft, 'pending');
check('pending: link kept', $token, SP::get_token(1));
status($draft, 'publish');
check('publish: token gone', '', SP::get_token(1));
check('publish: live code kept for the redirect', $token, get_post_meta(1, SP::META_LIVE));
check('publish: code finds the post', 1, SP::find_post_by_code($token)?->ID);

// Turning a post type off revokes its links (get_posts stubbed to this post).
function get_posts($args) { return [3]; }
function get_post_stati() { return ['draft' => 'draft']; }
post(3, ['post_type' => 'page']);
SP::create_link(3, 0);
SP::post_types_changed('["post","page"]', '["post"]');
check('type off: link revoked', '', SP::get_token(3));

// 4. Creating a link takes the publish capability; a filter can change it.
$pending = post(4, ['post_status' => 'pending']);
check('caps: editor can create', true, SP::user_can_create($pending));
$GLOBALS['sp_caps']['publish_posts'] = false;
check('caps: contributor cannot create', false, SP::user_can_create($pending));
add_filter('share_preview_capability', static fn() => 'edit_post');
check('caps: filterable', true, SP::user_can_create($pending));

// Expiry choices.
check('expiry: never', 0, SP::expiry_timestamp('never'));
check('expiry: past date refused', true, SP::expiry_timestamp('custom', '2001-01-01') instanceof WP_Error);
check('expiry: days in the future', true, SP::expiry_timestamp('3') > time() + 2 * 86400);

echo ($count - $failures) . " of $count checks passed\n";
exit($failures ? 1 : 0);
