<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Reading and changing the list of links: counts, filters, search,
 * and the actions that edit links in posts and comments.
 */
class TZBL_Links {

    const STATUSES = array( 'broken', 'redirect', 'warning', 'ok', 'pending' );

    public static function get( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', TZBL_DB::links(), $id ) );
    }

    /** Forget cached counts and the list of broken links shown on the site. */
    public static function flush() {
        delete_transient( 'tzbl_counts' );
        delete_transient( 'tzbl_broken_urls' );
    }

    /** Links per status, plus dismissed and total. Cached until something changes. */
    public static function counts() {
        $counts = get_transient( 'tzbl_counts' );
        if ( is_array( $counts ) ) return $counts;

        global $wpdb;
        $counts = array_fill_keys( array_merge( self::STATUSES, array( 'dismissed', 'total', 'broken_images' ) ), 0 );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, dismissed, COUNT(*) AS n FROM %i GROUP BY status, dismissed', TZBL_DB::links() ) );
        foreach ( (array) $rows as $row ) {
            $counts['total'] += (int) $row->n;
            if ( (int) $row->dismissed ) {
                $counts['dismissed'] += (int) $row->n;
            } elseif ( isset( $counts[ $row->status ] ) ) {
                $counts[ $row->status ] += (int) $row->n;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient
        $counts['broken_images'] = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT l.id) FROM %i l JOIN %i i ON i.link_id = l.id WHERE l.status = 'broken' AND l.dismissed = 0 AND i.kind = 'image'",
            TZBL_DB::links(), TZBL_DB::instances()
        ) );
        set_transient( 'tzbl_counts', $counts, HOUR_IN_SECONDS );
        return $counts;
    }

    /**
     * One page of links.
     *
     * @param array $args status (all|broken|redirect|warning|ok|pending|dismissed), kind (link|image),
     *                    place (internal|external), search, orderby, order, page, per_page.
     * @return array rows, total
     */
    public static function query( $args ) {
        global $wpdb;
        $args = wp_parse_args( $args, array(
            'status' => 'all', 'kind' => '', 'place' => '', 'search' => '',
            'orderby' => 'status', 'order' => 'asc', 'page' => 1, 'per_page' => 30,
        ) );

        $links     = TZBL_DB::links();
        $instances = TZBL_DB::instances();
        $where     = array( '1=1' );
        $params    = array();

        if ( 'dismissed' === $args['status'] ) {
            $where[] = 'l.dismissed = 1';
        } elseif ( in_array( $args['status'], self::STATUSES, true ) ) {
            $where[]  = 'l.dismissed = 0 AND l.status = %s';
            $params[] = $args['status'];
        }
        if ( in_array( $args['kind'], array( 'link', 'image' ), true ) ) {
            $where[]  = 'EXISTS (SELECT 1 FROM %i ik WHERE ik.link_id = l.id AND ik.kind = %s)';
            $params[] = $instances;
            $params[] = $args['kind'];
        }
        if ( 'internal' === $args['place'] ) $where[] = 'l.internal = 1';
        if ( 'external' === $args['place'] ) $where[] = 'l.internal = 0';
        if ( '' !== $args['search'] ) {
            $like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
            $where[]  = '(l.url LIKE %s OR EXISTS (SELECT 1 FROM %i ia WHERE ia.link_id = l.id AND ia.anchor LIKE %s))';
            $params[] = $like;
            $params[] = $instances;
            $params[] = $like;
        }

        $order = 'desc' === strtolower( $args['order'] ) ? 'DESC' : 'ASC';
        switch ( $args['orderby'] ) {
            case 'url':
                $order_sql = "l.url $order";
                break;
            case 'checked':
                $order_sql = "l.last_check $order";
                break;
            case 'used':
                $order_sql = "used $order";
                break;
            default:
                // Broken first, then warnings, redirects, unchecked and working.
                $order_sql = "CASE l.status WHEN 'broken' THEN 0 WHEN 'warning' THEN 1 WHEN 'redirect' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END $order, l.id DESC";
        }

        $where_sql = implode( ' AND ', $where );
        $per_page  = max( 1, min( 200, (int) $args['per_page'] ) );
        $offset    = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql and $order_sql are built from fixed strings above; every value is a placeholder
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i l WHERE $where_sql", array_merge( array( $links ), $params ) ) );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT l.*, (SELECT COUNT(*) FROM %i iu WHERE iu.link_id = l.id) AS used FROM %i l WHERE $where_sql ORDER BY $order_sql LIMIT %d OFFSET %d",
            array_merge( array( $instances, $links ), $params, array( $per_page, $offset ) )
        ) );
        // phpcs:enable

        return array( 'rows' => (array) $rows, 'total' => $total );
    }

    /**
     * Where links are used: up to $max places per link.
     *
     * @return array<int, object[]> by link id. Each: source_type, source_id, kind, raw, anchor, title, edit, view.
     */
    public static function places( $link_ids, $max = 5 ) {
        global $wpdb;
        $link_ids = array_filter( array_map( 'intval', (array) $link_ids ) );
        if ( ! $link_ids ) return array();
        $in = implode( ',', array_fill( 0, count( $link_ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE link_id IN ($in) ORDER BY id", array_merge( array( TZBL_DB::instances() ), $link_ids ) ) );

        $out = array();
        foreach ( (array) $rows as $row ) {
            $lid = (int) $row->link_id;
            if ( isset( $out[ $lid ] ) && count( $out[ $lid ] ) >= $max ) continue;
            self::describe( $row );
            $out[ $lid ][] = $row;
        }
        return $out;
    }

    /** Adds title, edit and view links to a place. */
    public static function describe( $row ) {
        if ( 'comment' === $row->source_type ) {
            $comment    = get_comment( (int) $row->source_id );
            $row->title = $comment ? sprintf(
                /* translators: 1: comment author, 2: post title */
                __( 'Comment by %1$s on %2$s', 'toolszu-broken-link-checker' ),
                $comment->comment_author,
                get_the_title( (int) $comment->comment_post_ID )
            ) : __( '(deleted comment)', 'toolszu-broken-link-checker' );
            $row->edit = $comment ? admin_url( 'comment.php?action=editcomment&c=' . (int) $comment->comment_ID ) : '';
            $row->view = $comment ? get_comment_link( $comment ) : '';
        } else {
            $title      = get_the_title( (int) $row->source_id );
            $row->title = '' !== $title ? $title : __( '(no title)', 'toolszu-broken-link-checker' );
            $row->edit  = (string) get_edit_post_link( (int) $row->source_id, 'raw' );
            $row->view  = (string) get_permalink( (int) $row->source_id );
        }
        return $row;
    }

    /** Remove links that are no longer used anywhere. */
    public static function delete_orphans( $ids = null ) {
        global $wpdb;
        $links     = TZBL_DB::links();
        $instances = TZBL_DB::instances();
        if ( null === $ids ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE NOT EXISTS (SELECT 1 FROM %i i WHERE i.link_id = %i.id)', $links, $instances, $links ) );
            return;
        }
        $ids = array_filter( array_map( 'intval', (array) $ids ) );
        if ( ! $ids ) return;
        $in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above
        $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in) AND NOT EXISTS (SELECT 1 FROM %i i WHERE i.link_id = %i.id)", array_merge( array( $links ), $ids, array( $instances, $links ) ) ) );
    }

    /* ---------------------------------------------------------------- Actions */

    /** Hide (or show again) links: "Not broken". */
    public static function dismiss( $ids, $on = true ) {
        self::update_many( $ids, array( 'dismissed' => $on ? 1 : 0 ) );
    }

    /** Check links again on the next run. */
    public static function schedule_recheck( $ids ) {
        self::update_many( $ids, array( 'next_check' => TZBL_DB::now(), 'dismissed' => 0 ) );
    }

    private static function update_many( $ids, $data ) {
        global $wpdb;
        foreach ( array_filter( array_map( 'intval', (array) $ids ) ) as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $wpdb->update( TZBL_DB::links(), $data, array( 'id' => $id ) );
        }
        self::flush();
    }

    /**
     * Change a link's address everywhere it is used.
     *
     * @return int Posts and comments changed.
     */
    public static function replace( $id, $new_url ) {
        $new_url = trim( $new_url );
        if ( '' === $new_url ) return 0;
        $changed = self::edit_sources( $id, function ( $html, $raw, $kind ) use ( $new_url ) {
            $attr    = 'image' === $kind ? 'src' : 'href';
            $quoted  = preg_quote( $raw, '#' );
            $pattern = '#\b' . $attr . '\s*=\s*(?:"' . $quoted . '"|\'' . $quoted . '\'|' . $quoted . '(?=[\s>/]))#i';
            return preg_replace_callback( $pattern, function () use ( $attr, $new_url ) {
                return $attr . '="' . esc_attr( esc_url_raw( $new_url ) ) . '"';
            }, $html );
        } );

        // Check the new address straight away.
        $url = TZBL_Parser::normalize( $new_url, home_url( '/' ) );
        if ( $url ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
            $new_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', TZBL_DB::links(), md5( $url ) ) );
            if ( $new_id ) TZBL_Checker::check_now( $new_id );
        }
        return $changed;
    }

    /**
     * Remove the link but keep its text, everywhere it is used. Images are left alone.
     *
     * @return int Posts and comments changed.
     */
    public static function unlink( $id ) {
        return self::edit_sources( $id, function ( $html, $raw, $kind ) {
            if ( 'link' !== $kind ) return $html;
            $quoted  = preg_quote( $raw, '#' );
            $pattern = '#<a\s[^>]*?\bhref\s*=\s*(?:"' . $quoted . '"|\'' . $quoted . '\'|' . $quoted . '(?=[\s>]))[^>]*>(.*?)</a>#is';
            return preg_replace( $pattern, '$1', $html );
        } );
    }

    /** Point a redirected link straight at its final address. */
    public static function use_final( $id ) {
        $link = self::get( $id );
        if ( ! $link || ! $link->final_url ) return 0;
        return self::replace( $id, $link->final_url );
    }

    /**
     * Run $transform on every post or comment that uses a link, and save the ones that change.
     * Saving makes WordPress keep a revision, and re-reads the post's links.
     */
    private static function edit_sources( $id, callable $transform ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_type, source_id, kind, raw FROM %i WHERE link_id = %d', TZBL_DB::instances(), $id ) );

        $sources = array();
        foreach ( (array) $rows as $row ) {
            $sources[ $row->source_type . ':' . $row->source_id ][] = $row;
        }

        $changed = 0;
        foreach ( $sources as $places ) {
            $type   = $places[0]->source_type;
            $sid    = (int) $places[0]->source_id;
            if ( 'comment' === $type ) {
                $comment = get_comment( $sid );
                $before  = $comment ? (string) $comment->comment_content : '';
            } else {
                $before = (string) get_post_field( 'post_content', $sid, 'raw' );
            }
            $after = $before;
            foreach ( $places as $place ) {
                $after = (string) $transform( $after, $place->raw, $place->kind );
            }
            if ( $after === $before ) continue;

            if ( 'comment' === $type ) {
                if ( ! current_user_can( 'edit_comment', $sid ) ) continue;
                $ok = wp_update_comment( array( 'comment_ID' => $sid, 'comment_content' => wp_slash( $after ) ) );
            } else {
                if ( ! current_user_can( 'edit_post', $sid ) ) continue;
                $ok = wp_update_post( array( 'ID' => $sid, 'post_content' => wp_slash( $after ) ), true );
                $ok = ! is_wp_error( $ok ) && $ok;
            }
            if ( $ok ) $changed++;
        }
        self::flush();
        return $changed;
    }

    /** Broken link addresses, for the "broken links on your site" option. */
    public static function broken_urls() {
        $urls = get_transient( 'tzbl_broken_urls' );
        if ( is_array( $urls ) ) return $urls;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient
        $urls = $wpdb->get_col( $wpdb->prepare( "SELECT url_hash FROM %i WHERE status = 'broken' AND dismissed = 0 LIMIT 5000", TZBL_DB::links() ) );
        $urls = array_fill_keys( (array) $urls, true );
        set_transient( 'tzbl_broken_urls', $urls, DAY_IN_SECONDS );
        return $urls;
    }
}
