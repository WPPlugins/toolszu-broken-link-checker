<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Database tables:
 * - links:     one row per unique URL, with its check result
 * - instances: where each URL appears (post or comment, link or image)
 * - 404s:      missing pages visitors and bots asked for (no IP addresses)
 * - redirects: redirects made in the plugin
 */
class TZBL_DB {

    const VERSION = '1';

    public function __construct() {
        add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ) );
    }

    public static function links() {
        global $wpdb;
        return $wpdb->prefix . 'tzbl_links';
    }

    public static function instances() {
        global $wpdb;
        return $wpdb->prefix . 'tzbl_instances';
    }

    public static function not_found() {
        global $wpdb;
        return $wpdb->prefix . 'tzbl_404';
    }

    public static function redirects() {
        global $wpdb;
        return $wpdb->prefix . 'tzbl_redirects';
    }

    public static function maybe_install() {
        if ( get_option( 'tzbl_db_version' ) !== self::VERSION ) self::install();
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset   = $wpdb->get_charset_collate();
        $links     = self::links();
        $instances = self::instances();
        $not_found = self::not_found();
        $redirects = self::redirects();

        dbDelta( "CREATE TABLE {$links} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url_hash char(32) NOT NULL,
            url text NOT NULL,
            host varchar(190) NOT NULL DEFAULT '',
            internal tinyint(1) unsigned NOT NULL DEFAULT 0,
            status varchar(12) NOT NULL DEFAULT 'pending',
            http_code smallint(5) unsigned NOT NULL DEFAULT 0,
            error varchar(190) NOT NULL DEFAULT '',
            final_url text NULL,
            redirects tinyint(3) unsigned NOT NULL DEFAULT 0,
            response_ms int(10) unsigned NOT NULL DEFAULT 0,
            fails tinyint(3) unsigned NOT NULL DEFAULT 0,
            checks int(10) unsigned NOT NULL DEFAULT 0,
            first_fail datetime NULL,
            last_check datetime NULL,
            next_check datetime NOT NULL,
            dismissed tinyint(1) unsigned NOT NULL DEFAULT 0,
            created datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY status (status,dismissed),
            KEY next_check (next_check)
        ) {$charset};" );

        dbDelta( "CREATE TABLE {$instances} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            link_id bigint(20) unsigned NOT NULL,
            source_type varchar(10) NOT NULL DEFAULT 'post',
            source_id bigint(20) unsigned NOT NULL,
            kind varchar(5) NOT NULL DEFAULT 'link',
            raw text NOT NULL,
            anchor varchar(190) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY link_id (link_id),
            KEY source (source_type,source_id)
        ) {$charset};" );

        dbDelta( "CREATE TABLE {$not_found} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url_hash char(32) NOT NULL,
            url text NOT NULL,
            hits int(10) unsigned NOT NULL DEFAULT 0,
            bot_hits int(10) unsigned NOT NULL DEFAULT 0,
            referrer varchar(190) NOT NULL DEFAULT '',
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY last_seen (last_seen)
        ) {$charset};" );

        dbDelta( "CREATE TABLE {$redirects} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source varchar(190) NOT NULL,
            target text NOT NULL,
            code smallint(5) unsigned NOT NULL DEFAULT 301,
            hits int(10) unsigned NOT NULL DEFAULT 0,
            last_hit datetime NULL,
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            note varchar(190) NOT NULL DEFAULT '',
            created datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY source (source)
        ) {$charset};" );

        update_option( 'tzbl_db_version', self::VERSION, false );
    }

    /** Current time for the plugin's datetime columns (UTC). */
    public static function now( $offset = 0 ) {
        return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
    }
}
