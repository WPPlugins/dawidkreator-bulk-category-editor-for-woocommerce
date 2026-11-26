<?php
/**
 * Plugin Name:       DawidKreator Bulk Category Editor for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/dawidkreator-bulk-category-editor-for-woocommerce/
 * Description:       Add, remove, or replace product categories from the native WooCommerce product bulk editor.
 * Version:           1.1.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            DawidKreator
 * Author URI:        https://dawidkreator.pl
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dawidkreator-bulk-category-editor-for-woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   11.2.0
 *
 * @package DawidKreator_Bulk_Category_Editor_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'WBCE_VERSION', '1.1.1' );
define( 'WBCE_PLUGIN_FILE', __FILE__ );
define( 'WBCE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WBCE_TEXT_DOMAIN', 'dawidkreator-bulk-category-editor-for-woocommerce' );

/**
 * Main plugin bootstrap.
 */
final class WBCE_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var WBCE_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return WBCE_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );
	}

	/**
	 * Declare compatibility with WooCommerce features.
	 *
	 * @return void
	 */
	public function declare_wc_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WBCE_PLUGIN_FILE, true );
		}
	}

	/**
	 * Initialize when WooCommerce is available.
	 *
	 * @return void
	 */
	public function init() {
		if ( ! $this->is_woocommerce_active() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			}
			return;
		}

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'init', array( $this, 'bootstrap' ), 20 );
	}

	/**
	 * Load features after WooCommerce registers taxonomies.
	 *
	 * @return void
	 */
	public function bootstrap() {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return;
		}

		require_once WBCE_PLUGIN_DIR . 'includes/class-wbce-category-operations.php';
		require_once WBCE_PLUGIN_DIR . 'includes/class-wbce-admin-notices.php';
		require_once WBCE_PLUGIN_DIR . 'includes/class-wbce-bulk-edit.php';

		WBCE_Bulk_Edit::instance();
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	private function is_woocommerce_active() {
		return function_exists( 'WC' ) && class_exists( 'WooCommerce' );
	}

	/**
	 * Admin notice when WooCommerce is inactive.
	 *
	 * @return void
	 */
	public function woocommerce_missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo esc_html__(
			'DawidKreator Bulk Category Editor for WooCommerce requires WooCommerce to be installed and active.',
			'dawidkreator-bulk-category-editor-for-woocommerce'
		);
		echo '</p></div>';
	}
}

/**
 * Returns the main plugin instance.
 *
 * @return WBCE_Plugin
 */
function wbce_plugin() {
	return WBCE_Plugin::instance();
}

wbce_plugin();
