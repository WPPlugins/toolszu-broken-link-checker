<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Plugin settings, stored in one option.
 */
class TZBL_Settings {

    const OPTION = 'tzbl_settings';

    public static function defaults() {
        return array(
            // What to scan
            'post_types'     => array( 'post', 'page' ),
            'comments'       => true,
            'images'         => true,
            'internal'       => true,
            'external'       => false, // Opt-in: checking contacts other websites.
            'exclude'        => '',
            // How to check
            'recheck_days'   => 3,
            'timeout'        => 15,
            'batch'          => 15,
            // Broken links on the site
            'display'        => 'none',
            // 404 monitor
            'monitor'        => true,
            'log_bots'       => true,
            'keep_days'      => 90,
            'ignore_404'     => '',
            // Email report
            'email_freq'     => 'off',
            'email_to'       => '',
        );
    }

    /** @var array|null Settings for this request. */
    private static $cache = null;

    public static function get() {
        if ( null === self::$cache ) {
            $saved       = get_option( self::OPTION, array() );
            self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
        }
        return self::$cache;
    }

    public static function update( $changes ) {
        update_option( self::OPTION, array_merge( self::get(), $changes ), false );
        self::$cache = null;
    }

    /** Post types that can be scanned: public ones with content. */
    public static function scannable_types() {
        $types = array();
        foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
            if ( 'attachment' === $type->name || ! post_type_supports( $type->name, 'editor' ) ) continue;
            $types[ $type->name ] = $type->labels->name;
        }
        return $types;
    }

    /** The post types chosen in the settings that still exist. */
    public static function post_types() {
        return array_values( array_intersect( (array) self::get()['post_types'], array_keys( self::scannable_types() ) ) );
    }

    /** Lines of a textarea setting, trimmed, without empty lines. */
    public static function lines( $key ) {
        return array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) self::get()[ $key ] ) ) ) );
    }

    /** Email addresses for reports. */
    public static function recipients() {
        $list = array();
        foreach ( preg_split( '/[\s,;]+/', (string) self::get()['email_to'] ) as $email ) {
            $email = sanitize_email( $email );
            if ( is_email( $email ) ) $list[] = $email;
        }
        if ( ! $list ) $list[] = get_option( 'admin_email' );
        return array_unique( $list );
    }

    /**
     * Does a URL match one of the patterns? A pattern is part of a URL ("example.com")
     * or uses * as a wildcard ("https://example.com/private/*").
     */
    public static function matches( $url, $patterns ) {
        foreach ( $patterns as $pattern ) {
            if ( false === strpos( $pattern, '*' ) ) {
                if ( false !== stripos( $url, $pattern ) ) return true;
                continue;
            }
            $regex = '#' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#i';
            if ( preg_match( $regex, $url ) ) return true;
        }
        return false;
    }
}
