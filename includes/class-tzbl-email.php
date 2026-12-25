<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Email report: new broken links and the most-requested missing pages.
 * Sent by your own site with wp_mail(), daily or weekly. Nothing is sent when there is no news.
 */
class TZBL_Email {

    const SENT = 'tzbl_report_sent';

    public static function maybe_send() {
        $freq = TZBL_Settings::get()['email_freq'];
        if ( ! in_array( $freq, array( 'daily', 'weekly' ), true ) ) return false;
        $last = (int) get_option( self::SENT, 0 );
        $gap  = 'daily' === $freq ? DAY_IN_SECONDS : WEEK_IN_SECONDS;
        if ( $last && time() - $last < $gap - HOUR_IN_SECONDS ) return false;
        return self::send( $last ? $last : time() - $gap, false );
    }

    /**
     * Send the report.
     *
     * @param int  $since Report changes since this time.
     * @param bool $test  Send even when there is nothing new.
     */
    public static function send( $since, $test ) {
        global $wpdb;
        $from = gmdate( 'Y-m-d H:i:s', (int) $since );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- report
        $new = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM %i WHERE status = 'broken' AND dismissed = 0 AND first_fail >= %s ORDER BY first_fail DESC LIMIT 25",
            TZBL_DB::links(), $from
        ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- report
        $missing = $wpdb->get_results( $wpdb->prepare(
            'SELECT url, hits, referrer FROM %i WHERE last_seen >= %s AND hits > 0 ORDER BY hits DESC LIMIT 10',
            TZBL_DB::not_found(), $from
        ) );
        $counts = TZBL_Links::counts();

        if ( ! $new && ! $missing && ! $test ) {
            update_option( self::SENT, time(), false );
            return false;
        }

        $site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $places = TZBL_Links::places( wp_list_pluck( (array) $new, 'id' ), 1 );
        $admin  = admin_url( 'admin.php?page=' . TZBL_Admin::PAGE );

        $html  = '<div style="max-width:620px;margin:0 auto;font:15px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a">';
        $html .= '<h2 style="margin:0 0 4px;font-size:20px">' . esc_html__( 'Link report', 'toolszu-broken-link-checker' ) . '</h2>';
        $html .= '<p style="margin:0 0 18px;color:#64748b">' . esc_html( $site ) . ' · ' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</p>';

        $html .= '<table style="width:100%;border-collapse:collapse;margin-bottom:20px"><tr>';
        foreach ( array(
            array( count( (array) $new ), __( 'New broken links', 'toolszu-broken-link-checker' ), '#b91c1c' ),
            array( $counts['broken'], __( 'Broken in total', 'toolszu-broken-link-checker' ), '#0f172a' ),
            array( $counts['redirect'], __( 'Redirected links', 'toolszu-broken-link-checker' ), '#0f172a' ),
        ) as $kpi ) {
            $html .= '<td style="padding:12px;border:1px solid #e5e9f0;border-radius:10px;text-align:center"><div style="font-size:24px;font-weight:700;color:' . $kpi[2] . '">' . esc_html( number_format_i18n( $kpi[0] ) ) . '</div><div style="font-size:12px;color:#64748b">' . esc_html( $kpi[1] ) . '</div></td>';
        }
        $html .= '</tr></table>';

        if ( $new ) {
            $html .= '<h3 style="font-size:15px;margin:0 0 8px">' . esc_html__( 'New broken links', 'toolszu-broken-link-checker' ) . '</h3><ul style="padding-left:18px;margin:0 0 20px">';
            foreach ( $new as $link ) {
                $where = $places[ (int) $link->id ][0] ?? null;
                $html .= '<li style="margin-bottom:8px"><span style="word-break:break-all">' . esc_html( $link->url ) . '</span><br><span style="color:#b91c1c;font-size:13px">' . esc_html( trim( $link->http_code ? $link->http_code . ' ' . $link->error : $link->error ) ) . '</span>';
                if ( $where ) $html .= '<span style="color:#64748b;font-size:13px"> · ' . esc_html__( 'in', 'toolszu-broken-link-checker' ) . ' ' . esc_html( $where->title ) . '</span>';
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        if ( $missing ) {
            $html .= '<h3 style="font-size:15px;margin:0 0 8px">' . esc_html__( 'Most-visited missing pages (404)', 'toolszu-broken-link-checker' ) . '</h3><ul style="padding-left:18px;margin:0 0 20px">';
            foreach ( $missing as $row ) {
                /* translators: %s: number of visits */
                $html .= '<li style="margin-bottom:6px"><span style="word-break:break-all">' . esc_html( $row->url ) . '</span> <span style="color:#64748b;font-size:13px">· ' . esc_html( sprintf( _n( '%s visit', '%s visits', (int) $row->hits, 'toolszu-broken-link-checker' ), number_format_i18n( (int) $row->hits ) ) ) . '</span></li>';
            }
            $html .= '</ul>';
        }

        if ( ! $new && ! $missing ) {
            $html .= '<p>' . esc_html__( 'No new broken links and no missing pages since the last report.', 'toolszu-broken-link-checker' ) . '</p>';
        }

        $html .= '<p><a href="' . esc_url( $admin ) . '" style="display:inline-block;padding:10px 18px;background:#7c3aed;color:#fff;border-radius:8px;text-decoration:none;font-weight:600">' . esc_html__( 'Fix them in WordPress', 'toolszu-broken-link-checker' ) . '</a></p>';
        $html .= '<p style="font-size:12px;color:#94a3b8">' . esc_html__( 'Sent by Toolszu Broken Link Checker. Change or turn off this email in Link Checker > Settings.', 'toolszu-broken-link-checker' ) . '</p></div>';

        /* translators: 1: number of new broken links, 2: site name */
        $subject = $new ? sprintf( _n( '%1$s new broken link on %2$s', '%1$s new broken links on %2$s', count( $new ), 'toolszu-broken-link-checker' ), number_format_i18n( count( $new ) ), $site )
            /* translators: %s: site name */
            : sprintf( __( 'Link report for %s', 'toolszu-broken-link-checker' ), $site );

        $sent = wp_mail( TZBL_Settings::recipients(), $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
        if ( ! $test ) update_option( self::SENT, time(), false );
        return $sent;
    }
}
