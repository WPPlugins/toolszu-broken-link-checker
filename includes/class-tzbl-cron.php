<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Background work:
 * - every 5 minutes: read the next posts of the first scan, then check the links that are due
 * - daily: clean the 404 log, remove unused links and send the email report
 * While the dashboard is open, it also asks for small runs, so the first scan
 * finishes faster and works even where WP-Cron is switched off.
 */
class TZBL_Cron {

    const HOOK  = 'tzbl_run';
    const DAILY = 'tzbl_daily';
    const LOCK  = 'tzbl_lock';

    public function __construct() {
        add_filter( 'cron_schedules', array( __CLASS__, 'interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- every 5 minutes
        add_action( self::HOOK, array( __CLASS__, 'run' ) );
        add_action( self::DAILY, array( __CLASS__, 'daily' ) );
        add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
    }

    public static function interval( $schedules ) {
        $schedules['tzbl_five_minutes'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => __( 'Every 5 minutes (Toolszu Broken Link Checker)', 'toolszu-broken-link-checker' ),
        );
        return $schedules;
    }

    public static function schedule() {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + 60, 'tzbl_five_minutes', self::HOOK );
        }
        if ( ! wp_next_scheduled( self::DAILY ) ) {
            $next = new DateTimeImmutable( 'tomorrow 02:20', wp_timezone() );
            wp_schedule_event( $next->getTimestamp(), 'daily', self::DAILY );
        }
    }

    public static function unschedule() {
        wp_clear_scheduled_hook( self::HOOK );
        wp_clear_scheduled_hook( self::DAILY );
        delete_transient( self::LOCK );
    }

    public static function run() {
        self::work( 20 );
    }

    /**
     * Do some work for up to $seconds: first the scan, then link checks.
     *
     * @return array read, checked
     */
    public static function work( $seconds ) {
        if ( get_transient( self::LOCK ) ) return array( 'read' => 0, 'checked' => 0 );
        set_transient( self::LOCK, 1, (int) $seconds + 60 );

        $deadline = microtime( true ) + (int) $seconds;
        $read     = 0;
        $checked  = 0;
        if ( TZBL_Parser::is_scanning() ) $read = TZBL_Parser::scan_batch( 200, $deadline );
        if ( microtime( true ) < $deadline ) {
            $checked = TZBL_Checker::run_batch( max( 1, (int) TZBL_Settings::get()['batch'] ), $deadline );
        }

        delete_transient( self::LOCK );
        if ( $read || $checked ) update_option( 'tzbl_last_run', time(), false );
        return array( 'read' => $read, 'checked' => $checked );
    }

    public static function daily() {
        TZBL_Monitor::prune();
        TZBL_Links::delete_orphans();
        TZBL_Links::flush();
        TZBL_Email::maybe_send();
    }

    /** Links waiting for their first check, or due again. Only the kinds of links the settings allow. */
    public static function due() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE dismissed = 0 AND next_check <= %s AND ( ( internal = 1 AND %d = 1 ) OR ( internal = 0 AND %d = 1 ) )',
            TZBL_DB::links(), TZBL_DB::now(), (int) TZBL_Checker::allowed( true ), (int) TZBL_Checker::allowed( false )
        ) );
    }
}
