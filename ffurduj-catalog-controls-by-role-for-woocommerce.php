<?php

/**
 * Plugin Name:       Ffurduj Catalog Controls by Role for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/ffurduj-catalog-controls-by-role-for-woocommerce/
 * Description:       Fast, lightweight WooCommerce product visibility control by user role. Indexed lookup table, HPOS & Block/Store API ready, zero admin nag banners.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            CleanWoo Tools
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ffurduj-catalog-controls-by-role-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3.1
 *
 * @package CleanRoleVisibility
 */
defined( 'ABSPATH' ) || exit;
if ( function_exists( 'crvw_fs' ) ) {
    crvw_fs()->set_basename( false, __FILE__ );
    return;
}
define( 'CRVW_VERSION', '1.0.0' );
define( 'CRVW_DB_VERSION', '1.0.0' );
define( 'CRVW_PLUGIN_FILE', __FILE__ );
define( 'CRVW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRVW_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CRVW_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
if ( !function_exists( 'crvw_fs' ) ) {
    /**
     * Minimal fallback stub when the Freemius SDK directory is absent (e.g., stripped dev checkouts).
     */
    class CRVW_FS_Fallback {
        /** @return bool */
        public function can_use_premium_code() {
            return false;
        }

        /** @return string */
        public function get_upgrade_url() {
            return admin_url( 'admin.php?page=crvw-settings&tab=pro' );
        }

        /** @return string */
        public function get_trial_url() {
            return admin_url( 'admin.php?page=crvw-settings&tab=pro' );
        }

        /** @return bool */
        public function is_trial() {
            return false;
        }

        /** @return bool */
        public function is_registered() {
            return false;
        }

        /**
         * No-op compatibility method for set_basename().
         *
         * @param bool   $is_premium Whether this is the premium build.
         * @param string $file       Main plugin file path.
         * @return void
         */
        public function set_basename( $is_premium, $file ) {
        }

    }

    /**
     * Initialize Freemius SDK for Ffurduj Catalog Controls by Role for WooCommerce (ID: 48158).
     *
     * @return Freemius|CRVW_FS_Fallback
     */
    function crvw_fs() {
        global $crvw_fs;
        if ( !isset( $crvw_fs ) ) {
            $sdk_path = CRVW_PLUGIN_DIR . 'vendor/freemius/start.php';
            if ( file_exists( $sdk_path ) ) {
                require_once $sdk_path;
                $crvw_fs = fs_dynamic_init( array(
                    'id'               => '48158',
                    'slug'             => 'ffurduj-catalog-controls-by-role-for-woocommerce',
                    'premium_slug'     => 'ffurduj-catalog-controls-by-role-for-woocommerce-premium',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_c4a482925b55bdaa4be19596a012f',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Pro',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'trial'            => array(
                        'days'               => 14,
                        'is_require_payment' => false,
                    ),
                    'menu'             => array(
                        'slug'       => 'crvw-settings',
                        'first-path' => 'admin.php?page=crvw-settings',
                        'contact'    => true,
                        'support'    => false,
                        'parent'     => array(
                            'slug' => 'woocommerce',
                        ),
                    ),
                    'is_live'          => true,
                    'is_org_compliant' => true,
                ) );
            } else {
                $crvw_fs = new CRVW_FS_Fallback();
            }
        }
        return $crvw_fs;
    }

    crvw_fs();
    do_action( 'crvw_fs_loaded' );
}
if ( !function_exists( 'crvw_fs_uninstall_cleanup' ) ) {
    /**
     * Uninstall cleanup (Freemius forbids uninstall.php, so this runs on the
     * Freemius 'after_uninstall' hook). Deletes plugin data only when the store
     * owner opted in via WooCommerce -> Role Visibility -> General -> Delete data on uninstall.
     */
    function crvw_fs_uninstall_cleanup() {
        $crvw_settings = get_option( 'crvw_settings', array() );
        if ( !is_array( $crvw_settings ) || empty( $crvw_settings['delete_on_uninstall'] ) ) {
            return;
        }
        global $wpdb;
        $crvw_table = $wpdb->prefix . 'crvw_rules';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $crvw_table ) );
        delete_option( 'crvw_settings' );
        delete_option( 'crvw_db_version' );
        delete_option( 'crvw_cache_version' );
    }

}
if ( function_exists( 'crvw_fs' ) && crvw_fs() instanceof Freemius ) {
    crvw_fs()->add_action( 'after_uninstall', 'crvw_fs_uninstall_cleanup' );
}
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-activator.php';
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-repository.php';
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-evaluator.php';
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-catalog-filter.php';
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-admin-product.php';
require_once CRVW_PLUGIN_DIR . 'includes/class-crvw-admin-settings.php';
register_activation_hook( __FILE__, array('CRVW_Activator', 'activate') );
/**
 * Declare WooCommerce feature compatibility (HPOS + Cart & Checkout Blocks).
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );
/**
 * Retrieve plugin settings merged with safe defaults.
 *
 * @return array<string, mixed>
 */
function crvw_get_settings() {
    $defaults = CRVW_Activator::default_settings();
    $saved = get_option( 'crvw_settings', array() );
    if ( !is_array( $saved ) ) {
        $saved = array();
    }
    return wp_parse_args( $saved, $defaults );
}

/**
 * Check whether WooCommerce is active and bootstrap plugin services.
 */
function crvw_init_plugin() {
    if ( !class_exists( 'WooCommerce' ) ) {
        return;
    }
    CRVW_Activator::maybe_upgrade();
    $repository = new CRVW_Repository();
    $settings = crvw_get_settings();
    $evaluator = new CRVW_Evaluator($repository, $settings);
    $catalog_filter = new CRVW_Catalog_Filter($repository, $evaluator, $settings);
    $catalog_filter->register();
    if ( is_admin() ) {
        $admin_product = new CRVW_Admin_Product($repository);
        $admin_product->register();
        $admin_settings = new CRVW_Admin_Settings($repository, $evaluator);
        $admin_settings->register();
    }
    /**
     * Fires once Ffurduj Catalog Controls has registered all hooks.
     *
     * @param CRVW_Repository $repository Rule storage repository.
     * @param CRVW_Evaluator  $evaluator  Visibility decision engine.
     */
    do_action( 'crvw_initialized', $repository, $evaluator );
}

add_action( 'plugins_loaded', 'crvw_init_plugin', 20 );
/**
 * Add direct Settings link on the Plugins screen.
 *
 * @param array<int, string> $links Existing plugin action links.
 * @return array<int, string>
 */
function crvw_plugin_action_links(  $links  ) {
    $settings_url = admin_url( 'admin.php?page=crvw-settings' );
    $settings_link = sprintf( '<a href="%s">%s</a>', esc_url( $settings_url ), esc_html__( 'Settings', 'ffurduj-catalog-controls-by-role-for-woocommerce' ) );
    array_unshift( $links, $settings_link );
    return $links;
}

add_filter( 'plugin_action_links_' . CRVW_PLUGIN_BASENAME, 'crvw_plugin_action_links' );