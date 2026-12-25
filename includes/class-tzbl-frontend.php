<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Optional: how broken links look to visitors until they are fixed.
 * - none:     unchanged (default)
 * - nofollow: add rel="nofollow" so search engines don't follow them
 * - strike:   show them struck through
 * - text:     show only the link text, without the link
 * Your posts are not changed: this happens when the page is shown.
 */
class TZBL_Frontend {

    public function __construct() {
        add_filter( 'the_content', array( __CLASS__, 'filter' ), 99 );
        add_filter( 'comment_text', array( __CLASS__, 'filter' ), 99 );
    }

    public static function filter( $html ) {
        $mode = TZBL_Settings::get()['display'];
        if ( 'none' === $mode || is_admin() || is_feed() || false === stripos( (string) $html, '<a ' ) ) return $html;
        $broken = TZBL_Links::broken_urls();
        if ( ! $broken ) return $html;

        $base = get_permalink();
        return preg_replace_callback( '#<a\s([^>]*?)\bhref\s*=\s*(["\'])(.*?)\2([^>]*)>(.*?)</a>#is', function ( $m ) use ( $broken, $base, $mode ) {
            $url = TZBL_Parser::normalize( $m[3], $base ? $base : home_url( '/' ) );
            if ( ! $url || ! isset( $broken[ md5( $url ) ] ) ) return $m[0];

            if ( 'text' === $mode ) return $m[5];

            $attrs = $m[1] . 'href=' . $m[2] . $m[3] . $m[2] . $m[4];
            if ( 'nofollow' === $mode ) {
                if ( preg_match( '#\brel\s*=\s*(["\'])(.*?)\1#i', $attrs, $rel ) ) {
                    if ( false === stripos( $rel[2], 'nofollow' ) ) {
                        $attrs = str_replace( $rel[0], 'rel=' . $rel[1] . trim( $rel[2] . ' nofollow' ) . $rel[1], $attrs );
                    }
                } else {
                    $attrs .= ' rel="nofollow"';
                }
            } else {
                $attrs .= ' style="text-decoration:line-through" title="' . esc_attr__( 'This link is broken', 'toolszu-broken-link-checker' ) . '"';
            }
            return '<a ' . trim( $attrs ) . '>' . $m[5] . '</a>';
        }, $html );
    }
}
