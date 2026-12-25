<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Checks URLs in the background, a few at a time.
 *
 * Results:
 * - ok        the page or image answers normally
 * - redirect  it works, but only after a redirect (the link can be updated)
 * - warning   it could not be checked: the site blocks automated checks, needs a login,
 *             timed out or has a certificate problem. Usually fine in a browser.
 * - broken    404, 410, server errors, unknown domains, redirect loops. A link is marked
 *             broken only after it failed twice, at least 30 minutes apart.
 */
class TZBL_Checker {

    const MAX_HOPS     = 5;
    const PER_HOST     = 4;   // checks per website per run, to be polite
    const RETRY_AFTER  = 1800;

    public static function user_agent() {
        return 'Mozilla/5.0 (compatible; ToolszuLinkChecker/' . TZBL_VERSION . '; +https://wordpress.org/plugins/toolszu-broken-link-checker/)';
    }

    /**
     * Check the links that are due.
     *
     * @param int   $limit    Most links to check.
     * @param float $deadline microtime() to stop at.
     * @return int Links checked.
     */
    public static function run_batch( $limit, $deadline ) {
        global $wpdb;
        // Links to other websites are included only after opt-in.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM %i WHERE dismissed = 0 AND next_check <= %s AND ( ( internal = 1 AND %d = 1 ) OR ( internal = 0 AND %d = 1 ) ) ORDER BY (status = 'pending') DESC, next_check ASC LIMIT %d",
            TZBL_DB::links(), TZBL_DB::now(), (int) self::allowed( true ), (int) self::allowed( false ), $limit * 3
        ) );

        $done  = 0;
        $hosts = array();
        foreach ( (array) $rows as $link ) {
            if ( $done >= $limit || microtime( true ) >= $deadline ) break;
            $host = $link->host;
            if ( ( $hosts[ $host ] ?? 0 ) >= self::PER_HOST ) continue;
            $hosts[ $host ] = ( $hosts[ $host ] ?? 0 ) + 1;
            self::save( $link, self::check( $link->url, (bool) $link->internal ), false );
            $done++;
        }
        if ( $done ) TZBL_Links::flush();
        return $done;
    }

    /**
     * Whether the settings allow checking this kind of link.
     * Links to other websites are checked only when the site owner has turned that on.
     */
    public static function allowed( $internal ) {
        $settings = TZBL_Settings::get();
        return $internal ? (bool) $settings['internal'] : (bool) $settings['external'];
    }

    /** Check one link now (the Recheck button). The answer counts straight away. */
    public static function check_now( $id ) {
        $link = TZBL_Links::get( $id );
        if ( ! $link || ! self::allowed( (bool) $link->internal ) ) return;
        self::save( $link, self::check( $link->url, (bool) $link->internal ), true );
        TZBL_Links::flush();
    }

    /**
     * Check a URL.
     *
     * @return array status, code, error, final, redirects, ms
     */
    public static function check( $url, $internal ) {
        $start   = microtime( true );
        $current = $url;
        $visited = array();
        $hops    = 0;
        $result  = array( 'status' => 'broken', 'code' => 0, 'error' => '', 'final' => '', 'redirects' => 0, 'ms' => 0 );

        if ( ! $internal && ! self::resolves( $url ) ) {
            $result['error'] = __( 'Domain not found', 'toolszu-broken-link-checker' );
            $result['ms']    = (int) round( ( microtime( true ) - $start ) * 1000 );
            return $result;
        }

        while ( true ) {
            $visited[ $current ] = true;
            $response = self::request( 'HEAD', $current, $internal );
            $code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
            // Many servers answer HEAD badly: ask again with a normal GET.
            if ( is_wp_error( $response ) || $code >= 400 || 0 === $code ) {
                $get = self::request( 'GET', $current, $internal );
                if ( ! is_wp_error( $get ) || is_wp_error( $response ) ) {
                    $response = $get;
                    $code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
                }
            }

            if ( is_wp_error( $response ) ) {
                $result = array_merge( $result, self::from_error( $response, $current ) );
                break;
            }

            $location = wp_remote_retrieve_header( $response, 'location' );
            if ( $code >= 300 && $code < 400 && $location ) {
                if ( is_array( $location ) ) $location = end( $location );
                $next = WP_Http::make_absolute_url( $location, $current );
                $hops++;
                if ( isset( $visited[ $next ] ) ) {
                    $result['error'] = __( 'Redirect loop', 'toolszu-broken-link-checker' );
                    $result['code']  = $code;
                    break;
                }
                if ( $hops > self::MAX_HOPS ) {
                    $result['error'] = __( 'Too many redirects', 'toolszu-broken-link-checker' );
                    $result['code']  = $code;
                    break;
                }
                $current  = $next;
                $internal = TZBL_Parser::is_internal( $current );
                // A link to this site can redirect to another website: don't contact it without opt-in.
                if ( ! $internal && ! self::allowed( false ) ) {
                    $result['code']   = $code;
                    $result['status'] = 'redirect';
                    break;
                }
                continue;
            }

            $result['code']   = $code;
            $result['status'] = self::status_for( $code );
            $result['error']  = self::label_for( $code );
            break;
        }

        $result['redirects'] = $hops;
        $result['final']     = $hops ? $current : '';
        $result['ms']        = (int) round( ( microtime( true ) - $start ) * 1000 );

        if ( 'ok' === $result['status'] && $hops ) {
            $result['status'] = 'redirect';
            // A link to an old article that now lands on the home page was probably removed.
            $from = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
            $to   = trim( (string) wp_parse_url( $current, PHP_URL_PATH ), '/' );
            if ( '' !== $from && '' === $to && ! wp_parse_url( $current, PHP_URL_QUERY ) ) {
                $result['status'] = 'warning';
                $result['error']  = __( 'Redirects to the home page: the page may have been removed', 'toolszu-broken-link-checker' );
            }
        }
        return $result;
    }

    private static function request( $method, $url, $internal ) {
        $args = array(
            'method'              => $method,
            'timeout'             => max( 3, min( 60, (int) TZBL_Settings::get()['timeout'] ) ),
            'redirection'         => 0,
            'user-agent'          => self::user_agent(),
            'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml,image/*,*/*;q=0.8' ),
            'limit_response_size' => 65536,
        );
        // Links from posts and comments are checked with WordPress's safe request, which refuses
        // private network addresses. Links to this site itself are always allowed.
        return $internal ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
    }

    /** Does the URL's domain exist? IP addresses always count as existing. */
    public static function resolves( $url ) {
        $host = trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' );
        if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) ) return true;
        $ip = gethostbyname( $host );
        return $ip !== $host || (bool) @dns_get_record( $host, DNS_A + DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- lookup failure means "no"
    }

    private static function from_error( WP_Error $error, $url = '' ) {
        $message = $error->get_error_message();
        $lower   = strtolower( $message );
        if ( $url && ! self::resolves( $url ) ) {
            return array( 'status' => 'broken', 'error' => __( 'Domain not found', 'toolszu-broken-link-checker' ) );
        }
        if ( false !== strpos( $lower, 'timed out' ) || false !== strpos( $lower, 'timeout' ) ) {
            return array( 'status' => 'warning', 'error' => __( 'Timed out', 'toolszu-broken-link-checker' ) );
        }
        if ( false !== strpos( $lower, 'ssl' ) || false !== strpos( $lower, 'certificate' ) ) {
            return array( 'status' => 'warning', 'error' => __( 'Security certificate problem', 'toolszu-broken-link-checker' ) );
        }
        if ( 'http_request_not_executed' === $error->get_error_code() || false !== strpos( $lower, 'valid url' ) ) {
            return array( 'status' => 'warning', 'error' => __( 'Not checked: private or invalid address', 'toolszu-broken-link-checker' ) );
        }
        if ( false !== strpos( $lower, 'resolve' ) || false !== strpos( $lower, 'name or service' ) ) {
            return array( 'status' => 'broken', 'error' => __( 'Domain not found', 'toolszu-broken-link-checker' ) );
        }
        if ( false !== strpos( $lower, 'refused' ) ) {
            return array( 'status' => 'broken', 'error' => __( 'Connection refused', 'toolszu-broken-link-checker' ) );
        }
        return array( 'status' => 'broken', 'error' => mb_substr( $message, 0, 180 ) );
    }

    public static function status_for( $code ) {
        if ( $code >= 200 && $code < 300 ) return 'ok';
        if ( in_array( $code, array( 401, 403, 429, 999 ), true ) ) return 'warning';
        if ( $code >= 300 && $code < 400 ) return 'warning'; // redirect without an address
        return 'broken';
    }

    public static function label_for( $code ) {
        $labels = array(
            0   => '',
            401 => __( 'Login required', 'toolszu-broken-link-checker' ),
            403 => __( 'Blocks automated checks (403)', 'toolszu-broken-link-checker' ),
            404 => __( 'Not found', 'toolszu-broken-link-checker' ),
            410 => __( 'Gone: removed for good', 'toolszu-broken-link-checker' ),
            429 => __( 'Too many requests: try again later', 'toolszu-broken-link-checker' ),
            999 => __( 'Blocks automated checks', 'toolszu-broken-link-checker' ),
        );
        if ( isset( $labels[ $code ] ) ) return $labels[ $code ];
        if ( $code >= 500 ) return __( 'Server error', 'toolszu-broken-link-checker' );
        if ( $code >= 400 ) return __( 'Error', 'toolszu-broken-link-checker' );
        if ( $code >= 300 ) return __( 'Redirect without an address', 'toolszu-broken-link-checker' );
        return '';
    }

    /**
     * Store a result. A failure counts as broken only when it happens twice
     * (or straight away for a manual recheck).
     */
    private static function save( $link, $r, $confirm ) {
        global $wpdb;
        $data = array(
            'http_code'   => (int) $r['code'],
            'error'       => mb_substr( (string) $r['error'], 0, 190 ),
            'final_url'   => $r['final'],
            'redirects'   => (int) $r['redirects'],
            'response_ms' => (int) $r['ms'],
            'checks'      => (int) $link->checks + 1,
            'last_check'  => TZBL_DB::now(),
        );

        if ( 'broken' === $r['status'] ) {
            $fails              = min( 255, (int) $link->fails + 1 );
            $confirmed          = $confirm || $fails >= 2;
            $data['fails']      = $fails;
            $data['first_fail'] = $link->first_fail ? $link->first_fail : TZBL_DB::now();
            $data['status']     = $confirmed ? 'broken' : $link->status;
            $data['next_check'] = TZBL_DB::now( $confirmed ? DAY_IN_SECONDS : self::RETRY_AFTER );
        } else {
            $days               = max( 1, (int) TZBL_Settings::get()['recheck_days'] );
            $data['fails']      = 0;
            $data['first_fail'] = null;
            $data['status']     = $r['status'];
            $data['next_check'] = TZBL_DB::now( ( 'warning' === $r['status'] ? 1 : $days ) * DAY_IN_SECONDS );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        $wpdb->update( TZBL_DB::links(), $data, array( 'id' => (int) $link->id ) );
    }
}
