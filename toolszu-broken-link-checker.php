<?php
/**
 * Plugin Name:       Toolszu Broken Link Checker
 * Description:       Finds broken links and missing images in your posts, pages and comments, logs 404 errors and fixes them with one-click redirects. Everything runs on your own site.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Toolszu
 * Author URI:        https://toolszu.com/
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       toolszu-broken-link-checker
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'TZBL_VERSION', '1.0.0' );
define( 'TZBL_FILE', __FILE__ );
define( 'TZBL_DIR', plugin_dir_path( __FILE__ ) );
define( 'TZBL_URL', plugin_dir_url( __FILE__ ) );

require_once TZBL_DIR . 'includes/class-tzbl-settings.php';
require_once TZBL_DIR . 'includes/class-tzbl-db.php';
require_once TZBL_DIR . 'includes/class-tzbl-links.php';
require_once TZBL_DIR . 'includes/class-tzbl-parser.php';
require_once TZBL_DIR . 'includes/class-tzbl-checker.php';
require_once TZBL_DIR . 'includes/class-tzbl-redirects.php';
require_once TZBL_DIR . 'includes/class-tzbl-monitor.php';
require_once TZBL_DIR . 'includes/class-tzbl-frontend.php';
require_once TZBL_DIR . 'includes/class-tzbl-email.php';
require_once TZBL_DIR . 'includes/class-tzbl-cron.php';
require_once TZBL_DIR . 'includes/class-tzbl-promo.php';
require_once TZBL_DIR . 'includes/class-tzbl-admin.php';

new TZBL_DB();
new TZBL_Parser();
new TZBL_Monitor();
new TZBL_Frontend();
new TZBL_Cron();
if ( is_admin() ) new TZBL_Admin();

register_activation_hook( __FILE__, 'tzbl_activate' );
register_deactivation_hook( __FILE__, 'tzbl_deactivate' );

function tzbl_activate() {
    TZBL_DB::install();
    TZBL_Cron::schedule();
    if ( ! get_option( TZBL_Parser::SCAN ) ) TZBL_Parser::start_scan();
}

/** Results, redirects and settings stay until the plugin is deleted. */
function tzbl_deactivate() {
    TZBL_Cron::unschedule();
}
