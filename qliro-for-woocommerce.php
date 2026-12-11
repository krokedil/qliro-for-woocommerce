<?php // phpcs:ignore
/**
 * Plugin Name: Qliro for WooCommerce
 * Plugin URI: https://krokedil.com/qliro/
 * Description: Qliro Checkout payment gateway for WooCommerce.
 * Author: Krokedil
 * Author URI: https://krokedil.com/
 * Version: 2.6.0
 * Text Domain: qliro-for-woocommerce
 * Domain Path: /languages
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 *
 * WC requires at least: 5.0.0
 * WC tested up to: 11.3.1
 * Requires Plugins: woocommerce
 *
 * Copyright (c) 2021-2026 Krokedil
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

use KrokedilQliroDeps\Krokedil\Shipping\Interfaces\PickupPointServiceInterface;
use KrokedilQliroDeps\Krokedil\Shipping\Interfaces\ShippingRateServiceInterface;
use KrokedilQliroDeps\Krokedil\Shipping\PickupPoints;
use KrokedilQliroDeps\Krokedil\Shipping\ShippingRate;
use KrokedilQliroDeps\Krokedil\WooCommerce\KrokedilWooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Required minimums and constants
 */
define( 'QLIRO_WC_VERSION', '2.6.0' );
define( 'QLIRO_WC_MAIN_FILE', __FILE__ );
define( 'QLIRO_WC_PLUGIN_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );
define( 'QLIRO_WC_PLUGIN_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );

if ( ! class_exists( 'Qliro_One_For_WooCommerce' ) ) {
	/**
	 * Class Qliro_One_For_WooCommerce
	 */
	class Qliro_One_For_WooCommerce {

		/**
		 * The reference the *Singleton* instance of this class.
		 *
		 * @var Qliro_One_For_WooCommerce $instance
		 */
		private static $instance;


		/**
		 * Reference to merchant URLs class.
		 *
		 * @var Qliro_One_Merchant_URLS
		 */
		public $merchant_urls;

		/**
		 *  Reference to API class.
		 *
		 * @var Qliro_One_API
		 */
		public $api;

		/**
		 * Reference to order management class.
		 *
		 * @var Qliro_One_Order_Management
		 */
		public $order_management;

		/**
		 * Pickup points service.
		 *
		 * @var PickupPointServiceInterface $pickup_points_service
		 */
		private $pickup_points_service;

		/**
		 * Pickup points service.
		 *
		 * @var ShippingRateServiceInterface $shipping_rate_service
		 */
		private $shipping_rate_service;

		/**
		 * Reference to metabox class.
		 *
		 * @var Qliro_One_Metabox
		 */
		private $metabox;

		/**
		 * Reference to shipping method class.
		 *
		 * @var Qliro_One_Shipping_Method
		 */
		private $shipping_method;

		/**
		 * Reference to checkout class.
		 *
		 * @var Qliro_One_Checkout
		 */
		private $checkout;

		/**
		 * Reference to API registry class.
		 *
		 * @var Qliro_One_API_Registry
		 */
		private $api_registry;

		/**
		 * Reference to subscriptions class.
		 *
		 * @var Qliro_One_Subscriptions
		 */
		private $subscriptions;

		/**
		 * The WooCommerce package from Krokedil.
		 *
		 * @var KrokedilWooCommerce
		 */
		public $krokedil = null;

		/**
		 * Reference to WCPNS compatibility class.
		 *
		 * @var Qliro_One_Compatibility_WCPNS
		 */
		public $wcpns;

		/**
		 * Order discount class instance.
		 *
		 * @var Qliro_Order_Discount
		 */
		public $order_discount;

		/**
		 * Returns the *Singleton* instance of this class.
		 *
		 * @return Qliro_One_For_WooCommerce The *Singleton* instance.
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Private clone method to prevent cloning of the instance of the
		 * *Singleton* instance.
		 *
		 * @return void
		 */
		private function __clone() {
			wc_doing_it_wrong( __FUNCTION__, __( 'Nope', 'qliro-for-woocommerce' ), '1.0' );
		}

		/**
		 * Private unserialize method to prevent unserializing of the *Singleton*
		 * instance.
		 *
		 * @return void
		 */
		public function __wakeup() {
			wc_doing_it_wrong( __FUNCTION__, __( 'Nope', 'qliro-for-woocommerce' ), '1.0' );
		}

		/**
		 * Protected constructor to prevent creating a new instance of the
		 * *Singleton* via the `new` operator from outside this class.
		 */
		protected function __construct() {
			add_action( 'plugins_loaded', array( $this, 'init' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
			add_action( 'admin_notices', array( $this, 'admin_notice_testmode' ) );
			add_action( 'admin_notices', array( $this, 'admin_upgrade_notice' ) );
		}

		/**
		 * Init the plugin after plugins_loaded so environment variables are set.
		 */
		public function init() {
			$this->migrate_settings();

			// Init the gateway itself.
			$this->init_gateways();
		}

		/**
		 * Adds plugin action links
		 *
		 * @param array $links Plugin action link before filtering.
		 *
		 * @return array Filtered links.
		 */
		public function plugin_action_links( $links ) {
			$setting_link = $this->get_setting_link();
			$plugin_links = array(
				'<a href="' . $setting_link . '">' . __( 'Settings', 'qliro-for-woocommerce' ) . '</a>',
				'<a href="https://krokedil.se/">' . __( 'Support', 'qliro-for-woocommerce' ) . '</a>',
			);

			return array_merge( $plugin_links, $links );
		}

		/**
		 * Get setting link.
		 *
		 * @since 1.0.0
		 *
		 * @return string Setting link
		 */
		public function get_setting_link() {
			$section_slug = 'qliro_one';

			$params = array(
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => $section_slug,
			);

			return add_query_arg( $params, 'admin.php' );
		}

		/**
		 * Initialize the gateway. Called very early - in the context of the plugins_loaded action
		 *
		 * @since 1.0.0
		 */
		public function init_gateways() {
			if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
				return;
			}

			// Include the autoloader from composer. If it fails, we'll just return and not load the plugin. But an admin notice will show to the merchant.
			if ( ! self::init_composer() ) {
				return;
			}

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-assets.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-fields.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-gateway.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-ajax.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-confirmation.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-checkout.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-callbacks.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-product-tab.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-shipping-method-instance.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-metabox.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-scheduled-actions.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-shipping-method.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-subscriptions.php';

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-logger.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-log-masking.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/class-qliro-one-request.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/class-qliro-one-request-post.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/class-qliro-one-request-get.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/class-qliro-one-request-put.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-create-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/get/class-qliro-one-request-admin-get-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/get/class-qliro-one-request-get-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/put/class-qliro-one-request-update-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-update-merchant-reference.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-cancel-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-capture-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-create-merchant-payment.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-return-items.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-save-credit-card.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-add-items.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-update-items.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-om-update-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/post/class-qliro-one-request-upsell-order.php';

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-templates.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-api.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-merchant-urls.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-cart.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-order.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-shipping-methods.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-order-limitations.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-loyalty.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-qliro-one-helper-customer.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-order-management.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-partial-capture-admin-order-page.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-order-discount.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-order-utility.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/class-qliro-one-order-address.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/includes/qliro-one-functions.php';

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/widgets/class-qliro-one-banner-widget.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/widgets/class-qliro-one-payment-widget.php';

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/api/class-qliro-one-callback-auth.php';
			include_once QLIRO_WC_PLUGIN_PATH . '/classes/api/class-qliro-one-api-registry.php';

			include_once QLIRO_WC_PLUGIN_PATH . '/classes/compatibility/class-qliro-one-compatibility-wcpns.php';

			// Masking has to be in place before anything can log.
			Qliro_One_Log_Masking::register();

			$this->api                   = new Qliro_One_API();
			$this->merchant_urls         = new Qliro_One_Merchant_URLS();
			$this->order_management      = new Qliro_One_Order_Management();
			$this->metabox               = new Qliro_One_Metabox();
			$this->order_discount        = new Qliro_Order_Discount();
			$this->checkout              = new Qliro_One_Checkout();
			$this->api_registry          = new Qliro_One_API_Registry();
			$this->subscriptions         = new Qliro_One_Subscriptions();
			$this->pickup_points_service = new PickupPoints();
			$this->shipping_rate_service = new ShippingRate( array( 'show_description' => false ) );
			$this->krokedil              = new KrokedilWooCommerce(
				array(
					'slug'         => 'qoc',
					'price_format' => 'major',
				)
			);

			$this->wcpns = new Qliro_One_Compatibility_WCPNS();

			add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateways' ) );

			add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );
			add_filter( 'woocommerce_shipping_methods', Qliro_One_Shipping_Method::class . '::register' );
		}

		/**
		 * Migrate settings after plugin update.
		 *
		 * @return void
		 */
		public function migrate_settings() {
			if ( ! function_exists( 'wc_string_to_bool' ) ) {
				return;
			}

			// Get the settings for the gateway.
			$settings = get_option( 'woocommerce_qliro_one_settings', array() );
			$migrated = false;

			// If the setting for shipping_in_iframe is 'yes', change it to 'wc_shipping' for the change to a select instead of checkbox.
			if ( isset( $settings['shipping_in_iframe'] ) && 'yes' === $settings['shipping_in_iframe'] ) {
				$settings['shipping_in_iframe'] = 'wc_shipping';
				$migrated                       = true;
			}

			// Before 1.12.0 each widget had an enable checkbox; now a 'none' placement disables it.
			$legacy_widget_toggles = array(
				'banner_widget_enabled'      => 'banner_widget_placement_location',
				'banner_widget_cart_enabled' => 'banner_widget_cart_placement_location',
				'payment_widget_enabled'     => 'payment_widget_placement_location',
			);
			foreach ( $legacy_widget_toggles as $toggle_key => $placement_key ) {
				if ( ! isset( $settings[ $toggle_key ] ) ) {
					continue;
				}

				if ( ! wc_string_to_bool( $settings[ $toggle_key ] ) ) {
					$settings[ $placement_key ] = 'none';
				}
				unset( $settings[ $toggle_key ] );
				$migrated = true;
			}

			if ( $migrated ) {
				update_option( 'woocommerce_qliro_one_settings', $settings );
			}
		}

		/**
		 * Declare compatibility with WooCommerce features.
		 *
		 * @return void
		 */
		public function declare_wc_compatibility() {
			// Declare HPOS compatibility.
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}


		/**
		 * Initialize composers autoloader. If it does not exist, bail and show an error.
		 *
		 * @return mixed
		 */
		private static function init_composer() {
			$autoloader = QLIRO_WC_PLUGIN_PATH . '/vendor/dependencies/autoload.php';

			if ( ! is_readable( $autoloader ) ) {
				self::missing_autoloader();
				return false;
			}

			$autoloader_result = require $autoloader;
			if ( ! $autoloader_result ) {
				return false;
			}

			return $autoloader_result;
		}

		/**
		 * Print error message for missing autoloader.
		 *
		 * @return void
		 */
		private static function missing_autoloader() {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( // phpcs:ignore
					esc_html__( 'Your installation of Qliro for WooCommerce is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'qliro-for-woocommerce' )
				);
			}

			add_action(
				'admin_notices',
				function () {
					?>
						<div class="notice notice-error">
							<p>
								<?php echo esc_html__( 'Your installation of Qliro for WooCommerce is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'qliro-for-woocommerce' ); ?>
							</p>
						</div>
					<?php
				}
			);
		}

		/**
		 * Add the gateways to WooCommerce
		 *
		 * @param  array $methods Payment methods.
		 *
		 * @return array $methods Payment methods.
		 * @since  1.0.0
		 */
		public function add_gateways( $methods ) {
			$methods[] = 'Qliro_One_Gateway';

			return $methods;
		}

		/**
		 * Get the pickup points service.
		 *
		 * @return PickupPointServiceInterface
		 */
		public function pickup_points_service() {
			return $this->pickup_points_service;
		}

		/**
		 * Get the shipping rate service.
		 *
		 * @return ShippingRateServiceInterface
		 */
		public function shipping_rate_service() {
			return $this->shipping_rate_service;
		}

		/**
		 * Get the metabox instance.
		 *
		 * @return Qliro_One_Metabox
		 */
		public function metabox() {
			return $this->metabox;
		}

		/**
		 * Get the shipping method instance.
		 *
		 * @return Qliro_One_Shipping_Method
		 */
		public function shipping_method() {
			return $this->shipping_method;
		}

		/**
		 * Get the checkout instance.
		 *
		 * @return Qliro_One_Checkout
		 */
		public function checkout() {
			return $this->checkout;
		}

		/**
		 * Get the API registry instance.
		 *
		 * @return Qliro_One_API_Registry
		 */
		public function api_registry() {
			return $this->api_registry;
		}

		/**
		 * Get the subscriptions instance.
		 *
		 * @return Qliro_One_Subscriptions
		 */
		public function subscriptions() {
			return $this->subscriptions;
		}

		/**
		 * Show admin notice if test mode is enabled.
		 *
		 * @return void
		 */
		public function admin_notice_testmode() {
			$settings         = get_option( 'woocommerce_qliro_one_settings', array() );
			$testmode_enabled = 'yes' === $settings['testmode'] ?? 'yes';

			if ( $testmode_enabled ) {
				?>
				<div class="notice notice-warning">
					<p>
						<?php
							esc_html_e( 'Qliro for WooCommerce is currently running in test mode. Remember to disable test mode and enter your live credentials before going live.', 'qliro-for-woocommerce' );
						?>
					</p>
				</div>
				<?php
			}
		}

		/**
		 * Display admin notice to upgrade Qliro plugin if the old version is active.
		 */
		public function admin_upgrade_notice() {
			$old_plugin_path      = 'qliro-one-for-woocommerce/qliro-one-for-woocommerce.php';
			$old_plugin_is_active = is_plugin_active( $old_plugin_path );

			if ( ! $old_plugin_is_active ) {
				return;
			}

			// Show the notice if only the old version is active.
			echo '<div class="notice notice-error"><p>';
			printf(
				/* translators: %s: Link to Qliro for WooCommerce plugin */
				wp_kses_post(
					sprintf(
						'<strong>%s</strong> %s',
						esc_html__( 'Important notice:', 'qliro-for-woocommerce' ),
						esc_html__(
							'The currently installed version of the Qliro plugin will no longer receive updates. To continue receiving security fixes and new features, please install the latest version of the Qliro plugin from %s or directly via the WordPress plugin interface (Plugins → Add New → Search for "Qliro for WooCommerce"). Once the new version is installed, make sure to uninstall the old version to prevent any conflicts. This notice will disappear automatically once only the correct version of the Qliro plugin is active.',
							'qliro-for-woocommerce'
						)
					)
				),
				'<a href="https://wordpress.org/plugins/qliro-for-woocommerce/" target="_blank" rel="noopener noreferrer">https://wordpress.org/plugins/qliro-for-woocommerce/</a>'
			);
			echo '</p></div>';
		}
	}
	Qliro_One_For_WooCommerce::get_instance();
}

/**
 * Main instance QOC WooCommerce.
 *
 * Returns the main instance of QOC.
 *
 * @return Qliro_One_For_WooCommerce
 */
function QLIRO_WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName, Universal.Files.SeparateFunctionsFromOO.Mixed
	return Qliro_One_For_WooCommerce::get_instance();
}
