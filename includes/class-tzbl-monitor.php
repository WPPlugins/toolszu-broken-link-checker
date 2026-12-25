<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Runs the redirects and logs 404 errors on the site.
 *
 * The 404 log keeps the address, how often it was asked for (by visitors and by bots),
 * the last page that linked to it and when. IP addresses are never stored.
 */
class TZBL_Monitor {

    const MAX_ROWS = 5000;

    public function __construct() {
        add_action( 'template_redirect', array( __CLASS__, 'handle' ), 1 );
    }

    /** The request path relative to the site's home (sites in a subfolder too), and the query. */
    public static function request() {
        $uri   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
        $path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
        $query = sanitize_text_field( (string) wp_parse_url( $uri, PHP_URL_QUERY ) );
        $home  = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
        if ( '' !== $home && 0 === stripos( $path, $home ) ) $path = substr( $path, strlen( $home ) );
        $path = '/' . ltrim( TZBL_Redirects::sanitize_source( $path ), '/' ); // Decodes and cleans, like saved redirects.
        return array( $path, $query );
    }

    public static function handle() {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) return;
        list( $path, $query ) = self::request();

        $redirect = TZBL_Redirects::match( $path, $query );
        if ( $redirect ) {
            TZBL_Redirects::hit( $redirect['id'] );
            if ( 410 === $redirect['code'] ) {
                global $wp_query;
                $wp_query->set_404();
                status_header( 410 );
                nocache_headers();
                return;
            }
            $target = $redirect['target'];
            $here   = self::normalize( $path );
            if ( $target && ( ! TZBL_Parser::is_internal( $target ) || TZBL_Redirects::normalize_source( $target ) !== $here ) ) {
                // Internal targets use wp_safe_redirect; outside websites were entered by an administrator.
                if ( TZBL_Parser::is_internal( $target ) ) {
                    wp_safe_redirect( $target, $redirect['code'], 'Toolszu Broken Link Checker' );
                } else {
                    wp_redirect( $target, $redirect['code'], 'Toolszu Broken Link Checker' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target set by an administrator
                }
                exit;
            }
        }

        // An address made only of tags or odd characters cleans down to "/"; nothing useful to log.
        if ( '/' === $path ) return;
        if ( is_404() && TZBL_Settings::get()['monitor'] ) self::record( $path, $query );
    }

    private static function normalize( $path ) {
        return TZBL_Redirects::normalize_source( $path );
    }

    public static function is_bot( $agent ) {
        if ( '' === $agent ) return true;
        return (bool) preg_match( '/bot|crawl|spider|slurp|fetch|scan|curl|wget|python|java\/|go-http|headless|lighthouse|preview|monitor|facebookexternalhit|embedly|semrush|ahrefs|mj12|dotbot|petal|bytespider|gptbot|claude|perplexity|ccbot/i', $agent );
    }

    private static function record( $path, $query ) {
        global $wpdb;
        $settings = TZBL_Settings::get();
        $agent    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( false !== strpos( $agent, 'ToolszuLinkChecker' ) ) return; // the plugin's own checks
        $bot      = self::is_bot( $agent );
        if ( $bot && ! $settings['log_bots'] ) return;

        $url = $path . ( '' !== $query ? '?' . $query : '' );
        $url = mb_substr( $url, 0, 1000 );
        if ( TZBL_Settings::matches( $url, TZBL_Settings::lines( 'ignore_404' ) ) ) return;

        // The page that linked here, without its query string (which can hold private data).
        $referrer = '';
        $raw      = wp_get_raw_referer();
        if ( $raw ) {
            $parts    = wp_parse_url( $raw );
            $referrer = isset( $parts['host'] ) ? mb_substr( $parts['host'] . ( $parts['path'] ?? '' ), 0, 190 ) : '';
        }

        $now   = TZBL_DB::now();
        $table = TZBL_DB::not_found();
        $hash  = md5( strtolower( $url ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table, one row per address
        $id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $table, $hash ) );
        if ( $id ) {
            $col = $bot ? 'bot_hits' : 'hits';
            if ( '' !== $referrer ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + 1, last_seen = %s, referrer = %s WHERE id = %d', $table, $col, $col, $now, $referrer, $id ) );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + 1, last_seen = %s WHERE id = %d', $table, $col, $col, $now, $id ) );
            }
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table
            $wpdb->insert( $table, array(
                'url_hash'   => $hash,
                'url'        => $url,
                'hits'       => $bot ? 0 : 1,
                'bot_hits'   => $bot ? 1 : 0,
                'referrer'   => $referrer,
                'first_seen' => $now,
                'last_seen'  => $now,
            ) );
        }
        delete_transient( 'tzbl_404_counts' );
    }

    /** Remove an address from the 404 list (after a redirect was made for it). */
    public static function forget( $source ) {
        global $wpdb;
        $table = TZBL_DB::not_found();
        foreach ( array( $source, $source . '/', rtrim( $source, '/' ) ) as $variant ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->delete( $table, array( 'url_hash' => md5( strtolower( $variant ) ) ) );
        }
        delete_transient( 'tzbl_404_counts' );
    }

    public static function delete( $ids ) {
        global $wpdb;
        foreach ( array_filter( array_map( 'intval', (array) $ids ) ) as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->delete( TZBL_DB::not_found(), array( 'id' => $id ) );
        }
        delete_transient( 'tzbl_404_counts' );
    }

    public static function clear() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', TZBL_DB::not_found() ) );
        delete_transient( 'tzbl_404_counts' );
    }

    /** Delete old entries and keep the log a sensible size. */
    public static function prune() {
        global $wpdb;
        $table = TZBL_DB::not_found();
        $days  = max( 1, (int) TZBL_Settings::get()['keep_days'] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $table, TZBL_DB::now( -$days * DAY_IN_SECONDS ) ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        if ( $rows > self::MAX_ROWS ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY (hits + bot_hits) ASC, last_seen ASC LIMIT %d', $table, $rows - self::MAX_ROWS ) );
            self::delete( $ids );
        }
        delete_transient( 'tzbl_404_counts' );
    }

    /** Addresses and hits seen in the last 7 days. */
    public static function counts() {
        $counts = get_transient( 'tzbl_404_counts' );
        if ( is_array( $counts ) ) return $counts;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT COUNT(*) AS urls, COALESCE(SUM(hits), 0) AS hits, COALESCE(SUM(bot_hits), 0) AS bots FROM %i WHERE last_seen >= %s',
            TZBL_DB::not_found(), TZBL_DB::now( -7 * DAY_IN_SECONDS )
        ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient
        $all    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', TZBL_DB::not_found() ) );
        $counts = array(
            'urls'  => (int) ( $row->urls ?? 0 ),
            'hits'  => (int) ( $row->hits ?? 0 ),
            'bots'  => (int) ( $row->bots ?? 0 ),
            'total' => $all,
        );
        set_transient( 'tzbl_404_counts', $counts, 10 * MINUTE_IN_SECONDS );
        return $counts;
    }

    /**
     * One page of the 404 log.
     *
     * @param array $args who (all|humans|bots), search, orderby (hits|last_seen|url), order, page, per_page.
     */
    public static function query( $args ) {
        global $wpdb;
        $args   = wp_parse_args( $args, array( 'who' => 'all', 'search' => '', 'orderby' => 'hits', 'order' => 'desc', 'page' => 1, 'per_page' => 30 ) );
        $where  = array( '1=1' );
        $params = array();
        if ( 'humans' === $args['who'] ) $where[] = 'hits > 0';
        if ( 'bots' === $args['who'] ) $where[] = 'hits = 0';
        if ( '' !== $args['search'] ) {
            $where[]  = '(url LIKE %s OR referrer LIKE %s)';
            $like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $order   = 'asc' === strtolower( $args['order'] ) ? 'ASC' : 'DESC';
        $columns = array( 'hits' => '(hits + bot_hits)', 'last_seen' => 'last_seen', 'url' => 'url' );
        $by      = $columns[ $args['orderby'] ] ?? $columns['hits'];
        $per     = max( 1, min( 200, (int) $args['per_page'] ) );
        $offset  = ( max( 1, (int) $args['page'] ) - 1 ) * $per;
        $sql     = implode( ' AND ', $where );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql and $by are built from fixed strings above; values are placeholders
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $sql", array_merge( array( TZBL_DB::not_found() ), $params ) ) );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $sql ORDER BY $by $order, id DESC LIMIT %d OFFSET %d", array_merge( array( TZBL_DB::not_found() ), $params, array( $per, $offset ) ) ) );
        // phpcs:enable
        return array( 'rows' => (array) $rows, 'total' => $total );
    }

    /** A likely new home for a missing page: a published post whose slug matches the last part of the address. */
    public static function suggest( $url ) {
        $path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
        if ( '' === $path ) return '';
        $slug = sanitize_title( preg_replace( '/\.(html?|php|aspx?)$/i', '', basename( $path ) ) );
        if ( '' === $slug || is_numeric( $slug ) ) return '';

        $types = get_post_types( array( 'public' => true ) );
        unset( $types['attachment'] );
        $found = get_posts( array(
            'name'           => $slug,
            'post_type'      => array_values( $types ),
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ) );
        if ( ! $found ) {
            // Similar title: the meaningful words of the old address.
            $words = array_filter( explode( '-', $slug ), function ( $w ) {
                return strlen( $w ) > 3;
            } );
            $words = array_values( $words );
            // Try the first 4 words, then 3, then 2: every word must appear in the post.
            for ( $take = min( 4, count( $words ) ); $take >= 2 && ! $found; $take-- ) {
                $found = get_posts( array(
                    's'              => implode( ' ', array_slice( $words, 0, $take ) ),
                    'post_type'      => array_values( $types ),
                    'post_status'    => 'publish',
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                ) );
            }
        }
        return $found ? (string) get_permalink( (int) $found[0] ) : '';
    }
}
