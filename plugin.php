<?php

/**
 * Plugin Name: WP Toolkit
 * Description: Modular WP admin tweaks loaded from individual drop-in files.
 * Version: 1.6.7
 * Author:      Dylan Duff
 * Author URI:  https://dylanduff.com
 * GitHub URI:  https://github.com/DylanDuff/wp-toolkit
 */

defined('ABSPATH') || exit;

define('DDWPT_VERSION', get_file_data(__FILE__, ['Version' => 'Version'])['Version'] ?? '1.0.0');
define('DDWPT_URL', plugin_dir_url(__FILE__));

require_once __DIR__ . '/inc/class-migrations.php';
require_once __DIR__ . '/inc/class-bricks-tags.php';
require_once __DIR__ . '/inc/class-tweak-loader.php';
require_once __DIR__ . '/inc/class-knowledge-base.php';
require_once __DIR__ . '/inc/class-settings-layout.php';
require_once __DIR__ . '/inc/class-plugin.php';
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$myUpdateChecker = PucFactory::buildUpdateChecker(
    'https://github.com/DylanDuff/wp-toolkit/',
    __FILE__,
    'wp-toolkit'
);

$myUpdateChecker->setBranch('main');
$myUpdateChecker->getVcsApi()->enableReleaseAssets();

// Rules added by tweaks (Share Preview links, CPTs) were rebuilt on init of
// this request, so flushing would write them back. Dropping the stored rules
// makes WordPress rebuild them without the toolkit on the next request.
register_deactivation_hook(__FILE__, static function () {
    delete_option('rewrite_rules');
});

add_action('plugins_loaded', function () {
    // Renamed option keys must be in place before tweak files read them.
    DDWPTweaks\Migrations::run();

    // Tweak runner always boots — CPTs, ACF, GTM etc. must register on every request.
    $tweaks = (new DDWPTweaks\Tweak_Loader())->load_all();

    // Admin UI only needed in the dashboard and AJAX context.
    if (is_admin()) {
        new DDWPTweaks\Plugin($tweaks);
    }
});
