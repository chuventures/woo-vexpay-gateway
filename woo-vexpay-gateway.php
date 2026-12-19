<?php
/**
 * Plugin Name:       VEXPay Gateway for WooCommerce
 * Plugin URI:        https://vexpay.app/woocommerce-venezuela?utm_source=wp-plugins&utm_campaign=plugin-uri&utm_medium=wp-dash
 * Description:       Accept Venezuela Débito inmediato, Pago Móvil, card (VPOS) and USDT payments via VEXPay.
 * Version:           1.6.2
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            VEXPay
 * Author URI:        https://vexpay.app/?utm_source=wp-plugins&utm_campaign=author-uri&utm_medium=wp-dash
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vexpay-gateway-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package VEXPay_Gateway
 */

defined( 'ABSPATH' ) || exit;

define( 'VEXPAY_GATEWAY_VERSION', '1.6.2' );
define( 'VEXPAY_GATEWAY_FILE', __FILE__ );
define( 'VEXPAY_GATEWAY_PATH', plugin_dir_path( __FILE__ ) );
define( 'VEXPAY_GATEWAY_URL', plugin_dir_url( __FILE__ ) );
/**
 * Hosted VEXPay API origin — not merchant-configurable in settings. Plugin developers can
 * point it at a local API by defining the constant in wp-config.php.
 */
if ( ! defined( 'VEXPAY_GATEWAY_API_BASE_URL' ) ) {
	define( 'VEXPAY_GATEWAY_API_BASE_URL', 'https://api.vexpay.app' );
}

/**
 * Schedule settlement poller (Action Scheduler or WP-Cron).
 */
register_activation_hook(
	__FILE__,
	static function () {
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-helpers.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-poller.php';
		VEXPay_Poller::activate();
	}
);

/**
 * Clear settlement poller schedules.
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-helpers.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-poller.php';
		VEXPay_Poller::deactivate();
	}
);

/**
 * Declare WooCommerce feature compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VEXPAY_GATEWAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', VEXPAY_GATEWAY_FILE, true );
		}
	}
);

/**
 * Bootstrap after plugins load.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'VEXPay Gateway requires WooCommerce to be installed and active.', 'vexpay-gateway-for-woocommerce' );
					echo '</p></div>';
				}
			);
			return;
		}

		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-i18n.php';
		VEXPay_I18n::register();
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-logger.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-helpers.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-api-client.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-marketplace.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-marketplace-admin.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/vexpay-functions.php';
		// Shared VEX Pay core (copied from the VEX Pay monorepo; namespaced, no cURL) and the contract bridge.
		foreach ( array( 'ApiError', 'Contract', 'Webhook', 'Client' ) as $vexpay_core_file ) {
			require_once VEXPAY_GATEWAY_PATH . 'includes/core/' . $vexpay_core_file . '.php';
		}
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-contract.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-webhook.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-poller.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-gateway.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-gateway-vpos.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-gateway-usdt.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-gateway-pago-movil.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-blocks.php';
		require_once VEXPAY_GATEWAY_PATH . 'includes/class-vexpay-plugin.php';

		VEXPay_Plugin::instance()->init();
	},
	20
);
