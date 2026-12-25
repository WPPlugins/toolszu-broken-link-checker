<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Redirects: from an address on this site to another page or website.
 *
 * - Source: a path like /old-page/ (the query string is ignored unless the source has one).
 * - Wildcard: /old-blog/* matches everything below it; a * in the target is replaced with
 *   the matched part, so /old-blog/* → /blog/* keeps the rest of the address.
 * - Codes: 301 (moved for good), 302 and 307 (temporary), 410 (gone: no target).
 * Active redirects are kept in one cached option, so checking them costs no database query.
 */
class TZBL_Redirects {

    const CACHE = 'tzbl_redirect_map';
    const CODES = array( 301, 302, 307, 410 );

    /**
     * Clean an address on this site (old address of a redirect, or a 404 path):
     * no tags or line breaks, spaces written as %20, and only characters allowed in a
     * web address (letters and marks in any language, digits and - . _ ~ / % ! $ & ' ( ) * + , ; = : @ ?).
     * "*" stays: it is the wildcard.
     */
    public static function sanitize_source( $source ) {
        // Decode %XX first so encoded addresses (spaces, Hindi and other languages) keep working.
        $source = sanitize_text_field( wp_check_invalid_utf8( rawurldecode( (string) $source ) ) );
        $source = str_replace( ' ', '%20', $source ); // Spaces stay, written the web way.
        // \pM keeps the vowel signs and accents of Hindi and other languages.
        return (string) preg_replace( '#[^\pL\pM\pN\-._~/%!$&\'()*+,;=:@?]#u', '', $source );
    }

    /** "/Old-Page/?a=1" → "/old-page?a=1". Full URLs of this site become paths. */
    public static function normalize_source( $source ) {
        $source = trim( (string) $source );
        if ( '' === $source ) return '';
        if ( preg_match( '#^https?://#i', $source ) ) {
            $source = esc_url_raw( $source, array( 'http', 'https' ) );
            if ( '' === $source || ! TZBL_Parser::is_internal( $source ) ) return '';
            $parts  = wp_parse_url( $source );
            $source = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
        }
        $source = self::sanitize_source( $source );
        if ( '' === $source ) return '';
        $source = '/' . ltrim( $source, '/' );
        $source = preg_replace( '/#.*$/', '', $source );
        list( $path, $query ) = array_pad( explode( '?', $source, 2 ), 2, '' );
        $path = rtrim( $path, '/' );
        if ( '' === $path ) $path = '/';
        return strtolower( $path ) . ( '' !== $query ? '?' . $query : '' );
    }

    /** Full target URL (http or https only): paths are on this site. */
    public static function normalize_target( $target ) {
        $target = trim( wp_strip_all_tags( (string) $target ) );
        if ( '' === $target ) return '';
        // Validate: only http(s) addresses or paths on this site (no javascript:, data:, mailto: and so on).
        if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $target ) && ! preg_match( '#^https?://#i', $target ) ) return '';
        if ( ! preg_match( '#^https?://#i', $target ) ) $target = home_url( '/' . ltrim( self::sanitize_source( $target ), '/' ) );
        $target = esc_url_raw( $target, array( 'http', 'https' ) );
        $parts  = wp_parse_url( $target );
        // Validate: a full http(s) address with a host name.
        return ( ! empty( $parts['scheme'] ) && ! empty( $parts['host'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) ? $target : '';
    }

    public static function all() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', TZBL_DB::redirects() ) );
    }

    public static function get( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', TZBL_DB::redirects(), $id ) );
    }

    /**
     * Add or update a redirect. A redirect with the same source is updated.
     *
     * @return int|WP_Error Redirect id.
     */
    public static function save( $source, $target, $code = 301, $note = '', $id = 0 ) {
        global $wpdb;
        $source = self::normalize_source( $source );
        $code   = in_array( (int) $code, self::CODES, true ) ? (int) $code : 301;
        $target = 410 === $code ? '' : self::normalize_target( $target );

        if ( '' === $source || '/' === $source ) {
            return new WP_Error( 'source', __( 'Enter the old address on this site, like /old-page/.', 'toolszu-broken-link-checker' ) );
        }
        if ( strlen( $source ) > 190 ) {
            return new WP_Error( 'source', __( 'The old address is too long.', 'toolszu-broken-link-checker' ) );
        }
        if ( 410 !== $code && '' === $target ) {
            return new WP_Error( 'target', __( 'Enter where visitors should go.', 'toolszu-broken-link-checker' ) );
        }
        if ( 410 !== $code && TZBL_Parser::is_internal( $target ) && false === strpos( $source, '*' ) && self::normalize_source( $target ) === $source ) {
            return new WP_Error( 'loop', __( 'The redirect points to itself.', 'toolszu-broken-link-checker' ) );
        }

        $table = TZBL_DB::redirects();
        if ( ! $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source = %s', $table, $source ) );
        }
        $data = array(
            'source' => $source,
            'target' => $target,
            'code'   => $code,
            'note'   => mb_substr( sanitize_text_field( $note ), 0, 190 ),
        );
        if ( $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->update( $table, $data, array( 'id' => (int) $id ) );
        } else {
            $data['created'] = TZBL_DB::now();
            $data['enabled'] = 1;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table
            $wpdb->insert( $table, $data );
            $id = (int) $wpdb->insert_id;
        }
        self::rebuild();
        // A fixed 404 leaves the 404 list.
        if ( false === strpos( $source, '*' ) ) TZBL_Monitor::forget( $source );
        return (int) $id;
    }

    public static function delete( $ids ) {
        global $wpdb;
        foreach ( array_filter( array_map( 'intval', (array) $ids ) ) as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->delete( TZBL_DB::redirects(), array( 'id' => $id ) );
        }
        self::rebuild();
    }

    public static function set_enabled( $ids, $on ) {
        global $wpdb;
        foreach ( array_filter( array_map( 'intval', (array) $ids ) ) as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->update( TZBL_DB::redirects(), array( 'enabled' => $on ? 1 : 0 ), array( 'id' => $id ) );
        }
        self::rebuild();
    }

    /** Store active redirects in one option for fast matching. */
    public static function rebuild() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, target, code FROM %i WHERE enabled = 1', TZBL_DB::redirects() ) );
        $map  = array( 'exact' => array(), 'wild' => array() );
        foreach ( (array) $rows as $row ) {
            $item = array( (int) $row->id, (string) $row->target, (int) $row->code );
            if ( '*' === substr( $row->source, -1 ) ) {
                $map['wild'][] = array_merge( array( substr( $row->source, 0, -1 ) ), $item );
            } else {
                $map['exact'][ $row->source ] = $item;
            }
        }
        // Longest wildcard first, so the most specific one wins.
        usort( $map['wild'], function ( $a, $b ) {
            return strlen( $b[0] ) - strlen( $a[0] );
        } );
        update_option( self::CACHE, $map, true );
    }

    /**
     * The redirect for a request, if any.
     *
     * @param string $path  Request path, relative to the site's home.
     * @param string $query Query string, without "?".
     * @return array|null id, target, code
     */
    public static function match( $path, $query ) {
        $map = get_option( self::CACHE );
        if ( ! is_array( $map ) || ( empty( $map['exact'] ) && empty( $map['wild'] ) ) ) return null;

        $key = strtolower( rtrim( $path, '/' ) );
        if ( '' === $key ) $key = '/';

        if ( '' !== $query && isset( $map['exact'][ $key . '?' . $query ] ) ) {
            return self::item( $map['exact'][ $key . '?' . $query ], '' );
        }
        if ( isset( $map['exact'][ $key ] ) ) return self::item( $map['exact'][ $key ], '' );

        foreach ( $map['wild'] as $wild ) {
            $prefix = $wild[0];
            if ( 0 === strpos( $key . '/', rtrim( $prefix, '/' ) . '/' ) || 0 === strpos( $key, $prefix ) ) {
                $rest = ltrim( (string) substr( $key, strlen( rtrim( $prefix, '/' ) ) ), '/' );
                return self::item( array( $wild[1], $wild[2], $wild[3] ), $rest );
            }
        }
        return null;
    }

    private static function item( $item, $rest ) {
        list( $id, $target, $code ) = $item;
        if ( false !== strpos( $target, '*' ) ) $target = str_replace( '*', $rest, $target );
        return array( 'id' => $id, 'target' => $target, 'code' => $code );
    }

    public static function hit( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', TZBL_DB::redirects(), TZBL_DB::now(), $id ) );
    }

    /**
     * Import redirects from CSV text: source,target,code (code optional). A header row is skipped.
     *
     * @return array added, skipped
     */
    /**
     * Import redirects from CSV text: old address, new address, code (optional).
     * Every value is sanitized and validated here, and again in save().
     */
    public static function import_csv( $text ) {
        $added   = 0;
        $skipped = 0;
        $lines   = array_slice( preg_split( '/\R/', (string) $text ), 0, 5000 ); // Large files are cut at 5,000 rows.
        foreach ( $lines as $line ) {
            if ( '' === trim( $line ) ) continue;
            $cols = str_getcsv( $line );
            $raw  = trim( wp_strip_all_tags( (string) ( $cols[0] ?? '' ) ) );
            if ( '' === $raw || in_array( strtolower( $raw ), array( 'source', 'from', 'old' ), true ) ) continue; // header row
            // Sanitize: full addresses with esc_url_raw(), paths with sanitize_source() (decodes %20 first, then sanitize_text_field()).
            $src  = preg_match( '#^https?://#i', $raw ) ? esc_url_raw( $raw, array( 'http', 'https' ) ) : self::sanitize_source( $raw );
            $dest = trim( (string) ( $cols[1] ?? '' ) );
            $dest = preg_match( '#^https?://#i', $dest ) ? esc_url_raw( $dest, array( 'http', 'https' ) ) : self::sanitize_source( $dest );
            $code = isset( $cols[2] ) ? absint( trim( (string) $cols[2] ) ) : 301;
            if ( ! in_array( $code, self::CODES, true ) ) $code = 301;
            if ( '' === $src ) {
                $skipped++;
                continue;
            }
            $result = self::save( $src, $dest, $code );
            if ( is_wp_error( $result ) ) {
                $skipped++;
            } else {
                $added++;
            }
        }
        return array( 'added' => $added, 'skipped' => $skipped );
    }
}
