<?php
/**
 * Sidebar panels: a review box, the other Toolszu plugins and the wider Toolszu apps and tools.
 * Shown only on this plugin's own admin pages. Nothing is loaded from other sites.
 *
 * @package toolszu-broken-link-checker
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TZBL_Promo {

    const SLUG = 'toolszu-broken-link-checker';

    /** The Toolszu plugins on WordPress.org: slug => [name, description, dashicon, colour]. */
    private static function plugins() {
        return array(
            'toolszu-link-shortener'        => array( __( 'Link Shortener', 'toolszu-broken-link-checker' ), __( 'Branded short links, QR codes and click stats.', 'toolszu-broken-link-checker' ), 'dashicons-admin-links', '#6366f1' ),
            'toolszu-image-optimizer'       => array( __( 'Image Optimizer', 'toolszu-broken-link-checker' ), __( 'Smaller images, WebP and AVIF, faster pages.', 'toolszu-broken-link-checker' ), 'dashicons-format-image', '#0ea5e9' ),
            'toolszu-smart-popup'           => array( __( 'Smart Popup', 'toolszu-broken-link-checker' ), __( 'Popups, bars and slide-ins with built-in stats.', 'toolszu-broken-link-checker' ), 'dashicons-megaphone', '#f97316' ),
            'toolszu-pdf-embedder-viewer'   => array( __( 'PDF Embedder & Viewer', 'toolszu-broken-link-checker' ), __( 'Show PDFs on any page in a clean, fast viewer.', 'toolszu-broken-link-checker' ), 'dashicons-pdf', '#ef4444' ),
            'toolszu-ai-bot-access-manager' => array( __( 'AI Bot Access Manager', 'toolszu-broken-link-checker' ), __( 'Block AI training bots, keep AI search bots.', 'toolszu-broken-link-checker' ), 'dashicons-shield-alt', '#10b981' ),
            'toolszu-analytics'             => array( __( 'Analytics', 'toolszu-broken-link-checker' ), __( 'Private, cookie-free stats inside WordPress.', 'toolszu-broken-link-checker' ), 'dashicons-chart-area', '#2563eb' ),
            'toolszu-broken-link-checker'   => array( __( 'Broken Link Checker', 'toolszu-broken-link-checker' ), __( 'Find broken links, log 404s, fix them with redirects.', 'toolszu-broken-link-checker' ), 'dashicons-editor-unlink', '#7c3aed' ),
        );
    }

    /** Toolszu apps and tools outside WordPress: [url, label, dashicon]. */
    private static function ecosystem() {
        return array(
            array( 'https://toolszu.com/tools/', __( 'Free online tools', 'toolszu-broken-link-checker' ), 'dashicons-admin-tools' ),
            array( 'https://toolszu.com/downloads#mobile-apps', __( 'Android apps', 'toolszu-broken-link-checker' ), 'dashicons-smartphone' ),
            array( 'https://toolszu.com/downloads#browser-extensions', __( 'Browser extensions', 'toolszu-broken-link-checker' ), 'dashicons-admin-site-alt3' ),
            array( 'https://toolszu.com/downloads#windows-apps', __( 'Windows apps', 'toolszu-broken-link-checker' ), 'dashicons-desktop' ),
        );
    }

    /**
     * Prints the review box and the "More from Toolszu" box.
     *
     * @param string $card  Card class(es) used by this plugin's sidebar.
     * @param array  $extra Extra links for the second list: [url, label, dashicon].
     */
    public static function render( $card = '', $extra = array() ) {
        $p     = 'tzbl';
        $all   = self::plugins();
        $self  = isset( $all[ self::SLUG ] ) ? $all[ self::SLUG ][0] : '';
        $links = array_merge( $extra, self::ecosystem() );
        ?>
        <div class="<?php echo esc_attr( trim( $card . ' ' . $p . '-promo ' . $p . '-promo-review' ) ); ?>">
            <div class="<?php echo esc_attr( $p ); ?>-promo-stars" aria-hidden="true">
                <?php for ( $i = 0; $i < 5; $i++ ) : ?><span class="dashicons dashicons-star-filled"></span><?php endfor; ?>
            </div>
            <h2><?php
                /* translators: %s: plugin name */
                echo esc_html( sprintf( __( 'Enjoying %s?', 'toolszu-broken-link-checker' ), $self ) );
            ?></h2>
            <p><?php esc_html_e( 'A quick review helps other site owners find the plugin and keeps it free.', 'toolszu-broken-link-checker' ); ?></p>
            <p class="<?php echo esc_attr( $p ); ?>-promo-actions">
                <a class="button button-primary" href="<?php echo esc_url( 'https://wordpress.org/support/plugin/' . self::SLUG . '/reviews/#new-post' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'toolszu-broken-link-checker' ); ?></a>
                <a class="button" href="<?php echo esc_url( 'https://wordpress.org/support/plugin/' . self::SLUG . '/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get help', 'toolszu-broken-link-checker' ); ?></a>
            </p>
        </div>

        <div class="<?php echo esc_attr( trim( $card . ' ' . $p . '-promo' ) ); ?>">
            <h2><?php esc_html_e( 'More free Toolszu plugins', 'toolszu-broken-link-checker' ); ?></h2>
            <ul class="<?php echo esc_attr( $p ); ?>-promo-list">
                <?php foreach ( $all as $slug => $item ) :
                    if ( self::SLUG === $slug ) continue;
                    list( $name, $desc, $icon, $color ) = $item;
                    $state = self::state( $slug );
                    ?>
                    <li>
                        <span class="<?php echo esc_attr( $p ); ?>-promo-icon" style="<?php echo esc_attr( '--tzc:' . $color ); ?>"><span class="dashicons <?php echo esc_attr( $icon ); ?>"></span></span>
                        <span class="<?php echo esc_attr( $p ); ?>-promo-text">
                            <a href="<?php echo esc_url( 'https://wordpress.org/plugins/' . $slug . '/' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $name ); ?></a>
                            <small><?php echo esc_html( $desc ); ?></small>
                        </span>
                        <?php if ( 'active' === $state ) : ?>
                            <span class="<?php echo esc_attr( $p ); ?>-promo-tag"><?php esc_html_e( 'Active', 'toolszu-broken-link-checker' ); ?></span>
                        <?php elseif ( 'installed' === $state ) : ?>
                            <span class="<?php echo esc_attr( $p ); ?>-promo-tag"><?php esc_html_e( 'Installed', 'toolszu-broken-link-checker' ); ?></span>
                        <?php elseif ( current_user_can( 'install_plugins' ) ) : ?>
                            <a class="<?php echo esc_attr( $p ); ?>-promo-install" href="<?php echo esc_url( admin_url( 'plugin-install.php?tab=search&type=term&s=' . $slug ) ); ?>"><?php esc_html_e( 'Install', 'toolszu-broken-link-checker' ); ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>

            <p class="<?php echo esc_attr( $p ); ?>-promo-sub"><?php esc_html_e( 'Toolszu everywhere', 'toolszu-broken-link-checker' ); ?></p>
            <ul class="<?php echo esc_attr( $p ); ?>-promo-eco">
                <?php foreach ( $links as $link ) : ?>
                    <li><a href="<?php echo esc_url( $link[0] ); ?>" target="_blank" rel="noopener"><span class="dashicons <?php echo esc_attr( $link[2] ); ?>"></span><?php echo esc_html( $link[1] ); ?></a></li>
                <?php endforeach; ?>
            </ul>
            <p class="<?php echo esc_attr( $p ); ?>-promo-all">
                <a href="https://profiles.wordpress.org/toolszu/#content-plugins" target="_blank" rel="noopener"><?php esc_html_e( 'All Toolszu plugins on WordPress.org', 'toolszu-broken-link-checker' ); ?> &rarr;</a>
            </p>
        </div>
        <?php
    }

    /** "active", "installed" or "" for a plugin slug. */
    private static function state( $slug ) {
        $file = $slug . '/' . $slug . '.php';
        if ( ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) return '';
        if ( ! function_exists( 'is_plugin_active' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return is_plugin_active( $file ) ? 'active' : 'installed';
    }
}
