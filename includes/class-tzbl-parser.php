<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Finds links and images in posts and comments.
 *
 * The first scan reads every published post (and approved comment) in small batches.
 * After that, a post or comment is read again only when it is saved, so the full
 * scan never has to run twice.
 */
class TZBL_Parser {

    const SCAN = 'tzbl_scan';

    /** @var array<string,int> Link ids found in this request, by URL hash. */
    private static $ids = array();

    public function __construct() {
        add_action( 'wp_after_insert_post', array( __CLASS__, 'post_changed' ), 20, 2 );
        add_action( 'deleted_post', array( __CLASS__, 'post_deleted' ) );
        add_action( 'wp_insert_comment', array( __CLASS__, 'comment_changed' ) );
        add_action( 'edit_comment', array( __CLASS__, 'comment_changed' ) );
        add_action( 'wp_set_comment_status', array( __CLASS__, 'comment_changed' ) );
        add_action( 'deleted_comment', array( __CLASS__, 'comment_deleted' ) );
    }

    /* ---------------------------------------------------------------- Keeping up to date */

    public static function post_changed( $post_id, $post ) {
        if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) return;
        if ( 'publish' === $post->post_status && in_array( $post->post_type, TZBL_Settings::post_types(), true ) ) {
            self::parse_post( $post );
        } else {
            self::save( 'post', (int) $post_id, array() );
        }
    }

    public static function post_deleted( $post_id ) {
        self::save( 'post', (int) $post_id, array() );
    }

    public static function comment_changed( $comment_id ) {
        $comment = get_comment( $comment_id );
        if ( ! $comment ) return;
        if ( TZBL_Settings::get()['comments'] && '1' === (string) $comment->comment_approved ) {
            self::parse_comment( $comment );
        } else {
            self::save( 'comment', (int) $comment->comment_ID, array() );
        }
    }

    public static function comment_deleted( $comment_id ) {
        self::save( 'comment', (int) $comment_id, array() );
    }

    /* ---------------------------------------------------------------- Full scan */

    /** Start (or restart) reading every post and comment. Check results are kept. */
    public static function start_scan() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', TZBL_DB::instances() ) );
        update_option( self::SCAN, array(
            'phase'    => 'posts',
            'cursor'   => 0,
            'started'  => time(),
            'finished' => 0,
            'total'    => self::count_sources(),
            'done'     => 0,
        ), false );
        TZBL_Links::flush();
    }

    public static function scan_state() {
        $scan = get_option( self::SCAN );
        return is_array( $scan ) ? $scan : array( 'phase' => 'done', 'cursor' => 0, 'started' => 0, 'finished' => 0, 'total' => 0, 'done' => 0 );
    }

    public static function is_scanning() {
        return 'done' !== self::scan_state()['phase'];
    }

    /** Posts and comments the full scan will read. */
    public static function count_sources() {
        global $wpdb;
        $types = TZBL_Settings::post_types();
        $total = 0;
        if ( $types ) {
            $in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above
            $total += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ) );
        }
        if ( TZBL_Settings::get()['comments'] ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count only
            $total += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = '1'" );
        }
        return $total;
    }

    /**
     * Read the next posts or comments of the full scan.
     *
     * @param int   $limit    Most items to read.
     * @param float $deadline microtime() to stop at.
     * @return int Items read.
     */
    public static function scan_batch( $limit, $deadline ) {
        global $wpdb;
        $scan = self::scan_state();
        $read = 0;

        while ( 'done' !== $scan['phase'] && $read < $limit && microtime( true ) < $deadline ) {
            $ids = array();
            if ( 'posts' === $scan['phase'] ) {
                $types = TZBL_Settings::post_types();
                if ( $types ) {
                    $in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above
                    $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ($in) ORDER BY ID LIMIT %d", array_merge( array( $scan['cursor'] ), $types, array( 10 ) ) ) );
                }
                foreach ( $ids as $id ) {
                    $post = get_post( (int) $id );
                    if ( $post ) self::parse_post( $post );
                    $scan['cursor'] = (int) $id;
                    $read++;
                    $scan['done']++;
                }
                if ( count( $ids ) < 10 ) {
                    $scan['phase']  = TZBL_Settings::get()['comments'] ? 'comments' : 'done';
                    $scan['cursor'] = 0;
                }
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ids only
                $ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID > %d AND comment_approved = '1' ORDER BY comment_ID LIMIT %d", $scan['cursor'], 20 ) );
                foreach ( $ids as $id ) {
                    $comment = get_comment( (int) $id );
                    if ( $comment ) self::parse_comment( $comment );
                    $scan['cursor'] = (int) $id;
                    $read++;
                    $scan['done']++;
                }
                if ( count( $ids ) < 20 ) $scan['phase'] = 'done';
            }
        }

        if ( 'done' === $scan['phase'] && ! $scan['finished'] ) {
            $scan['finished'] = time();
            TZBL_Links::delete_orphans();
        }
        update_option( self::SCAN, $scan, false );
        if ( $read ) TZBL_Links::flush();
        return $read;
    }

    /* ---------------------------------------------------------------- Reading content */

    public static function parse_post( WP_Post $post ) {
        $base  = get_permalink( $post );
        $items = self::extract( (string) $post->post_content, $base ? $base : home_url( '/' ) );
        self::save( 'post', (int) $post->ID, $items );
    }

    public static function parse_comment( $comment ) {
        $items = self::extract( (string) $comment->comment_content, get_permalink( (int) $comment->comment_post_ID ) ?: home_url( '/' ) );
        self::save( 'comment', (int) $comment->comment_ID, $items );
    }

    /**
     * Links and images in some HTML.
     *
     * @return array[] Each: url (normalised, used for checking), raw (as written, used for
     *                 editing), kind (link|image), anchor (link text or image alt).
     */
    public static function extract( $html, $base ) {
        $settings = TZBL_Settings::get();
        $exclude  = TZBL_Settings::lines( 'exclude' );
        $found    = array();
        if ( '' === trim( $html ) ) return $found;

        $attr = '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))';

        if ( preg_match_all( '#<a\s[^>]*?\bhref' . $attr . '[^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER ) ) {
            foreach ( $m as $match ) {
                $raw = self::attr_value( $match );
                $found[] = array( 'raw' => $raw, 'kind' => 'link', 'anchor' => self::text( $match[4] ) );
            }
        }
        if ( $settings['images'] && preg_match_all( '#<img\s[^>]*?\bsrc' . $attr . '[^>]*>#is', $html, $m, PREG_SET_ORDER ) ) {
            foreach ( $m as $match ) {
                $alt = preg_match( '#\balt' . $attr . '#i', $match[0], $a ) ? self::attr_value( $a ) : '';
                $found[] = array( 'raw' => self::attr_value( $match ), 'kind' => 'image', 'anchor' => self::text( $alt ) );
            }
        }

        $items = array();
        foreach ( $found as $item ) {
            $url = self::normalize( $item['raw'], $base );
            if ( ! $url ) continue;
            $internal = self::is_internal( $url );
            if ( ( $internal && ! $settings['internal'] ) || ( ! $internal && ! $settings['external'] ) ) continue;
            if ( $exclude && TZBL_Settings::matches( $url, $exclude ) ) continue;
            $item['url'] = $url;
            $items[]     = $item;
        }
        return $items;
    }

    /** The value of a matched attribute: double-quoted, single-quoted or unquoted. */
    private static function attr_value( $match ) {
        foreach ( array( 1, 2, 3 ) as $i ) {
            if ( isset( $match[ $i ] ) && '' !== $match[ $i ] ) return $match[ $i ];
        }
        return '';
    }

    private static function text( $html ) {
        $text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
        return mb_substr( $text, 0, 190 );
    }

    /**
     * A full http(s) URL to check, or '' for links that can't be checked
     * (anchors, mailto:, tel:, javascript:, data: and the like).
     */
    public static function normalize( $raw, $base = '' ) {
        $url = trim( html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( '' === $url || '#' === $url[0] ) return '';
        if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) && ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) return '';
        if ( preg_match( '/^\{\{|\[\w/', $url ) ) return ''; // template tags and shortcodes

        if ( 0 === strpos( $url, '//' ) ) {
            $url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
        } elseif ( ! preg_match( '#^https?://#i', $url ) ) {
            $url = WP_Http::make_absolute_url( $url, $base ? $base : home_url( '/' ) );
        }

        $url = preg_replace( '/#.*$/s', '', $url );
        $url = str_replace( ' ', '%20', $url );
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! $host || strlen( $url ) > 2000 ) return '';
        // Lower-case the scheme and host only: paths can be case-sensitive.
        $url = preg_replace_callback( '#^(https?://)([^/?]+)#i', function ( $m ) {
            return strtolower( $m[1] . $m[2] );
        }, $url );
        return $url;
    }

    /** Is the URL on this website (with or without www)? */
    public static function is_internal( $url ) {
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        $home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        return preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home );
    }

    /* ---------------------------------------------------------------- Saving */

    /**
     * Replace what is stored for one post or comment.
     *
     * @param string $type  post|comment
     * @param int    $id    Post or comment id.
     * @param array  $items From extract().
     */
    public static function save( $type, $id, $items ) {
        global $wpdb;
        $table = TZBL_DB::instances();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $old = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT link_id FROM %i WHERE source_type = %s AND source_id = %d', $table, $type, $id ) ) );
        if ( ! $old && ! $items ) return;

        if ( $old ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_type = %s AND source_id = %d', $table, $type, $id ) );
        }

        $seen = array();
        foreach ( $items as $item ) {
            $key = $item['kind'] . '|' . $item['raw'];
            if ( isset( $seen[ $key ] ) ) continue; // the same link twice in one post counts once
            $seen[ $key ] = true;
            $link_id = self::link_id( $item['url'] );
            if ( ! $link_id ) continue;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table
            $wpdb->insert( $table, array(
                'link_id'     => $link_id,
                'source_type' => $type,
                'source_id'   => $id,
                'kind'        => $item['kind'],
                'raw'         => $item['raw'],
                'anchor'      => $item['anchor'],
            ), array( '%d', '%s', '%d', '%s', '%s', '%s' ) );
        }

        if ( $old ) TZBL_Links::delete_orphans( $old );
        TZBL_Links::flush();
    }

    /** Id of the row for a URL, made if it is new (new URLs are checked on the next run). */
    private static function link_id( $url ) {
        global $wpdb;
        $hash = md5( $url );
        if ( isset( self::$ids[ $hash ] ) ) return self::$ids[ $hash ];

        $table = TZBL_DB::links();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $table, $hash ) );
        if ( ! $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table
            $ok = $wpdb->insert( $table, array(
                'url_hash'   => $hash,
                'url'        => $url,
                'host'       => substr( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), 0, 190 ),
                'internal'   => self::is_internal( $url ) ? 1 : 0,
                'status'     => 'pending',
                'next_check' => TZBL_DB::now(),
                'created'    => TZBL_DB::now(),
            ) );
            if ( $ok ) {
                $id = (int) $wpdb->insert_id;
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- added by another request at the same time
                $id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $table, $hash ) );
            }
        }
        self::$ids[ $hash ] = $id;
        return $id;
    }
}
