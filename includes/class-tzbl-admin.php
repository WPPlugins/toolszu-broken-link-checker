<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin screens under "Link Checker": Links, 404 Monitor, Redirects and Settings,
 * plus the Dashboard widget.
 */
class TZBL_Admin {

    const PAGE           = 'toolszu-link-checker';
    const PAGE_404       = 'toolszu-link-checker-404';
    const PAGE_REDIRECTS = 'toolszu-link-checker-redirects';
    const PAGE_SETTINGS  = 'toolszu-link-checker-settings';
    const CAP            = 'manage_options';

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( TZBL_FILE ), array( $this, 'action_links' ) );
        add_action( 'admin_init', array( $this, 'privacy_text' ) );
        add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );

        foreach ( array( 'link_action', 'bulk', 'check_now', 'export', 'nf_action', 'nf_bulk', 'redirect_save', 'redirect_bulk', 'redirect_import', 'settings', 'rescan', 'test_email', 'reset' ) as $action ) {
            add_action( 'admin_post_tzbl_' . $action, array( $this, 'handle_' . $action ) );
        }
        add_action( 'wp_ajax_tzbl_tick', array( $this, 'ajax_tick' ) );
    }

    /* ---------------------------------------------------------------- Menu and assets */

    public function menu() {
        $broken = TZBL_Links::counts()['broken'];
        $bubble = $broken ? ' <span class="awaiting-mod count-' . (int) $broken . '"><span class="pending-count">' . esc_html( number_format_i18n( $broken ) ) . '</span></span>' : '';

        add_menu_page(
            __( 'Toolszu Broken Link Checker', 'toolszu-broken-link-checker' ),
            __( 'Link Checker', 'toolszu-broken-link-checker' ) . $bubble,
            self::CAP,
            self::PAGE,
            array( $this, 'page_links' ),
            'dashicons-editor-unlink',
            81
        );
        add_submenu_page( self::PAGE, __( 'Broken Links', 'toolszu-broken-link-checker' ), __( 'Links', 'toolszu-broken-link-checker' ), self::CAP, self::PAGE, array( $this, 'page_links' ) );
        add_submenu_page( self::PAGE, __( '404 Monitor', 'toolszu-broken-link-checker' ), __( '404 Monitor', 'toolszu-broken-link-checker' ), self::CAP, self::PAGE_404, array( $this, 'page_404' ) );
        add_submenu_page( self::PAGE, __( 'Redirects', 'toolszu-broken-link-checker' ), __( 'Redirects', 'toolszu-broken-link-checker' ), self::CAP, self::PAGE_REDIRECTS, array( $this, 'page_redirects' ) );
        add_submenu_page( self::PAGE, __( 'Link Checker Settings', 'toolszu-broken-link-checker' ), __( 'Settings', 'toolszu-broken-link-checker' ), self::CAP, self::PAGE_SETTINGS, array( $this, 'page_settings' ) );
    }

    private static function current_page() {
        return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen check only
    }

    public function assets( $hook ) {
        if ( 'index.php' === $hook ) {
            wp_enqueue_style( 'tzbl-admin', TZBL_URL . 'assets/css/admin.css', array(), TZBL_VERSION );
            return;
        }
        if ( ! in_array( self::current_page(), array( self::PAGE, self::PAGE_404, self::PAGE_REDIRECTS, self::PAGE_SETTINGS ), true ) ) return;

        wp_enqueue_style( 'tzbl-admin', TZBL_URL . 'assets/css/admin.css', array(), TZBL_VERSION );
        wp_enqueue_script( 'tzbl-admin', TZBL_URL . 'assets/js/admin.js', array( 'wp-i18n' ), TZBL_VERSION, true );
        wp_set_script_translations( 'tzbl-admin', 'toolszu-broken-link-checker' );
        wp_add_inline_script( 'tzbl-admin', 'window.tzblAdmin = ' . wp_json_encode( array(
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'tzbl_tick' ),
        ) ) . ';', 'before' );
    }

    public function action_links( $links ) {
        $extra = array(
            '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Links', 'toolszu-broken-link-checker' ) . '</a>',
            '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ) . '">' . esc_html__( 'Settings', 'toolszu-broken-link-checker' ) . '</a>',
        );
        return array_merge( $extra, $links );
    }

    public function privacy_text() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) return;
        wp_add_privacy_policy_content(
            'Toolszu Broken Link Checker',
            wp_kses_post( wpautop( __( 'When a visitor asks for a page that does not exist on this site, we record the address they asked for, the address of the page that linked to it (without its query string), the time, and whether the request came from a person or an automated program. We do not store IP addresses or any other information that identifies you. These records are kept for a limited time and are used only to fix broken links.', 'toolszu-broken-link-checker' ) ) )
        );
    }

    /* ---------------------------------------------------------------- Shared parts */

    private static function url( $page, $args = array() ) {
        return add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) );
    }

    private static function check( $action ) {
        if ( ! current_user_can( self::CAP ) ) wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'toolszu-broken-link-checker' ), 403 );
        check_admin_referer( $action );
    }

    /** Back to a page with an error message. The message is kept on the server, not in the address. */
    private static function fail( $page, $error ) {
        set_transient( 'tzbl_error_' . get_current_user_id(), sanitize_text_field( $error->get_error_message() ), MINUTE_IN_SECONDS );
        self::back( $page, 'error' );
    }

    /** Back to a page with a message (and an optional number in it). */
    private static function back( $page, $msg, $n = null, $extra = array() ) {
        $args = array_merge( array( 'tzbl_msg' => $msg ), $extra );
        if ( null !== $n ) $args['tzbl_n'] = (int) $n;
        // Keep the filters the list was showing.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller
        $return = isset( $_POST['return'] ) ? esc_url_raw( wp_unslash( $_POST['return'] ) ) : '';
        $base   = ( $return && 0 === strpos( $return, admin_url() ) ) ? $return : self::url( $page );
        wp_safe_redirect( add_query_arg( $args, remove_query_arg( array( 'tzbl_msg', 'tzbl_n', 'paged' ), $base ) ) );
        exit;
    }

    private static function notice() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
        $msg = isset( $_GET['tzbl_msg'] ) ? sanitize_key( wp_unslash( $_GET['tzbl_msg'] ) ) : '';
        $n   = isset( $_GET['tzbl_n'] ) ? (int) $_GET['tzbl_n'] : 0;
        // phpcs:enable
        $num = number_format_i18n( $n );
        $list = array(
            /* translators: %s: number of posts or comments */
            'replaced'   => array( 'success', sprintf( _n( 'Link updated in %s post or comment. The new address is being checked.', 'Link updated in %s posts or comments. The new address is being checked.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of posts or comments */
            'unlinked'   => array( 'success', sprintf( _n( 'Link removed from %s post or comment. The text is kept.', 'Link removed from %s posts or comments. The text is kept.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            'unchanged'  => array( 'warning', __( 'Nothing was changed. The link may be added by a block, shortcode or theme rather than written in the content. Open the post to edit it.', 'toolszu-broken-link-checker' ) ),
            'rechecked'  => array( 'success', __( 'Checked again. The result is shown below.', 'toolszu-broken-link-checker' ) ),
            /* translators: %s: number of links */
            'queued'     => array( 'success', sprintf( _n( '%s link will be checked again in the next few minutes.', '%s links will be checked again in the next few minutes.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of links */
            'dismissed'  => array( 'success', sprintf( _n( '%s link marked as not broken. It is listed under Dismissed.', '%s links marked as not broken. They are listed under Dismissed.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of links */
            'restored'   => array( 'success', sprintf( _n( '%s link is back in the list.', '%s links are back in the list.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of links */
            'checked'    => array( 'success', sprintf( _n( '%s link checked.', '%s links checked.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            'nothing'    => array( 'info', __( 'Nothing is waiting to be checked right now.', 'toolszu-broken-link-checker' ) ),
            'none'       => array( 'warning', __( 'Select at least one item first.', 'toolszu-broken-link-checker' ) ),
            'saved'      => array( 'success', __( 'Settings saved.', 'toolszu-broken-link-checker' ) ),
            'saved_scan' => array( 'success', __( 'Settings saved. Your content is being scanned again with the new settings.', 'toolszu-broken-link-checker' ) ),
            'rescan'     => array( 'success', __( 'Scanning all your content again. Results you already have are kept.', 'toolszu-broken-link-checker' ) ),
            'mail_ok'    => array( 'success', __( 'Test report sent.', 'toolszu-broken-link-checker' ) ),
            'mail_fail'  => array( 'error', __( 'The test report could not be sent. Check that your site can send email.', 'toolszu-broken-link-checker' ) ),
            'reset'      => array( 'success', __( 'All results, the 404 log and redirects were deleted. A new scan has started.', 'toolszu-broken-link-checker' ) ),
            'no_reset'   => array( 'error', __( 'Tick the box to confirm before deleting.', 'toolszu-broken-link-checker' ) ),
            'redirect'   => array( 'success', __( 'Redirect saved. Visitors to the old address now go to the new one.', 'toolszu-broken-link-checker' ) ),
            /* translators: %s: number of redirects */
            'deleted_r'  => array( 'success', sprintf( _n( '%s redirect deleted.', '%s redirects deleted.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of redirects */
            'toggled'    => array( 'success', sprintf( _n( '%s redirect updated.', '%s redirects updated.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            /* translators: %s: number of entries */
            'deleted_nf' => array( 'success', sprintf( _n( '%s entry deleted.', '%s entries deleted.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            'ignored'    => array( 'success', __( 'This address will not be logged again. You can change this under Settings.', 'toolszu-broken-link-checker' ) ),
            'cleared'    => array( 'success', __( 'The 404 log was cleared.', 'toolszu-broken-link-checker' ) ),
            /* translators: %s: number of redirects */
            'imported'   => array( 'success', sprintf( _n( '%s redirect imported.', '%s redirects imported.', $n, 'toolszu-broken-link-checker' ), $num ) ),
            'bad_file'   => array( 'error', __( 'Choose a CSV file with the columns: old address, new address, code.', 'toolszu-broken-link-checker' ) ),
        );
        $key   = 'tzbl_error_' . get_current_user_id();
        $error = (string) get_transient( $key );
        delete_transient( $key );
        if ( $error ) {
            printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $error ) );
        }
        if ( ! isset( $list[ $msg ] ) ) return;
        printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $list[ $msg ][0] ), esc_html( $list[ $msg ][1] ) );
    }

    /** Header with the logo, the site and the section tabs. */
    private static function header( $active ) {
        $counts = TZBL_Links::counts();
        $nf     = TZBL_Monitor::counts();
        $tabs   = array(
            self::PAGE           => array( __( 'Links', 'toolszu-broken-link-checker' ), $counts['broken'] ),
            self::PAGE_404       => array( __( '404 Monitor', 'toolszu-broken-link-checker' ), $nf['urls'] ),
            self::PAGE_REDIRECTS => array( __( 'Redirects', 'toolszu-broken-link-checker' ), 0 ),
            self::PAGE_SETTINGS  => array( __( 'Settings', 'toolszu-broken-link-checker' ), 0 ),
        );
        ?>
        <header class="tzbl-top">
            <div class="tzbl-brand">
                <span class="tzbl-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20"><path d="M10 14a3.5 3.5 0 0 0 5 0l3-3a3.5 3.5 0 0 0-5-5l-.5.5M14 10a3.5 3.5 0 0 0-5 0l-3 3a3.5 3.5 0 0 0 5 5l.5-.5M4 4l2 2M18 18l2 2" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span>
                <div>
                    <div class="tzbl-title"><?php esc_html_e( 'Broken Link Checker', 'toolszu-broken-link-checker' ); ?></div>
                    <div class="tzbl-site"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></div>
                </div>
            </div>
            <nav class="tzbl-tabs" aria-label="<?php esc_attr_e( 'Sections', 'toolszu-broken-link-checker' ); ?>">
                <?php foreach ( $tabs as $page => $tab ) : ?>
                    <a href="<?php echo esc_url( self::url( $page ) ); ?>" class="tzbl-tab<?php echo esc_attr( $page === $active ? ' is-active' : '' ); ?>"<?php if ( $page === $active ) : ?> aria-current="page"<?php endif; ?>>
                        <?php echo esc_html( $tab[0] ); ?>
                        <?php if ( $tab[1] && self::PAGE === $page ) : ?><span class="tzbl-count is-bad"><?php echo esc_html( number_format_i18n( $tab[1] ) ); ?></span><?php endif; ?>
                        <?php if ( $tab[1] && self::PAGE_404 === $page ) : ?><span class="tzbl-count"><?php echo esc_html( number_format_i18n( $tab[1] ) ); ?></span><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </header>
        <?php
    }

    /** Sidebar: tips for the page, the review box and the other Toolszu plugins. */
    private static function sidebar( $tips ) {
        ?>
        <aside class="tzbl-side">
            <div class="tzbl-card">
                <h2><?php esc_html_e( 'Good to know', 'toolszu-broken-link-checker' ); ?></h2>
                <ul class="tzbl-list">
                    <?php foreach ( $tips as $tip ) : ?>
                        <li><?php echo esc_html( $tip ); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php TZBL_Promo::render( 'tzbl-card' ); ?>
        </aside>
        <?php
    }

    /** A long address shortened for display: start…end. */
    private static function short( $url, $max = 70 ) {
        return mb_strlen( $url ) > $max ? mb_substr( $url, 0, $max - 22 ) . '…' . mb_substr( $url, -20 ) : $url;
    }

    private static function ago( $datetime ) {
        if ( ! $datetime ) return '—';
        $time = strtotime( $datetime . ' UTC' );
        /* translators: %s: time, like "5 minutes" */
        return sprintf( __( '%s ago', 'toolszu-broken-link-checker' ), human_time_diff( $time ) );
    }

    private static function status_labels() {
        return array(
            'broken'    => __( 'Broken', 'toolszu-broken-link-checker' ),
            'warning'   => __( 'Warning', 'toolszu-broken-link-checker' ),
            'redirect'  => __( 'Redirect', 'toolszu-broken-link-checker' ),
            'ok'        => __( 'Working', 'toolszu-broken-link-checker' ),
            'pending'   => __( 'Not checked yet', 'toolszu-broken-link-checker' ),
            'dismissed' => __( 'Dismissed', 'toolszu-broken-link-checker' ),
        );
    }

    private static function pagination( $total, $per_page, $page ) {
        $pages = (int) ceil( $total / $per_page );
        if ( $pages < 2 ) return;
        $links = paginate_links( array(
            'base'      => add_query_arg( 'paged', '%#%' ),
            'format'    => '',
            'current'   => $page,
            'total'     => $pages,
            'prev_text' => '‹',
            'next_text' => '›',
            'type'      => 'array',
        ) );
        echo '<nav class="tzbl-pages" aria-label="' . esc_attr__( 'Pages', 'toolszu-broken-link-checker' ) . '">';
        foreach ( (array) $links as $link ) echo wp_kses_post( $link );
        echo '</nav>';
    }

    /* ---------------------------------------------------------------- Links page */

    public function page_links() {
        if ( ! current_user_can( self::CAP ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only
        $status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
        $kind   = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
        $place  = isset( $_GET['place'] ) ? sanitize_key( wp_unslash( $_GET['place'] ) ) : '';
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $page   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
        // phpcs:enable

        $counts = TZBL_Links::counts();
        $scan   = TZBL_Parser::scan_state();
        $due    = TZBL_Cron::due();
        if ( '' === $status ) $status = $counts['broken'] ? 'broken' : 'all';

        $result   = TZBL_Links::query( array( 'status' => $status, 'kind' => $kind, 'place' => $place, 'search' => $search, 'page' => $page, 'per_page' => 30 ) );
        $places   = TZBL_Links::places( wp_list_pluck( $result['rows'], 'id' ) );
        $labels   = self::status_labels();
        $nf       = TZBL_Monitor::counts();
        $busy     = 'done' !== $scan['phase'] || $due > 0;
        $self_url = self::url( self::PAGE, array_filter( array( 'status' => $status, 'kind' => $kind, 'place' => $place, 's' => $search, 'paged' => $page > 1 ? $page : null ) ) );
        ?>
        <div class="wrap tzbl-wrap">
            <h1 class="screen-reader-text"><?php esc_html_e( 'Broken Links', 'toolszu-broken-link-checker' ); ?></h1>
            <?php self::header( self::PAGE ); ?>
            <?php self::notice(); ?>

            <div class="tzbl-layout">
                <div class="tzbl-main">

                    <?php if ( ! TZBL_Settings::get()['external'] ) : ?>
                        <p class="tzbl-optin">
                            <?php esc_html_e( 'Only links to this site are checked. Links to other websites are off because checking them sends a request to each of those websites.', 'toolszu-broken-link-checker' ); ?>
                            <a href="<?php echo esc_url( self::url( self::PAGE_SETTINGS ) . '#tzbl-external-note' ); ?>"><?php esc_html_e( 'Turn on in Settings', 'toolszu-broken-link-checker' ); ?></a>
                        </p>
                    <?php endif; ?>

                    <section class="tzbl-progress<?php echo esc_attr( $busy ? '' : ' is-idle' ); ?>" id="tzbl-progress" aria-live="polite" data-busy="<?php echo esc_attr( $busy ? '1' : '0' ); ?>">
                        <div class="tzbl-progress-text">
                            <span class="tzbl-spinner" aria-hidden="true"></span>
                            <strong id="tzbl-progress-title">
                                <?php
                                if ( 'done' !== $scan['phase'] ) {
                                    esc_html_e( 'Scanning your content…', 'toolszu-broken-link-checker' );
                                } elseif ( $due ) {
                                    esc_html_e( 'Checking links…', 'toolszu-broken-link-checker' );
                                } else {
                                    esc_html_e( 'All links are checked', 'toolszu-broken-link-checker' );
                                }
                                ?>
                            </strong>
                            <span id="tzbl-progress-detail">
                                <?php
                                if ( 'done' !== $scan['phase'] ) {
                                    /* translators: 1: items read, 2: total items */
                                    printf( esc_html__( '%1$s of %2$s posts and comments read.', 'toolszu-broken-link-checker' ), esc_html( number_format_i18n( $scan['done'] ) ), esc_html( number_format_i18n( max( $scan['done'], $scan['total'] ) ) ) );
                                    echo ' ';
                                }
                                if ( $due ) {
                                    /* translators: %s: number of links */
                                    printf( esc_html( _n( '%s link waiting to be checked.', '%s links waiting to be checked.', $due, 'toolszu-broken-link-checker' ) ), esc_html( number_format_i18n( $due ) ) );
                                } elseif ( 'done' === $scan['phase'] ) {
                                    $last = (int) get_option( 'tzbl_last_run', 0 );
                                    /* translators: %s: time ago */
                                    echo $last ? esc_html( sprintf( __( 'Last check %s ago. Links are checked again automatically.', 'toolszu-broken-link-checker' ), human_time_diff( $last ) ) ) : esc_html__( 'Links are checked again automatically.', 'toolszu-broken-link-checker' );
                                }
                                ?>
                            </span>
                        </div>
                        <div class="tzbl-bar"><span id="tzbl-bar" style="width:<?php echo esc_attr( (string) self::percent( $scan, $counts, $due ) ); ?>%"></span></div>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tzbl-progress-btn">
                            <input type="hidden" name="action" value="tzbl_check_now">
                            <?php wp_nonce_field( 'tzbl_check_now' ); ?>
                            <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Check now', 'toolszu-broken-link-checker' ); ?></button>
                        </form>
                    </section>

                    <section class="tzbl-kpis" aria-label="<?php esc_attr_e( 'Summary', 'toolszu-broken-link-checker' ); ?>">
                        <?php
                        $kpis = array(
                            'broken'   => array( $counts['broken'], __( 'Broken', 'toolszu-broken-link-checker' ), $counts['broken_images'] ? sprintf( /* translators: %s: number of images */ _n( 'incl. %s image', 'incl. %s images', $counts['broken_images'], 'toolszu-broken-link-checker' ), number_format_i18n( $counts['broken_images'] ) ) : __( 'Fix these first', 'toolszu-broken-link-checker' ) ),
                            'warning'  => array( $counts['warning'], __( 'Warnings', 'toolszu-broken-link-checker' ), __( 'Could not be checked', 'toolszu-broken-link-checker' ) ),
                            'redirect' => array( $counts['redirect'], __( 'Redirects', 'toolszu-broken-link-checker' ), __( 'Can be updated', 'toolszu-broken-link-checker' ) ),
                            'ok'       => array( $counts['ok'], __( 'Working', 'toolszu-broken-link-checker' ), __( 'No problems', 'toolszu-broken-link-checker' ) ),
                        );
                        foreach ( $kpis as $key => $kpi ) :
                            ?>
                            <a class="tzbl-kpi is-<?php echo esc_attr( $key ); ?><?php echo esc_attr( $key === $status ? ' is-active' : '' ); ?>" href="<?php echo esc_url( self::url( self::PAGE, array( 'status' => $key ) ) ); ?>">
                                <span class="tzbl-kpi-label"><?php echo esc_html( $kpi[1] ); ?></span>
                                <span class="tzbl-kpi-value" data-kpi="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( number_format_i18n( $kpi[0] ) ); ?></span>
                                <span class="tzbl-kpi-foot"><?php echo esc_html( $kpi[2] ); ?></span>
                            </a>
                        <?php endforeach; ?>
                        <a class="tzbl-kpi is-404" href="<?php echo esc_url( self::url( self::PAGE_404 ) ); ?>">
                            <span class="tzbl-kpi-label"><?php esc_html_e( '404 errors', 'toolszu-broken-link-checker' ); ?></span>
                            <span class="tzbl-kpi-value"><?php echo esc_html( number_format_i18n( $nf['hits'] ) ); ?></span>
                            <span class="tzbl-kpi-foot"><?php esc_html_e( 'Visits in the last 7 days', 'toolszu-broken-link-checker' ); ?></span>
                        </a>
                    </section>

                    <div class="tzbl-card tzbl-table-card">
                        <div class="tzbl-filters">
                            <div class="tzbl-pills" role="list">
                                <?php
                                $filters = array(
                                    'all'       => array( __( 'All', 'toolszu-broken-link-checker' ), $counts['total'] - $counts['dismissed'] ),
                                    'broken'    => array( $labels['broken'], $counts['broken'] ),
                                    'warning'   => array( $labels['warning'], $counts['warning'] ),
                                    'redirect'  => array( $labels['redirect'], $counts['redirect'] ),
                                    'ok'        => array( $labels['ok'], $counts['ok'] ),
                                    'pending'   => array( $labels['pending'], $counts['pending'] ),
                                    'dismissed' => array( $labels['dismissed'], $counts['dismissed'] ),
                                );
                                foreach ( $filters as $key => $f ) :
                                    if ( ! $f[1] && ! in_array( $key, array( 'all', 'broken', $status ), true ) ) continue;
                                    ?>
                                    <a role="listitem" class="tzbl-pill<?php echo esc_attr( $key === $status ? ' is-active' : '' ); ?>" href="<?php echo esc_url( self::url( self::PAGE, array_filter( array( 'status' => $key, 'kind' => $kind, 'place' => $place, 's' => $search ) ) ) ); ?>"><?php echo esc_html( $f[0] ); ?> <span><?php echo esc_html( number_format_i18n( $f[1] ) ); ?></span></a>
                                <?php endforeach; ?>
                            </div>
                            <form method="get" class="tzbl-search">
                                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                                <input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
                                <label class="screen-reader-text" for="tzbl-kind"><?php esc_html_e( 'Type', 'toolszu-broken-link-checker' ); ?></label>
                                <select id="tzbl-kind" name="kind" class="tzbl-select">
                                    <option value=""><?php esc_html_e( 'Links and images', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="link" <?php selected( $kind, 'link' ); ?>><?php esc_html_e( 'Links only', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="image" <?php selected( $kind, 'image' ); ?>><?php esc_html_e( 'Images only', 'toolszu-broken-link-checker' ); ?></option>
                                </select>
                                <label class="screen-reader-text" for="tzbl-place"><?php esc_html_e( 'Where', 'toolszu-broken-link-checker' ); ?></label>
                                <select id="tzbl-place" name="place" class="tzbl-select">
                                    <option value=""><?php esc_html_e( 'All websites', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="internal" <?php selected( $place, 'internal' ); ?>><?php esc_html_e( 'This site', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="external" <?php selected( $place, 'external' ); ?>><?php esc_html_e( 'Other websites', 'toolszu-broken-link-checker' ); ?></option>
                                </select>
                                <label class="screen-reader-text" for="tzbl-s"><?php esc_html_e( 'Search links', 'toolszu-broken-link-checker' ); ?></label>
                                <input type="search" id="tzbl-s" name="s" value="<?php echo esc_attr( $search ); ?>" class="tzbl-input" placeholder="<?php esc_attr_e( 'Search address or link text', 'toolszu-broken-link-checker' ); ?>">
                                <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Filter', 'toolszu-broken-link-checker' ); ?></button>
                                <a class="tzbl-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'tzbl_export', 'type' => 'links', 'status' => $status ), admin_url( 'admin-post.php' ) ), 'tzbl_export' ) ); ?>">
                                    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true"><path d="M12 4v11m0 0-4-4m4 4 4-4M5 20h14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    <?php esc_html_e( 'CSV', 'toolszu-broken-link-checker' ); ?>
                                </a>
                            </form>
                        </div>

                        <?php if ( ! $result['rows'] ) : ?>
                            <div class="tzbl-empty">
                                <?php if ( 'broken' === $status && 'done' === $scan['phase'] && ! $due ) : ?>
                                    <div class="tzbl-empty-icon is-good" aria-hidden="true">✓</div>
                                    <strong><?php esc_html_e( 'No broken links', 'toolszu-broken-link-checker' ); ?></strong>
                                    <p><?php esc_html_e( 'Every link and image that was checked works. New links are checked as soon as you publish.', 'toolszu-broken-link-checker' ); ?></p>
                                <?php elseif ( $busy && ! $counts['total'] ) : ?>
                                    <strong><?php esc_html_e( 'Your first scan has started', 'toolszu-broken-link-checker' ); ?></strong>
                                    <p><?php esc_html_e( 'Links appear here as they are found. You can leave this page: the scan continues in the background.', 'toolszu-broken-link-checker' ); ?></p>
                                <?php else : ?>
                                    <strong><?php esc_html_e( 'Nothing here', 'toolszu-broken-link-checker' ); ?></strong>
                                    <p><?php esc_html_e( 'No links match this filter.', 'toolszu-broken-link-checker' ); ?></p>
                                <?php endif; ?>
                            </div>
                        <?php else : ?>

                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="tzbl-row-form">
                                <input type="hidden" name="action" value="tzbl_link_action">
                                <input type="hidden" name="return" value="<?php echo esc_url( $self_url ); ?>">
                                <?php wp_nonce_field( 'tzbl_link_action' ); ?>
                            </form>

                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="tzbl-bulk-form">
                                <input type="hidden" name="action" value="tzbl_bulk">
                                <input type="hidden" name="return" value="<?php echo esc_url( $self_url ); ?>">
                                <?php wp_nonce_field( 'tzbl_bulk' ); ?>
                                <div class="tzbl-bulk">
                                    <label class="screen-reader-text" for="tzbl-bulk-op"><?php esc_html_e( 'Bulk action', 'toolszu-broken-link-checker' ); ?></label>
                                    <select id="tzbl-bulk-op" name="bulk" class="tzbl-select">
                                        <option value=""><?php esc_html_e( 'With selected…', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="recheck"><?php esc_html_e( 'Check again', 'toolszu-broken-link-checker' ); ?></option>
                                        <?php if ( 'dismissed' === $status ) : ?>
                                            <option value="restore"><?php esc_html_e( 'Show again in the list', 'toolszu-broken-link-checker' ); ?></option>
                                        <?php else : ?>
                                            <option value="dismiss"><?php esc_html_e( 'Not broken (dismiss)', 'toolszu-broken-link-checker' ); ?></option>
                                        <?php endif; ?>
                                        <option value="final"><?php esc_html_e( 'Update redirected links to the final address', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="unlink" data-confirm="<?php esc_attr_e( 'Remove these links from your posts? The link text is kept.', 'toolszu-broken-link-checker' ); ?>"><?php esc_html_e( 'Remove links (keep text)', 'toolszu-broken-link-checker' ); ?></option>
                                    </select>
                                    <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Apply', 'toolszu-broken-link-checker' ); ?></button>
                                    <span class="tzbl-muted">
                                        <?php
                                        /* translators: %s: number of links */
                                        printf( esc_html( _n( '%s link', '%s links', $result['total'], 'toolszu-broken-link-checker' ) ), esc_html( number_format_i18n( $result['total'] ) ) );
                                        ?>
                                    </span>
                                </div>

                                <div class="tzbl-table-wrap">
                                <table class="tzbl-table">
                                    <thead>
                                        <tr>
                                            <th class="tzbl-col-cb"><input type="checkbox" class="tzbl-check-all" aria-label="<?php esc_attr_e( 'Select all', 'toolszu-broken-link-checker' ); ?>"></th>
                                            <th><?php esc_html_e( 'Link', 'toolszu-broken-link-checker' ); ?></th>
                                            <th class="tzbl-col-status"><?php esc_html_e( 'Status', 'toolszu-broken-link-checker' ); ?></th>
                                            <th class="tzbl-col-where"><?php esc_html_e( 'Found in', 'toolszu-broken-link-checker' ); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ( $result['rows'] as $link ) : self::link_row( $link, $places[ (int) $link->id ] ?? array(), $labels ); endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                            </form>
                            <?php self::pagination( $result['total'], 30, $page ); ?>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                self::sidebar( array(
                    __( 'A link is marked broken only after it fails twice, at least 30 minutes apart, so a short outage is not reported.', 'toolszu-broken-link-checker' ),
                    __( 'Warnings are sites that block automated checks or need a login. They usually work in a browser: open them to be sure.', 'toolszu-broken-link-checker' ),
                    __( 'Editing or removing a link changes the post and keeps a revision, so you can undo it from the post editor.', 'toolszu-broken-link-checker' ),
                    __( 'Working links are checked again every few days. You can change this under Settings.', 'toolszu-broken-link-checker' ),
                ) );
                ?>
            </div>
        </div>
        <?php
    }

    private static function percent( $scan, $counts, $due ) {
        if ( 'done' !== $scan['phase'] ) {
            return $scan['total'] ? min( 100, (int) round( $scan['done'] / max( 1, $scan['total'] ) * 50 ) ) : 5;
        }
        $total = max( 1, $counts['total'] - $counts['dismissed'] );
        return min( 100, 50 + (int) round( ( $total - min( $total, $due ) ) / $total * 50 ) );
    }

    private static function link_row( $link, $places, $labels ) {
        $id       = (int) $link->id;
        $status   = (int) $link->dismissed ? 'dismissed' : $link->status;
        $is_image = $places && 'image' === $places[0]->kind;
        $anchor   = $places ? $places[0]->anchor : '';
        $detail   = trim( ( (int) $link->http_code >= 300 ? $link->http_code . ' ' : '' ) . $link->error );
        ?>
        <tr class="tzbl-row is-<?php echo esc_attr( $status ); ?>">
            <td class="tzbl-col-cb"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (string) $id ); ?>" aria-label="<?php esc_attr_e( 'Select', 'toolszu-broken-link-checker' ); ?>"></td>
            <td class="tzbl-col-link">
                <div class="tzbl-url">
                    <span class="tzbl-kind" title="<?php echo $is_image ? esc_attr__( 'Image', 'toolszu-broken-link-checker' ) : esc_attr__( 'Link', 'toolszu-broken-link-checker' ); ?>" aria-hidden="true">
                        <?php if ( $is_image ) : ?>
                            <svg viewBox="0 0 24 24" width="15" height="15"><rect x="3" y="5" width="18" height="14" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="m3 16 5-5 4 4 3-3 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
                        <?php else : ?>
                            <svg viewBox="0 0 24 24" width="15" height="15"><path d="M10 14a3.5 3.5 0 0 0 5 0l3-3a3.5 3.5 0 0 0-5-5l-1 1M14 10a3.5 3.5 0 0 0-5 0l-3 3a3.5 3.5 0 0 0 5 5l1-1" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                        <?php endif; ?>
                    </span>
                    <a href="<?php echo esc_url( $link->url ); ?>" target="_blank" rel="noopener noreferrer" class="tzbl-url-text"><?php echo esc_html( $link->url ); ?></a>
                </div>
                <?php if ( '' !== $anchor ) : ?>
                    <div class="tzbl-anchor">“<?php echo esc_html( $anchor ); ?>”</div>
                <?php endif; ?>
                <div class="tzbl-actions">
                    <button type="button" class="tzbl-act" data-edit="<?php echo esc_attr( (string) $id ); ?>" aria-expanded="false"><?php esc_html_e( 'Edit address', 'toolszu-broken-link-checker' ); ?></button>
                    <?php if ( ! $is_image ) : ?>
                        <button type="submit" form="tzbl-row-form" name="op" value="unlink:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act" data-confirm="<?php esc_attr_e( 'Remove this link from your posts? The link text is kept.', 'toolszu-broken-link-checker' ); ?>"><?php esc_html_e( 'Remove link', 'toolszu-broken-link-checker' ); ?></button>
                    <?php endif; ?>
                    <?php if ( 'redirect' === $status && $link->final_url ) : ?>
                        <button type="submit" form="tzbl-row-form" name="op" value="final:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Use final address', 'toolszu-broken-link-checker' ); ?></button>
                    <?php endif; ?>
                    <?php if ( 'broken' === $status && (int) $link->internal ) : ?>
                        <a class="tzbl-act" href="<?php echo esc_url( self::url( self::PAGE_REDIRECTS, array( 'source' => TZBL_Redirects::normalize_source( $link->url ), 'target' => TZBL_Monitor::suggest( $link->url ) ) ) . '#tzbl-add' ); ?>"><?php esc_html_e( 'Redirect', 'toolszu-broken-link-checker' ); ?></a>
                    <?php endif; ?>
                    <button type="submit" form="tzbl-row-form" name="op" value="recheck:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Check again', 'toolszu-broken-link-checker' ); ?></button>
                    <?php if ( 'dismissed' === $status ) : ?>
                        <button type="submit" form="tzbl-row-form" name="op" value="restore:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Show again', 'toolszu-broken-link-checker' ); ?></button>
                    <?php elseif ( in_array( $status, array( 'broken', 'warning', 'redirect' ), true ) ) : ?>
                        <button type="submit" form="tzbl-row-form" name="op" value="dismiss:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Not broken', 'toolszu-broken-link-checker' ); ?></button>
                    <?php endif; ?>
                </div>
                <div class="tzbl-edit" id="tzbl-edit-<?php echo esc_attr( (string) $id ); ?>" hidden>
                    <label class="screen-reader-text" for="tzbl-new-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'New address', 'toolszu-broken-link-checker' ); ?></label>
                    <input type="url" form="tzbl-row-form" id="tzbl-new-<?php echo esc_attr( (string) $id ); ?>" name="new_url[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( $link->final_url ? $link->final_url : $link->url ); ?>" class="tzbl-input">
                    <button type="submit" form="tzbl-row-form" name="op" value="replace:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-btn tzbl-btn-primary"><?php esc_html_e( 'Update everywhere', 'toolszu-broken-link-checker' ); ?></button>
                    <button type="button" class="tzbl-btn" data-edit="<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Cancel', 'toolszu-broken-link-checker' ); ?></button>
                </div>
            </td>
            <td class="tzbl-col-status">
                <span class="tzbl-status is-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $labels[ $status ] ?? $status ); ?></span>
                <?php if ( 'redirect' === $status && $link->final_url ) : ?>
                    <div class="tzbl-detail" title="<?php echo esc_attr( $link->final_url ); ?>">→ <span class="tzbl-break"><?php echo esc_html( self::short( $link->final_url ) ); ?></span></div>
                <?php elseif ( '' !== $detail && 'ok' !== $status ) : ?>
                    <div class="tzbl-detail"><?php echo esc_html( $detail ); ?></div>
                <?php endif; ?>
                <?php if ( 'pending' === $status && (int) $link->fails ) : ?>
                    <div class="tzbl-detail"><?php esc_html_e( 'Failed once, checking again soon', 'toolszu-broken-link-checker' ); ?></div>
                <?php endif; ?>
                <div class="tzbl-when">
                    <?php
                    echo esc_html( $link->last_check ? self::ago( $link->last_check ) : __( 'Not checked yet', 'toolszu-broken-link-checker' ) );
                    if ( $link->response_ms && 'ok' === $status ) {
                        $ms = (int) $link->response_ms;
                        /* translators: %s: milliseconds */
                        echo ' · ' . esc_html( $ms < 1000 ? sprintf( __( '%s ms', 'toolszu-broken-link-checker' ), number_format_i18n( $ms ) ) : sprintf( /* translators: %s: seconds */ __( '%s s', 'toolszu-broken-link-checker' ), number_format_i18n( $ms / 1000, 1 ) ) );
                    }
                    ?>
                </div>
            </td>
            <td class="tzbl-col-where">
                <?php foreach ( array_slice( $places, 0, 2 ) as $place ) : ?>
                    <div class="tzbl-place">
                        <?php if ( $place->edit ) : ?>
                            <a href="<?php echo esc_url( $place->edit ); ?>"><?php echo esc_html( $place->title ); ?></a>
                        <?php else : ?>
                            <?php echo esc_html( $place->title ); ?>
                        <?php endif; ?>
                        <?php if ( $place->view ) : ?>
                            <a class="tzbl-view" href="<?php echo esc_url( $place->view ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'View', 'toolszu-broken-link-checker' ); ?>">↗</a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if ( (int) $link->used > 2 ) : ?>
                    <div class="tzbl-muted">
                        <?php
                        /* translators: %s: number of other posts */
                        printf( esc_html( _n( '+ %s more', '+ %s more', (int) $link->used - 2, 'toolszu-broken-link-checker' ) ), esc_html( number_format_i18n( (int) $link->used - 2 ) ) );
                        ?>
                    </div>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /* ---------------------------------------------------------------- Link handlers */

    public function handle_link_action() {
        self::check( 'tzbl_link_action' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $op = isset( $_POST['op'] ) ? sanitize_text_field( wp_unslash( $_POST['op'] ) ) : '';
        // Validate: "action:id" with a known action.
        if ( ! preg_match( '/^(replace|unlink|final|recheck|dismiss|restore):(\d+)$/', $op, $m ) ) self::back( self::PAGE, 'none' );
        $what = $m[1];
        $id   = absint( $m[2] );
        if ( ! $id ) self::back( self::PAGE, 'none' );

        switch ( $what ) {
            case 'replace':
                $new = isset( $_POST['new_url'][ $id ] ) ? esc_url_raw( wp_unslash( $_POST['new_url'][ $id ] ) ) : '';
                $n   = $new ? TZBL_Links::replace( $id, $new ) : 0;
                self::back( self::PAGE, $n ? 'replaced' : 'unchanged', $n );
                break;
            case 'unlink':
                $n = TZBL_Links::unlink( $id );
                self::back( self::PAGE, $n ? 'unlinked' : 'unchanged', $n );
                break;
            case 'final':
                $n = TZBL_Links::use_final( $id );
                self::back( self::PAGE, $n ? 'replaced' : 'unchanged', $n );
                break;
            case 'recheck':
                TZBL_Checker::check_now( $id );
                self::back( self::PAGE, 'rechecked' );
                break;
            case 'dismiss':
                TZBL_Links::dismiss( array( $id ), true );
                self::back( self::PAGE, 'dismissed', 1 );
                break;
            case 'restore':
                TZBL_Links::dismiss( array( $id ), false );
                self::back( self::PAGE, 'restored', 1 );
                break;
        }
        // phpcs:enable
        self::back( self::PAGE, 'none' );
    }

    public function handle_bulk() {
        self::check( 'tzbl_bulk' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $op  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
        if ( ! in_array( $op, array( 'recheck', 'dismiss', 'restore', 'unlink', 'final' ), true ) ) $op = ''; // Validate: known actions only.
        $ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) ) : array();
        // phpcs:enable
        if ( ! $ids || ! $op ) self::back( self::PAGE, 'none' );

        switch ( $op ) {
            case 'recheck':
                TZBL_Links::schedule_recheck( $ids );
                self::back( self::PAGE, 'queued', count( $ids ) );
                break;
            case 'dismiss':
                TZBL_Links::dismiss( $ids, true );
                self::back( self::PAGE, 'dismissed', count( $ids ) );
                break;
            case 'restore':
                TZBL_Links::dismiss( $ids, false );
                self::back( self::PAGE, 'restored', count( $ids ) );
                break;
            case 'unlink':
                $n = 0;
                foreach ( $ids as $id ) $n += TZBL_Links::unlink( $id );
                self::back( self::PAGE, $n ? 'unlinked' : 'unchanged', $n );
                break;
            case 'final':
                $n = 0;
                foreach ( $ids as $id ) $n += TZBL_Links::use_final( $id );
                self::back( self::PAGE, $n ? 'replaced' : 'unchanged', $n );
                break;
        }
        self::back( self::PAGE, 'none' );
    }

    public function handle_check_now() {
        self::check( 'tzbl_check_now' );
        $done = TZBL_Cron::work( 20 );
        if ( ! $done['read'] && ! $done['checked'] ) self::back( self::PAGE, 'nothing' );
        self::back( self::PAGE, 'checked', $done['checked'] );
    }

    /** Called every few seconds while the Links page is open and work is waiting. */
    public function ajax_tick() {
        check_ajax_referer( 'tzbl_tick', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( null, 403 );
        TZBL_Cron::work( 8 );
        $scan   = TZBL_Parser::scan_state();
        $counts = TZBL_Links::counts();
        $due    = TZBL_Cron::due();
        wp_send_json_success( array(
            'scanning' => 'done' !== $scan['phase'],
            'read'     => (int) $scan['done'],
            'total'    => (int) max( $scan['done'], $scan['total'] ),
            'due'      => $due,
            'percent'  => self::percent( $scan, $counts, $due ),
            'counts'   => $counts,
        ) );
    }

    public function handle_export() {
        if ( ! current_user_can( self::CAP ) ) wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'toolszu-broken-link-checker' ), 403 );
        check_admin_referer( 'tzbl_export' );
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified above
        $type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'links';
        $status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
        // phpcs:enable

        $rows = array();
        if ( 'redirects' === $type ) {
            $rows[] = array( 'source', 'target', 'code', 'hits', 'last_hit', 'enabled', 'note' );
            foreach ( TZBL_Redirects::all() as $r ) {
                $rows[] = array( $r->source, $r->target, $r->code, $r->hits, $r->last_hit, $r->enabled, $r->note );
            }
        } elseif ( '404' === $type ) {
            $rows[] = array( 'address', 'visits', 'bot_visits', 'last_referrer', 'first_seen', 'last_seen' );
            $data   = TZBL_Monitor::query( array( 'per_page' => 200, 'page' => 1 ) );
            $pages  = (int) ceil( $data['total'] / 200 );
            for ( $p = 1; $p <= max( 1, $pages ); $p++ ) {
                if ( $p > 1 ) $data = TZBL_Monitor::query( array( 'per_page' => 200, 'page' => $p ) );
                foreach ( $data['rows'] as $r ) {
                    $rows[] = array( $r->url, $r->hits, $r->bot_hits, $r->referrer, $r->first_seen, $r->last_seen );
                }
            }
        } else {
            $type   = 'links';
            $rows[] = array( 'url', 'status', 'http_code', 'details', 'final_url', 'type', 'link_text', 'found_in', 'edit_link', 'last_checked' );
            $page   = 1;
            do {
                $data   = TZBL_Links::query( array( 'status' => $status, 'per_page' => 200, 'page' => $page ) );
                $places = TZBL_Links::places( wp_list_pluck( $data['rows'], 'id' ), 1 );
                foreach ( $data['rows'] as $l ) {
                    $where  = $places[ (int) $l->id ][0] ?? null;
                    $rows[] = array( $l->url, (int) $l->dismissed ? 'dismissed' : $l->status, $l->http_code, $l->error, $l->final_url, $where ? $where->kind : '', $where ? $where->anchor : '', $where ? $where->title : '', $where ? $where->edit : '', $l->last_check );
                }
                $page++;
            } while ( count( $data['rows'] ) === 200 );
        }

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'link-checker-' . $type . '-' . gmdate( 'Y-m-d' ) . '.csv' ) . '"' );
        $out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the download
        fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 mark for Excel
        foreach ( $rows as $row ) fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $row ) );
        fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming the download
        exit;
    }

    /** Stops spreadsheet programs from running values as formulas. */
    public static function csv_safe( $value ) {
        $value = (string) $value;
        return ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $value : $value;
    }

    /* ---------------------------------------------------------------- 404 Monitor */

    public function page_404() {
        if ( ! current_user_can( self::CAP ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only
        $who    = isset( $_GET['who'] ) ? sanitize_key( wp_unslash( $_GET['who'] ) ) : 'humans';
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $order  = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'hits';
        $page   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
        // phpcs:enable
        $settings = TZBL_Settings::get();
        $counts   = TZBL_Monitor::counts();
        $result   = TZBL_Monitor::query( array( 'who' => $who, 'search' => $search, 'orderby' => $order, 'page' => $page ) );
        $self_url = self::url( self::PAGE_404, array_filter( array( 'who' => $who, 's' => $search, 'orderby' => $order, 'paged' => $page > 1 ? $page : null ) ) );
        ?>
        <div class="wrap tzbl-wrap">
            <h1 class="screen-reader-text"><?php esc_html_e( '404 Monitor', 'toolszu-broken-link-checker' ); ?></h1>
            <?php self::header( self::PAGE_404 ); ?>
            <?php self::notice(); ?>

            <div class="tzbl-layout">
                <div class="tzbl-main">
                    <?php if ( ! $settings['monitor'] ) : ?>
                        <div class="tzbl-banner">
                            <?php esc_html_e( 'The 404 monitor is turned off, so missing pages are not being logged.', 'toolszu-broken-link-checker' ); ?>
                            <a href="<?php echo esc_url( self::url( self::PAGE_SETTINGS ) . '#tzbl-monitor' ); ?>"><?php esc_html_e( 'Turn it on', 'toolszu-broken-link-checker' ); ?></a>
                        </div>
                    <?php endif; ?>

                    <section class="tzbl-kpis tzbl-kpis-3" aria-label="<?php esc_attr_e( 'Summary', 'toolszu-broken-link-checker' ); ?>">
                        <div class="tzbl-kpi is-broken">
                            <span class="tzbl-kpi-label"><?php esc_html_e( 'Visits to missing pages', 'toolszu-broken-link-checker' ); ?></span>
                            <span class="tzbl-kpi-value"><?php echo esc_html( number_format_i18n( $counts['hits'] ) ); ?></span>
                            <span class="tzbl-kpi-foot"><?php esc_html_e( 'People, last 7 days', 'toolszu-broken-link-checker' ); ?></span>
                        </div>
                        <div class="tzbl-kpi is-warning">
                            <span class="tzbl-kpi-label"><?php esc_html_e( 'Missing addresses', 'toolszu-broken-link-checker' ); ?></span>
                            <span class="tzbl-kpi-value"><?php echo esc_html( number_format_i18n( $counts['urls'] ) ); ?></span>
                            <span class="tzbl-kpi-foot"><?php esc_html_e( 'Asked for in the last 7 days', 'toolszu-broken-link-checker' ); ?></span>
                        </div>
                        <div class="tzbl-kpi is-pending">
                            <span class="tzbl-kpi-label"><?php esc_html_e( 'Bot requests', 'toolszu-broken-link-checker' ); ?></span>
                            <span class="tzbl-kpi-value"><?php echo esc_html( number_format_i18n( $counts['bots'] ) ); ?></span>
                            <span class="tzbl-kpi-foot"><?php esc_html_e( 'Crawlers and scanners, last 7 days', 'toolszu-broken-link-checker' ); ?></span>
                        </div>
                    </section>

                    <div class="tzbl-card tzbl-table-card">
                        <div class="tzbl-filters">
                            <div class="tzbl-pills">
                                <?php
                                foreach ( array(
                                    'humans' => __( 'Visited by people', 'toolszu-broken-link-checker' ),
                                    'bots'   => __( 'Bots only', 'toolszu-broken-link-checker' ),
                                    'all'    => __( 'All', 'toolszu-broken-link-checker' ),
                                ) as $key => $label ) :
                                    ?>
                                    <a class="tzbl-pill<?php echo esc_attr( $key === $who ? ' is-active' : '' ); ?>" href="<?php echo esc_url( self::url( self::PAGE_404, array_filter( array( 'who' => $key, 's' => $search, 'orderby' => $order ) ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
                                <?php endforeach; ?>
                            </div>
                            <form method="get" class="tzbl-search">
                                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_404 ); ?>">
                                <input type="hidden" name="who" value="<?php echo esc_attr( $who ); ?>">
                                <label class="screen-reader-text" for="tzbl-order"><?php esc_html_e( 'Sort by', 'toolszu-broken-link-checker' ); ?></label>
                                <select id="tzbl-order" name="orderby" class="tzbl-select">
                                    <option value="hits" <?php selected( $order, 'hits' ); ?>><?php esc_html_e( 'Most visits', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="last_seen" <?php selected( $order, 'last_seen' ); ?>><?php esc_html_e( 'Most recent', 'toolszu-broken-link-checker' ); ?></option>
                                </select>
                                <label class="screen-reader-text" for="tzbl-s404"><?php esc_html_e( 'Search', 'toolszu-broken-link-checker' ); ?></label>
                                <input type="search" id="tzbl-s404" name="s" value="<?php echo esc_attr( $search ); ?>" class="tzbl-input" placeholder="<?php esc_attr_e( 'Search address or referrer', 'toolszu-broken-link-checker' ); ?>">
                                <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Filter', 'toolszu-broken-link-checker' ); ?></button>
                                <a class="tzbl-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'tzbl_export', 'type' => '404' ), admin_url( 'admin-post.php' ) ), 'tzbl_export' ) ); ?>"><?php esc_html_e( 'CSV', 'toolszu-broken-link-checker' ); ?></a>
                            </form>
                        </div>

                        <?php if ( ! $result['rows'] ) : ?>
                            <div class="tzbl-empty">
                                <div class="tzbl-empty-icon is-good" aria-hidden="true">✓</div>
                                <strong><?php esc_html_e( 'No missing pages logged', 'toolszu-broken-link-checker' ); ?></strong>
                                <p><?php esc_html_e( 'When someone opens an address on your site that does not exist, it appears here with a one-click fix.', 'toolszu-broken-link-checker' ); ?></p>
                            </div>
                        <?php else : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="tzbl-nf-form">
                                <input type="hidden" name="action" value="tzbl_nf_action">
                                <input type="hidden" name="return" value="<?php echo esc_url( $self_url ); ?>">
                                <?php wp_nonce_field( 'tzbl_nf_action' ); ?>
                            </form>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <input type="hidden" name="action" value="tzbl_nf_bulk">
                                <input type="hidden" name="return" value="<?php echo esc_url( $self_url ); ?>">
                                <?php wp_nonce_field( 'tzbl_nf_bulk' ); ?>
                                <div class="tzbl-bulk">
                                    <label class="screen-reader-text" for="tzbl-nf-bulk"><?php esc_html_e( 'Bulk action', 'toolszu-broken-link-checker' ); ?></label>
                                    <select id="tzbl-nf-bulk" name="bulk" class="tzbl-select">
                                        <option value=""><?php esc_html_e( 'With selected…', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="delete"><?php esc_html_e( 'Delete', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="ignore"><?php esc_html_e( 'Never log again', 'toolszu-broken-link-checker' ); ?></option>
                                    </select>
                                    <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Apply', 'toolszu-broken-link-checker' ); ?></button>
                                    <span class="tzbl-muted">
                                        <?php
                                        /* translators: %s: number of addresses */
                                        printf( esc_html( _n( '%s address', '%s addresses', $result['total'], 'toolszu-broken-link-checker' ) ), esc_html( number_format_i18n( $result['total'] ) ) );
                                        ?>
                                    </span>
                                </div>
                                <div class="tzbl-table-wrap">
                                <table class="tzbl-table">
                                    <thead>
                                        <tr>
                                            <th class="tzbl-col-cb"><input type="checkbox" class="tzbl-check-all" aria-label="<?php esc_attr_e( 'Select all', 'toolszu-broken-link-checker' ); ?>"></th>
                                            <th><?php esc_html_e( 'Missing address', 'toolszu-broken-link-checker' ); ?></th>
                                            <th class="tzbl-col-num"><?php esc_html_e( 'Visits', 'toolszu-broken-link-checker' ); ?></th>
                                            <th class="tzbl-col-where"><?php esc_html_e( 'Linked from', 'toolszu-broken-link-checker' ); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ( $result['rows'] as $row ) : self::nf_row( $row ); endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                            </form>
                            <?php self::pagination( $result['total'], 30, $page ); ?>
                        <?php endif; ?>

                        <?php if ( $counts['total'] ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tzbl-foot-form">
                                <input type="hidden" name="action" value="tzbl_nf_bulk">
                                <input type="hidden" name="bulk" value="clear">
                                <?php wp_nonce_field( 'tzbl_nf_bulk' ); ?>
                                <button type="submit" class="tzbl-link-btn" data-confirm="<?php esc_attr_e( 'Delete the whole 404 log?', 'toolszu-broken-link-checker' ); ?>"><?php esc_html_e( 'Clear the 404 log', 'toolszu-broken-link-checker' ); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                self::sidebar( array(
                    __( 'Fix the addresses people visit most: they usually come from old links on other websites or from Google.', 'toolszu-broken-link-checker' ),
                    __( 'Redirect sends visitors (and search engines) to the right page. A suggested page is filled in when one matches.', 'toolszu-broken-link-checker' ),
                    __( 'Bots often try addresses like /wp-login.php.bak or /.env. That is normal; you can hide them with "Never log again".', 'toolszu-broken-link-checker' ),
                    __( 'IP addresses are never stored. The log is cleaned automatically.', 'toolszu-broken-link-checker' ),
                ) );
                ?>
            </div>
        </div>
        <?php
    }

    private static function nf_row( $row ) {
        $id      = (int) $row->id;
        $suggest = $row->hits ? TZBL_Monitor::suggest( $row->url ) : '';
        ?>
        <tr class="tzbl-row">
            <td class="tzbl-col-cb"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (string) $id ); ?>" aria-label="<?php esc_attr_e( 'Select', 'toolszu-broken-link-checker' ); ?>"></td>
            <td class="tzbl-col-link tzbl-flat">
                <div class="tzbl-url"><a class="tzbl-url-text" href="<?php echo esc_url( home_url( $row->url ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->url ); ?></a></div>
                <div class="tzbl-when">
                    <?php
                    /* translators: 1: time ago, 2: time ago */
                    printf( esc_html__( 'Last seen %1$s · first %2$s', 'toolszu-broken-link-checker' ), esc_html( self::ago( $row->last_seen ) ), esc_html( self::ago( $row->first_seen ) ) );
                    ?>
                </div>
                <div class="tzbl-actions">
                    <button type="button" class="tzbl-act" data-edit="nf<?php echo esc_attr( (string) $id ); ?>" aria-expanded="false"><?php esc_html_e( 'Redirect', 'toolszu-broken-link-checker' ); ?></button>
                    <button type="submit" form="tzbl-nf-form" name="op" value="ignore:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Never log again', 'toolszu-broken-link-checker' ); ?></button>
                    <button type="submit" form="tzbl-nf-form" name="op" value="delete:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-act"><?php esc_html_e( 'Delete', 'toolszu-broken-link-checker' ); ?></button>
                    <?php if ( $suggest ) : ?>
                        <span class="tzbl-suggest"><?php esc_html_e( 'Suggested:', 'toolszu-broken-link-checker' ); ?> <a href="<?php echo esc_url( $suggest ); ?>" target="_blank" rel="noopener"><?php echo esc_html( wp_make_link_relative( $suggest ) ); ?></a></span>
                    <?php endif; ?>
                </div>
                <div class="tzbl-edit" id="tzbl-edit-nf<?php echo esc_attr( (string) $id ); ?>" hidden>
                    <label class="screen-reader-text" for="tzbl-target-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Send visitors to', 'toolszu-broken-link-checker' ); ?></label>
                    <input type="text" form="tzbl-nf-form" id="tzbl-target-<?php echo esc_attr( (string) $id ); ?>" name="target[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( $suggest ); ?>" class="tzbl-input" placeholder="<?php esc_attr_e( '/new-page/ or https://…', 'toolszu-broken-link-checker' ); ?>">
                    <label class="screen-reader-text" for="tzbl-code-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Type', 'toolszu-broken-link-checker' ); ?></label>
                    <select form="tzbl-nf-form" id="tzbl-code-<?php echo esc_attr( (string) $id ); ?>" name="code[<?php echo esc_attr( (string) $id ); ?>]" class="tzbl-select tzbl-code">
                        <option value="301"><?php esc_html_e( '301 Moved for good', 'toolszu-broken-link-checker' ); ?></option>
                        <option value="302"><?php esc_html_e( '302 Temporary', 'toolszu-broken-link-checker' ); ?></option>
                        <option value="410"><?php esc_html_e( '410 Gone (no new page)', 'toolszu-broken-link-checker' ); ?></option>
                    </select>
                    <button type="submit" form="tzbl-nf-form" name="op" value="redirect:<?php echo esc_attr( (string) $id ); ?>" class="tzbl-btn tzbl-btn-primary"><?php esc_html_e( 'Save redirect', 'toolszu-broken-link-checker' ); ?></button>
                    <button type="button" class="tzbl-btn" data-edit="nf<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Cancel', 'toolszu-broken-link-checker' ); ?></button>
                </div>
            </td>
            <td class="tzbl-col-num">
                <strong><?php echo esc_html( number_format_i18n( (int) $row->hits ) ); ?></strong>
                <?php if ( (int) $row->bot_hits ) : ?>
                    <div class="tzbl-muted">
                        <?php
                        /* translators: %s: number of bot visits */
                        printf( esc_html__( '+%s bots', 'toolszu-broken-link-checker' ), esc_html( number_format_i18n( (int) $row->bot_hits ) ) );
                        ?>
                    </div>
                <?php endif; ?>
            </td>
            <td class="tzbl-col-where"><?php echo '' !== $row->referrer ? '<span class="tzbl-break">' . esc_html( $row->referrer ) . '</span>' : '<span class="tzbl-muted">' . esc_html__( 'Typed in or unknown', 'toolszu-broken-link-checker' ) . '</span>'; ?></td>
        </tr>
        <?php
    }

    public function handle_nf_action() {
        self::check( 'tzbl_nf_action' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $op = isset( $_POST['op'] ) ? sanitize_text_field( wp_unslash( $_POST['op'] ) ) : '';
        // Validate: "action:id" with a known action.
        if ( ! preg_match( '/^(redirect|ignore|delete):(\d+)$/', $op, $m ) ) self::back( self::PAGE_404, 'none' );
        $what = $m[1];
        $id   = absint( $m[2] );
        $row  = $id ? self::nf_get( $id ) : null;
        if ( ! $row ) self::back( self::PAGE_404, 'none' );

        if ( 'redirect' === $what ) {
            $target = isset( $_POST['target'][ $id ] ) ? sanitize_text_field( wp_unslash( $_POST['target'][ $id ] ) ) : '';
            $code   = isset( $_POST['code'][ $id ] ) ? (int) $_POST['code'][ $id ] : 301;
            $saved  = TZBL_Redirects::save( $row->url, $target, $code );
            if ( is_wp_error( $saved ) ) self::fail( self::PAGE_404, $saved );
            TZBL_Monitor::delete( array( $id ) );
            self::back( self::PAGE_404, 'redirect' );
        }
        if ( 'ignore' === $what ) {
            self::ignore( array( $row ) );
            self::back( self::PAGE_404, 'ignored' );
        }
        if ( 'delete' === $what ) {
            TZBL_Monitor::delete( array( $id ) );
            self::back( self::PAGE_404, 'deleted_nf', 1 );
        }
        // phpcs:enable
        self::back( self::PAGE_404, 'none' );
    }

    public function handle_nf_bulk() {
        self::check( 'tzbl_nf_bulk' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $op  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
        if ( ! in_array( $op, array( 'clear', 'ignore', 'delete' ), true ) ) $op = ''; // Validate: known actions only.
        $ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) ) : array();
        // phpcs:enable
        if ( 'clear' === $op ) {
            TZBL_Monitor::clear();
            self::back( self::PAGE_404, 'cleared' );
        }
        if ( ! $ids ) self::back( self::PAGE_404, 'none' );
        if ( 'ignore' === $op ) {
            self::ignore( array_filter( array_map( array( __CLASS__, 'nf_get' ), $ids ) ) );
            self::back( self::PAGE_404, 'ignored' );
        }
        TZBL_Monitor::delete( $ids );
        self::back( self::PAGE_404, 'deleted_nf', count( $ids ) );
    }

    private static function nf_get( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', TZBL_DB::not_found(), $id ) );
    }

    /** Add addresses to the "don't log" list and remove them from the log. */
    private static function ignore( $rows ) {
        $lines = TZBL_Settings::lines( 'ignore_404' );
        foreach ( $rows as $row ) {
            $path = (string) strtok( $row->url, '?' );
            if ( ! in_array( $path, $lines, true ) ) $lines[] = $path;
        }
        TZBL_Settings::update( array( 'ignore_404' => implode( "\n", $lines ) ) );
        TZBL_Monitor::delete( wp_list_pluck( $rows, 'id' ) );
    }

    /* ---------------------------------------------------------------- Redirects */

    public function page_redirects() {
        if ( ! current_user_can( self::CAP ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- prefill only
        $source = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
        $target = isset( $_GET['target'] ) ? esc_url_raw( wp_unslash( $_GET['target'] ) ) : '';
        $edit   = isset( $_GET['edit'] ) ? TZBL_Redirects::get( (int) $_GET['edit'] ) : null;
        // phpcs:enable
        if ( $edit ) {
            $source = $edit->source;
            $target = $edit->target;
        }
        $code      = $edit ? (int) $edit->code : 301;
        $redirects = TZBL_Redirects::all();
        ?>
        <div class="wrap tzbl-wrap">
            <h1 class="screen-reader-text"><?php esc_html_e( 'Redirects', 'toolszu-broken-link-checker' ); ?></h1>
            <?php self::header( self::PAGE_REDIRECTS ); ?>
            <?php self::notice(); ?>

            <div class="tzbl-layout">
                <div class="tzbl-main">
                    <div class="tzbl-card" id="tzbl-add">
                        <h2><?php echo $edit ? esc_html__( 'Edit redirect', 'toolszu-broken-link-checker' ) : esc_html__( 'Add a redirect', 'toolszu-broken-link-checker' ); ?></h2>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tzbl-redirect-form">
                            <input type="hidden" name="action" value="tzbl_redirect_save">
                            <input type="hidden" name="id" value="<?php echo esc_attr( $edit ? (string) $edit->id : '0' ); ?>">
                            <?php wp_nonce_field( 'tzbl_redirect_save' ); ?>
                            <div class="tzbl-field">
                                <label for="tzbl-source"><?php esc_html_e( 'Old address', 'toolszu-broken-link-checker' ); ?></label>
                                <input type="text" id="tzbl-source" name="source" value="<?php echo esc_attr( $source ); ?>" class="tzbl-input" placeholder="/old-page/" required>
                            </div>
                            <span class="tzbl-arrow" aria-hidden="true">→</span>
                            <div class="tzbl-field tzbl-target-field">
                                <label for="tzbl-target"><?php esc_html_e( 'New address', 'toolszu-broken-link-checker' ); ?></label>
                                <input type="text" id="tzbl-target" name="target" value="<?php echo esc_attr( $target ); ?>" class="tzbl-input" placeholder="/new-page/ or https://…">
                            </div>
                            <div class="tzbl-field">
                                <label for="tzbl-code"><?php esc_html_e( 'Type', 'toolszu-broken-link-checker' ); ?></label>
                                <select id="tzbl-code" name="code" class="tzbl-select tzbl-code">
                                    <option value="301" <?php selected( $code, 301 ); ?>><?php esc_html_e( '301 Moved for good', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="302" <?php selected( $code, 302 ); ?>><?php esc_html_e( '302 Temporary', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="307" <?php selected( $code, 307 ); ?>><?php esc_html_e( '307 Temporary (keeps method)', 'toolszu-broken-link-checker' ); ?></option>
                                    <option value="410" <?php selected( $code, 410 ); ?>><?php esc_html_e( '410 Gone (removed for good)', 'toolszu-broken-link-checker' ); ?></option>
                                </select>
                            </div>
                            <div class="tzbl-field tzbl-field-wide">
                                <label for="tzbl-note"><?php esc_html_e( 'Note', 'toolszu-broken-link-checker' ); ?> <span class="tzbl-muted"><?php esc_html_e( '(optional)', 'toolszu-broken-link-checker' ); ?></span></label>
                                <input type="text" id="tzbl-note" name="note" value="<?php echo esc_attr( $edit ? $edit->note : '' ); ?>" class="tzbl-input" maxlength="190">
                            </div>
                            <div class="tzbl-field tzbl-field-btn">
                                <button type="submit" class="tzbl-btn tzbl-btn-primary"><?php echo $edit ? esc_html__( 'Save changes', 'toolszu-broken-link-checker' ) : esc_html__( 'Add redirect', 'toolszu-broken-link-checker' ); ?></button>
                                <?php if ( $edit ) : ?><a class="tzbl-btn" href="<?php echo esc_url( self::url( self::PAGE_REDIRECTS ) ); ?>"><?php esc_html_e( 'Cancel', 'toolszu-broken-link-checker' ); ?></a><?php endif; ?>
                            </div>
                        </form>
                        <p class="tzbl-hint"><?php esc_html_e( 'Use * at the end of the old address to redirect a whole section: /old-blog/* → /blog/* keeps the rest of the address.', 'toolszu-broken-link-checker' ); ?></p>
                    </div>

                    <div class="tzbl-card tzbl-table-card">
                        <div class="tzbl-card-head">
                            <h2>
                                <?php
                                /* translators: %s: number of redirects */
                                printf( esc_html( _n( '%s redirect', '%s redirects', count( $redirects ), 'toolszu-broken-link-checker' ) ), esc_html( number_format_i18n( count( $redirects ) ) ) );
                                ?>
                            </h2>
                            <div class="tzbl-head-actions">
                                <a class="tzbl-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'tzbl_export', 'type' => 'redirects' ), admin_url( 'admin-post.php' ) ), 'tzbl_export' ) ); ?>"><?php esc_html_e( 'Export CSV', 'toolszu-broken-link-checker' ); ?></a>
                                <button type="button" class="tzbl-btn" data-edit="import" aria-expanded="false"><?php esc_html_e( 'Import CSV', 'toolszu-broken-link-checker' ); ?></button>
                            </div>
                        </div>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="tzbl-edit tzbl-import" id="tzbl-edit-import" hidden>
                            <input type="hidden" name="action" value="tzbl_redirect_import">
                            <?php wp_nonce_field( 'tzbl_redirect_import' ); ?>
                            <label for="tzbl-csv"><?php esc_html_e( 'CSV file with the columns: old address, new address, code (optional).', 'toolszu-broken-link-checker' ); ?></label>
                            <input type="file" id="tzbl-csv" name="csv" accept=".csv,text/csv" required>
                            <button type="submit" class="tzbl-btn tzbl-btn-primary"><?php esc_html_e( 'Import', 'toolszu-broken-link-checker' ); ?></button>
                        </form>

                        <?php if ( ! $redirects ) : ?>
                            <div class="tzbl-empty">
                                <strong><?php esc_html_e( 'No redirects yet', 'toolszu-broken-link-checker' ); ?></strong>
                                <p><?php esc_html_e( 'Add one above, or fix a missing page from the 404 Monitor in one click.', 'toolszu-broken-link-checker' ); ?></p>
                            </div>
                        <?php else : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <input type="hidden" name="action" value="tzbl_redirect_bulk">
                                <?php wp_nonce_field( 'tzbl_redirect_bulk' ); ?>
                                <div class="tzbl-bulk">
                                    <label class="screen-reader-text" for="tzbl-r-bulk"><?php esc_html_e( 'Bulk action', 'toolszu-broken-link-checker' ); ?></label>
                                    <select id="tzbl-r-bulk" name="bulk" class="tzbl-select">
                                        <option value=""><?php esc_html_e( 'With selected…', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="enable"><?php esc_html_e( 'Turn on', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="disable"><?php esc_html_e( 'Turn off', 'toolszu-broken-link-checker' ); ?></option>
                                        <option value="delete"><?php esc_html_e( 'Delete', 'toolszu-broken-link-checker' ); ?></option>
                                    </select>
                                    <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Apply', 'toolszu-broken-link-checker' ); ?></button>
                                </div>
                                <div class="tzbl-table-wrap">
                                <table class="tzbl-table">
                                    <thead>
                                        <tr>
                                            <th class="tzbl-col-cb"><input type="checkbox" class="tzbl-check-all" aria-label="<?php esc_attr_e( 'Select all', 'toolszu-broken-link-checker' ); ?>"></th>
                                            <th><?php esc_html_e( 'Old address', 'toolszu-broken-link-checker' ); ?></th>
                                            <th><?php esc_html_e( 'New address', 'toolszu-broken-link-checker' ); ?></th>
                                            <th class="tzbl-col-num"><?php esc_html_e( 'Used', 'toolszu-broken-link-checker' ); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ( $redirects as $r ) : ?>
                                        <tr class="tzbl-row<?php echo esc_attr( (int) $r->enabled ? '' : ' is-off' ); ?>">
                                            <td class="tzbl-col-cb"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (string) $r->id ); ?>" aria-label="<?php esc_attr_e( 'Select', 'toolszu-broken-link-checker' ); ?>"></td>
                                            <td class="tzbl-col-link tzbl-flat">
                                                <div class="tzbl-url"><span class="tzbl-code-pill"><?php echo esc_html( (string) $r->code ); ?></span> <span class="tzbl-url-text"><?php echo esc_html( $r->source ); ?></span></div>
                                                <?php if ( '' !== $r->note ) : ?><div class="tzbl-anchor"><?php echo esc_html( $r->note ); ?></div><?php endif; ?>
                                                <div class="tzbl-actions">
                                                    <a class="tzbl-act" href="<?php echo esc_url( self::url( self::PAGE_REDIRECTS, array( 'edit' => (int) $r->id ) ) . '#tzbl-add' ); ?>"><?php esc_html_e( 'Edit', 'toolszu-broken-link-checker' ); ?></a>
                                                    <?php if ( ! (int) $r->enabled ) : ?><span class="tzbl-status is-pending"><?php esc_html_e( 'Off', 'toolszu-broken-link-checker' ); ?></span><?php endif; ?>
                                                </div>
                                            </td>
                                            <td><span class="tzbl-break"><?php echo 410 === (int) $r->code ? '<span class="tzbl-muted">' . esc_html__( 'Gone', 'toolszu-broken-link-checker' ) . '</span>' : esc_html( $r->target ); ?></span></td>
                                            <td class="tzbl-col-num">
                                                <strong><?php echo esc_html( number_format_i18n( (int) $r->hits ) ); ?></strong>
                                                <div class="tzbl-muted"><?php echo esc_html( $r->last_hit ? self::ago( $r->last_hit ) : __( 'Not yet', 'toolszu-broken-link-checker' ) ); ?></div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                self::sidebar( array(
                    __( 'Use 301 when a page has moved for good: search engines move its ranking to the new address.', 'toolszu-broken-link-checker' ),
                    __( 'Use 410 for pages you removed on purpose, so search engines drop them faster.', 'toolszu-broken-link-checker' ),
                    __( 'Redirects work for any address, even pages that still exist.', 'toolszu-broken-link-checker' ),
                    __( 'Redirects are stored in one cached list, so they don\'t slow your site down.', 'toolszu-broken-link-checker' ),
                ) );
                ?>
            </div>
        </div>
        <?php
    }

    public function handle_redirect_save() {
        self::check( 'tzbl_redirect_save' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $saved = TZBL_Redirects::save(
            isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '',
            isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '',
            isset( $_POST['code'] ) ? (int) $_POST['code'] : 301,
            isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '',
            isset( $_POST['id'] ) ? (int) $_POST['id'] : 0
        );
        // phpcs:enable
        if ( is_wp_error( $saved ) ) self::fail( self::PAGE_REDIRECTS, $saved );
        self::back( self::PAGE_REDIRECTS, 'redirect' );
    }

    public function handle_redirect_bulk() {
        self::check( 'tzbl_redirect_bulk' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $op  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
        if ( ! in_array( $op, array( 'enable', 'disable', 'delete' ), true ) ) $op = ''; // Validate: known actions only.
        $ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) ) : array();
        // phpcs:enable
        if ( ! $ids || ! $op ) self::back( self::PAGE_REDIRECTS, 'none' );
        if ( 'delete' === $op ) {
            TZBL_Redirects::delete( $ids );
            self::back( self::PAGE_REDIRECTS, 'deleted_r', count( $ids ) );
        }
        TZBL_Redirects::set_enabled( $ids, 'enable' === $op );
        self::back( self::PAGE_REDIRECTS, 'toggled', count( $ids ) );
    }

    public function handle_redirect_import() {
        self::check( 'tzbl_redirect_import' );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        // Validate the upload with sanitized scalar values first.
        $error = isset( $_FILES['csv']['error'] ) ? absint( $_FILES['csv']['error'] ) : UPLOAD_ERR_NO_FILE;
        $size  = isset( $_FILES['csv']['size'] ) ? absint( $_FILES['csv']['size'] ) : 0;
        $name  = isset( $_FILES['csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['csv']['name'] ) ) : '';
        $type  = wp_check_filetype( $name, array( 'csv' => 'text/csv' ) );
        if ( UPLOAD_ERR_OK !== $error || ! $size || $size > 2 * MB_IN_BYTES || 'csv' !== $type['ext'] ) {
            self::back( self::PAGE_REDIRECTS, 'bad_file' );
        }
        // Let WordPress handle the upload: it checks the file and its real type.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $upload = wp_handle_upload(
            $_FILES['csv'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- validated above; wp_handle_upload() sanitizes the name and checks the file type.
            array(
                'test_form' => false,
                'mimes'     => array( 'csv' => 'text/csv' ),
            )
        );
        // phpcs:enable
        if ( empty( $upload['file'] ) || ! empty( $upload['error'] ) ) self::back( self::PAGE_REDIRECTS, 'bad_file' );
        $text = file_get_contents( $upload['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local file we just uploaded
        wp_delete_file( $upload['file'] ); // Only the redirects are kept, never the file.
        $text   = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
        $result = TZBL_Redirects::import_csv( $text ); // Sanitizes and validates every row.
        self::back( self::PAGE_REDIRECTS, 'imported', $result['added'] );
    }

    /* ---------------------------------------------------------------- Settings */

    public function page_settings() {
        if ( ! current_user_can( self::CAP ) ) return;
        $s     = TZBL_Settings::get();
        $types = TZBL_Settings::scannable_types();
        ?>
        <div class="wrap tzbl-wrap tzbl-settings">
            <h1 class="screen-reader-text"><?php esc_html_e( 'Link Checker Settings', 'toolszu-broken-link-checker' ); ?></h1>
            <?php self::header( self::PAGE_SETTINGS ); ?>
            <?php self::notice(); ?>

            <div class="tzbl-layout">
                <div class="tzbl-main">
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <input type="hidden" name="action" value="tzbl_settings">
                        <?php wp_nonce_field( 'tzbl_settings' ); ?>

                        <div class="tzbl-card">
                            <h2><?php esc_html_e( 'What to check', 'toolszu-broken-link-checker' ); ?></h2>
                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row"><?php esc_html_e( 'Content', 'toolszu-broken-link-checker' ); ?></th>
                                    <td>
                                        <fieldset class="tzbl-checks">
                                            <legend class="screen-reader-text"><?php esc_html_e( 'Content', 'toolszu-broken-link-checker' ); ?></legend>
                                            <?php foreach ( $types as $type => $label ) : ?>
                                                <label><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
                                            <?php endforeach; ?>
                                            <label><input type="checkbox" name="comments" value="1" <?php checked( $s['comments'] ); ?>> <?php esc_html_e( 'Approved comments', 'toolszu-broken-link-checker' ); ?></label>
                                        </fieldset>
                                        <p class="description"><?php esc_html_e( 'Only published content is checked.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php esc_html_e( 'Check', 'toolszu-broken-link-checker' ); ?></th>
                                    <td>
                                        <fieldset class="tzbl-checks">
                                            <legend class="screen-reader-text"><?php esc_html_e( 'Check', 'toolszu-broken-link-checker' ); ?></legend>
                                            <label><input type="checkbox" name="images" value="1" <?php checked( $s['images'] ); ?>> <?php esc_html_e( 'Images', 'toolszu-broken-link-checker' ); ?></label>
                                            <label><input type="checkbox" name="internal" value="1" <?php checked( $s['internal'] ); ?>> <?php esc_html_e( 'Links to this site', 'toolszu-broken-link-checker' ); ?></label>
                                            <label><input type="checkbox" name="external" value="1" aria-describedby="tzbl-external-note" <?php checked( $s['external'] ); ?>> <?php esc_html_e( 'Links to other websites', 'toolszu-broken-link-checker' ); ?></label>
                                        </fieldset>
                                        <p class="description" id="tzbl-external-note"><?php esc_html_e( 'Links to other websites are off by default. When you turn them on, your server sends a request to each website you link to, so those websites see your server\'s IP address and the linked address. No data is sent to Toolszu.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-exclude"><?php esc_html_e( 'Skip these links', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <textarea id="tzbl-exclude" name="exclude" rows="3" class="large-text code" placeholder="amazon.com&#10;https://example.com/members/*"><?php echo esc_textarea( $s['exclude'] ); ?></textarea>
                                        <p class="description"><?php esc_html_e( 'One per line: part of an address, or use * as a wildcard. Useful for sites that always block checks.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <div class="tzbl-card">
                            <h2><?php esc_html_e( 'Checking', 'toolszu-broken-link-checker' ); ?></h2>
                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row"><label for="tzbl-recheck"><?php esc_html_e( 'Check working links again every', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <select id="tzbl-recheck" name="recheck_days">
                                            <?php foreach ( array( 1, 3, 7, 14, 30 ) as $d ) : ?>
                                                <option value="<?php echo esc_attr( (string) $d ); ?>" <?php selected( (int) $s['recheck_days'], $d ); ?>>
                                                    <?php
                                                    /* translators: %s: number of days */
                                                    echo esc_html( sprintf( _n( '%s day', '%s days', $d, 'toolszu-broken-link-checker' ), number_format_i18n( $d ) ) );
                                                    ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-batch"><?php esc_html_e( 'Links per run', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <input type="number" id="tzbl-batch" name="batch" min="1" max="100" value="<?php echo esc_attr( (string) (int) $s['batch'] ); ?>" class="small-text">
                                        <p class="description"><?php esc_html_e( 'Links checked every 5 minutes. Lower it on slow hosting.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-timeout"><?php esc_html_e( 'Wait for an answer', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <input type="number" id="tzbl-timeout" name="timeout" min="3" max="60" value="<?php echo esc_attr( (string) (int) $s['timeout'] ); ?>" class="small-text"> <?php esc_html_e( 'seconds', 'toolszu-broken-link-checker' ); ?>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <div class="tzbl-card">
                            <h2><?php esc_html_e( 'Broken links on your site', 'toolszu-broken-link-checker' ); ?></h2>
                            <p class="tzbl-hint"><?php esc_html_e( 'Until you fix them, broken links can be shown differently to visitors. Your posts are not changed.', 'toolszu-broken-link-checker' ); ?></p>
                            <fieldset class="tzbl-radios">
                                <legend class="screen-reader-text"><?php esc_html_e( 'Broken links on your site', 'toolszu-broken-link-checker' ); ?></legend>
                                <?php
                                foreach ( array(
                                    'none'     => __( 'Leave them as they are', 'toolszu-broken-link-checker' ),
                                    'nofollow' => __( 'Add "nofollow", so search engines don\'t follow them', 'toolszu-broken-link-checker' ),
                                    'strike'   => __( 'Show them struck through', 'toolszu-broken-link-checker' ),
                                    'text'     => __( 'Show only the link text, without the link', 'toolszu-broken-link-checker' ),
                                ) as $value => $label ) :
                                    ?>
                                    <label><input type="radio" name="display" value="<?php echo esc_attr( $value ); ?>" <?php checked( $s['display'], $value ); ?>> <?php echo esc_html( $label ); ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                        </div>

                        <div class="tzbl-card" id="tzbl-monitor">
                            <h2><?php esc_html_e( '404 monitor', 'toolszu-broken-link-checker' ); ?></h2>
                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row"><?php esc_html_e( 'Log missing pages', 'toolszu-broken-link-checker' ); ?></th>
                                    <td>
                                        <label><input type="checkbox" name="monitor" value="1" <?php checked( $s['monitor'] ); ?>> <?php esc_html_e( 'Record addresses on this site that give a 404 error', 'toolszu-broken-link-checker' ); ?></label><br>
                                        <label><input type="checkbox" name="log_bots" value="1" <?php checked( $s['log_bots'] ); ?>> <?php esc_html_e( 'Include requests from bots and crawlers', 'toolszu-broken-link-checker' ); ?></label>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-keep"><?php esc_html_e( 'Keep the log for', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <select id="tzbl-keep" name="keep_days">
                                            <?php foreach ( array( 30, 90, 180, 365 ) as $d ) : ?>
                                                <option value="<?php echo esc_attr( (string) $d ); ?>" <?php selected( (int) $s['keep_days'], $d ); ?>>
                                                    <?php
                                                    /* translators: %s: number of days */
                                                    echo esc_html( sprintf( _n( '%s day', '%s days', $d, 'toolszu-broken-link-checker' ), number_format_i18n( $d ) ) );
                                                    ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-ignore"><?php esc_html_e( 'Don\'t log', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <textarea id="tzbl-ignore" name="ignore_404" rows="3" class="large-text code" placeholder="/wp-login.php.bak&#10;*.env"><?php echo esc_textarea( $s['ignore_404'] ); ?></textarea>
                                        <p class="description"><?php esc_html_e( 'One address per line. Use * as a wildcard.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <div class="tzbl-card">
                            <h2><?php esc_html_e( 'Email report', 'toolszu-broken-link-checker' ); ?></h2>
                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row"><label for="tzbl-freq"><?php esc_html_e( 'Send a report', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <select id="tzbl-freq" name="email_freq">
                                            <option value="off" <?php selected( $s['email_freq'], 'off' ); ?>><?php esc_html_e( 'Never', 'toolszu-broken-link-checker' ); ?></option>
                                            <option value="daily" <?php selected( $s['email_freq'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'toolszu-broken-link-checker' ); ?></option>
                                            <option value="weekly" <?php selected( $s['email_freq'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'toolszu-broken-link-checker' ); ?></option>
                                        </select>
                                        <p class="description"><?php esc_html_e( 'New broken links and the most-visited missing pages. Nothing is sent when there is no news.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="tzbl-to"><?php esc_html_e( 'Send to', 'toolszu-broken-link-checker' ); ?></label></th>
                                    <td>
                                        <input type="text" id="tzbl-to" name="email_to" value="<?php echo esc_attr( $s['email_to'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
                                        <p class="description"><?php esc_html_e( 'Separate several addresses with commas. Empty: the site\'s admin email.', 'toolszu-broken-link-checker' ); ?></p>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <p class="submit"><button type="submit" class="tzbl-btn tzbl-btn-primary tzbl-btn-lg"><?php esc_html_e( 'Save settings', 'toolszu-broken-link-checker' ); ?></button></p>
                    </form>

                    <div class="tzbl-card">
                        <h2><?php esc_html_e( 'Tools', 'toolszu-broken-link-checker' ); ?></h2>
                        <div class="tzbl-tools">
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <input type="hidden" name="action" value="tzbl_rescan">
                                <?php wp_nonce_field( 'tzbl_rescan' ); ?>
                                <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Scan all content again', 'toolszu-broken-link-checker' ); ?></button>
                                <p class="description"><?php esc_html_e( 'Reads every post again. Check results are kept.', 'toolszu-broken-link-checker' ); ?></p>
                            </form>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <input type="hidden" name="action" value="tzbl_test_email">
                                <?php wp_nonce_field( 'tzbl_test_email' ); ?>
                                <button type="submit" class="tzbl-btn"><?php esc_html_e( 'Send a test report', 'toolszu-broken-link-checker' ); ?></button>
                                <p class="description"><?php esc_html_e( 'Sends the report now, to the addresses above.', 'toolszu-broken-link-checker' ); ?></p>
                            </form>
                        </div>
                    </div>

                    <div class="tzbl-card tzbl-danger">
                        <h2><?php esc_html_e( 'Start over', 'toolszu-broken-link-checker' ); ?></h2>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="tzbl_reset">
                            <?php wp_nonce_field( 'tzbl_reset' ); ?>
                            <p><label><input type="checkbox" name="confirm" value="1"> <?php esc_html_e( 'Delete all link results, the 404 log and all redirects', 'toolszu-broken-link-checker' ); ?></label></p>
                            <button type="submit" class="tzbl-btn tzbl-btn-danger"><?php esc_html_e( 'Delete everything', 'toolszu-broken-link-checker' ); ?></button>
                        </form>
                    </div>
                </div>

                <?php
                self::sidebar( array(
                    __( 'Everything runs on your own site. Links are checked by your server; no data is sent to Toolszu.', 'toolszu-broken-link-checker' ),
                    __( 'Checks run every 5 minutes in small batches, so they never slow your site down.', 'toolszu-broken-link-checker' ),
                    __( 'Changing what to check scans your content again; results you already have are kept.', 'toolszu-broken-link-checker' ),
                    __( 'Deactivating keeps your results and redirects. Deleting the plugin removes everything.', 'toolszu-broken-link-checker' ),
                ) );
                ?>
            </div>
        </div>
        <?php
    }

    public function handle_settings() {
        self::check( 'tzbl_settings' );
        $old   = TZBL_Settings::get();
        $types = array_keys( TZBL_Settings::scannable_types() );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in check()
        $post_types = isset( $_POST['post_types'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['post_types'] ) ), $types ) ) : array();
        $display    = isset( $_POST['display'] ) ? sanitize_key( wp_unslash( $_POST['display'] ) ) : 'none';
        $freq       = isset( $_POST['email_freq'] ) ? sanitize_key( wp_unslash( $_POST['email_freq'] ) ) : 'off';
        $clean      = function ( $key ) {
            $text = isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
            return implode( "\n", array_slice( array_filter( array_map( 'trim', preg_split( '/\R/', $text ) ) ), 0, 500 ) );
        };
        $new = array(
            'post_types'   => $post_types,
            'comments'     => ! empty( $_POST['comments'] ),
            'images'       => ! empty( $_POST['images'] ),
            'internal'     => ! empty( $_POST['internal'] ),
            'external'     => ! empty( $_POST['external'] ),
            'exclude'      => $clean( 'exclude' ),
            'recheck_days' => isset( $_POST['recheck_days'] ) && in_array( (int) $_POST['recheck_days'], array( 1, 3, 7, 14, 30 ), true ) ? (int) $_POST['recheck_days'] : 3,
            'batch'        => isset( $_POST['batch'] ) ? max( 1, min( 100, (int) $_POST['batch'] ) ) : 15,
            'timeout'      => isset( $_POST['timeout'] ) ? max( 3, min( 60, (int) $_POST['timeout'] ) ) : 15,
            'display'      => in_array( $display, array( 'none', 'nofollow', 'strike', 'text' ), true ) ? $display : 'none',
            'monitor'      => ! empty( $_POST['monitor'] ),
            'log_bots'     => ! empty( $_POST['log_bots'] ),
            'keep_days'    => isset( $_POST['keep_days'] ) && in_array( (int) $_POST['keep_days'], array( 30, 90, 180, 365 ), true ) ? (int) $_POST['keep_days'] : 90,
            'ignore_404'   => $clean( 'ignore_404' ),
            'email_freq'   => in_array( $freq, array( 'off', 'daily', 'weekly' ), true ) ? $freq : 'off',
            'email_to'     => isset( $_POST['email_to'] ) ? implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', sanitize_text_field( wp_unslash( $_POST['email_to'] ) ) ) ) ) ) : '',
        );
        // phpcs:enable
        TZBL_Settings::update( $new );
        TZBL_Links::flush();

        $rescan = false;
        foreach ( array( 'post_types', 'comments', 'images', 'internal', 'external', 'exclude' ) as $key ) {
            if ( $old[ $key ] != $new[ $key ] ) $rescan = true; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arrays and booleans from the form
        }
        if ( $rescan ) TZBL_Parser::start_scan();
        self::back( self::PAGE_SETTINGS, $rescan ? 'saved_scan' : 'saved' );
    }

    public function handle_rescan() {
        self::check( 'tzbl_rescan' );
        TZBL_Parser::start_scan();
        self::back( self::PAGE, 'rescan' );
    }

    public function handle_test_email() {
        self::check( 'tzbl_test_email' );
        $sent = TZBL_Email::send( time() - WEEK_IN_SECONDS, true );
        self::back( self::PAGE_SETTINGS, $sent ? 'mail_ok' : 'mail_fail' );
    }

    public function handle_reset() {
        self::check( 'tzbl_reset' );
        if ( empty( $_POST['confirm'] ) ) self::back( self::PAGE_SETTINGS, 'no_reset' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check()
        global $wpdb;
        foreach ( array( TZBL_DB::links(), TZBL_DB::instances(), TZBL_DB::not_found(), TZBL_DB::redirects() ) as $table ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin tables
            $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
        }
        TZBL_Redirects::rebuild();
        delete_transient( 'tzbl_404_counts' );
        TZBL_Parser::start_scan();
        self::back( self::PAGE_SETTINGS, 'reset' );
    }

    /* ---------------------------------------------------------------- Dashboard widget */

    public function dashboard_widget() {
        if ( ! current_user_can( self::CAP ) ) return;
        wp_add_dashboard_widget( 'tzbl_widget', __( 'Broken Link Checker', 'toolszu-broken-link-checker' ), array( $this, 'render_widget' ) );
    }

    public function render_widget() {
        $c  = TZBL_Links::counts();
        $nf = TZBL_Monitor::counts();
        $items = array(
            array( $c['broken'], __( 'Broken links', 'toolszu-broken-link-checker' ), self::url( self::PAGE, array( 'status' => 'broken' ) ), $c['broken'] ? 'is-broken' : '' ),
            array( $c['redirect'], __( 'Redirects', 'toolszu-broken-link-checker' ), self::url( self::PAGE, array( 'status' => 'redirect' ) ), 'is-redirect' ),
            array( $nf['hits'], __( '404 visits (7 days)', 'toolszu-broken-link-checker' ), self::url( self::PAGE_404 ), 'is-404' ),
        );
        echo '<div class="tzbl-widget">';
        foreach ( $items as $item ) {
            printf(
                '<a class="tzbl-widget-item %4$s" href="%3$s"><strong>%1$s</strong><span>%2$s</span></a>',
                esc_html( number_format_i18n( $item[0] ) ),
                esc_html( $item[1] ),
                esc_url( $item[2] ),
                esc_attr( $item[3] )
            );
        }
        echo '</div>';
        if ( TZBL_Parser::is_scanning() ) {
            echo '<p class="tzbl-widget-note">' . esc_html__( 'The first scan is still running.', 'toolszu-broken-link-checker' ) . '</p>';
        }
    }
}
