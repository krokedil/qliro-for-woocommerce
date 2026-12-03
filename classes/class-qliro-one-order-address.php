<?php
/**
 * Compares the order's addresses with the ones the customer has in Qliro.
 *
 * @package Qliro_One/Classes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Qliro_One_Order_Address class.
 *
 * In the redirect flow and on the pay for order page, WooCommerce remains the source of truth; Qliro only fills missing addresses, and differing shipping addresses are noted for the merchant.
 */
class Qliro_One_Order_Address {

	/**
	 * Fill in missing addresses from Qliro, and note a shipping address in Qliro that differs from the order's.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param array    $qliro_order The Qliro admin order.
	 * @return void
	 */
	public static function check_against_qliro( $order, $qliro_order ) {
		// The embedded checkout fills in the WooCommerce checkout from Qliro already, so only orders paid on Qliro's payment page are checked.
		if ( empty( $order->get_meta( '_qliro_one_hpp_url' ) ) ) {
			return;
		}

		$billing  = $qliro_order['BillingAddress'] ?? array();
		$shipping = $qliro_order['ShippingAddress'] ?? array();

		if ( empty( $order->get_billing_address_1() ) && ! empty( $billing['Street'] ) ) {
			self::fill_address( $order, 'billing', $billing );
			$order->add_order_note( __( 'The order had no billing address, so it was filled in with the address from Qliro.', 'qliro-for-woocommerce' ) );
		}

		if ( ! $order->needs_shipping_address() ) {
			return;
		}

		if ( empty( $order->get_shipping_address_1() ) ) {
			$fallback = ! empty( $shipping['Street'] ) ? $shipping : $billing;
			if ( ! empty( $fallback['Street'] ) ) {
				self::fill_address( $order, 'shipping', $fallback );
				$order->add_order_note( __( 'The order had no shipping address, so it was filled in with the address from Qliro.', 'qliro-for-woocommerce' ) );
			}

			return;
		}

		if ( empty( $shipping['Street'] ) || self::is_same_address( $order, $shipping ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				// translators: %s - the shipping address in Qliro.
				__( 'The shipping address in Qliro (%s) differs from the order\'s shipping address. The order has not been changed, so please check which address to ship to.', 'qliro-for-woocommerce' ),
				self::format_address( $shipping )
			)
		);
		Qliro_One_Logger::log( "The shipping address in Qliro differs from the shipping address of WooCommerce order {$order->get_id()}. Added an order note." );
	}

	/**
	 * Set the empty fields of an order address from a Qliro address.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param string   $type Either billing or shipping.
	 * @param array    $address The Qliro address.
	 * @return void
	 */
	private static function fill_address( $order, $type, $address ) {
		$care_of = $address['CareOf'] ?? '';
		$street2 = $address['Street2'] ?? '';

		$fields = array(
			'first_name' => $address['FirstName'] ?? '',
			'last_name'  => $address['LastName'] ?? '',
			'company'    => $address['CompanyName'] ?? '',
			'address_1'  => $address['Street'] ?? '',
			// Same as the embedded checkout, which puts c/o and the second street line together.
			'address_2'  => trim( "$care_of $street2" ),
			'postcode'   => $address['PostalCode'] ?? '',
			'city'       => $address['City'] ?? '',
			'state'      => $address['Area'] ?? '',
			'country'    => $address['CountryCode'] ?? '',
		);

		foreach ( $fields as $field => $value ) {
			$getter = "get_{$type}_{$field}";
			$setter = "set_{$type}_{$field}";

			// Keep anything the order already has, such as a name entered by the merchant.
			if ( empty( $value ) || ! empty( $order->$getter() ) ) {
				continue;
			}

			$order->$setter( sanitize_text_field( $value ) );
		}

		$order->save();
	}

	/**
	 * Whether a Qliro address is the same as the order's shipping address, ignoring case and spacing.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param array    $address The Qliro address.
	 * @return bool
	 */
	private static function is_same_address( $order, $address ) {
		$pairs = array(
			array( $order->get_shipping_address_1(), $address['Street'] ?? '' ),
			array( $order->get_shipping_postcode(), $address['PostalCode'] ?? '' ),
			array( $order->get_shipping_city(), $address['City'] ?? '' ),
		);

		foreach ( $pairs as $pair ) {
			if ( self::normalize( $pair[0] ) !== self::normalize( $pair[1] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize an address field for comparison.
	 *
	 * @param string $value The value.
	 * @return string
	 */
	private static function normalize( $value ) {
		return wc_strtolower( preg_replace( '/\s+/u', '', (string) $value ) );
	}

	/**
	 * Format a Qliro address for an order note.
	 *
	 * @param array $address The Qliro address.
	 * @return string
	 */
	private static function format_address( $address ) {
		$parts = array(
			trim( ( $address['FirstName'] ?? '' ) . ' ' . ( $address['LastName'] ?? '' ) ),
			$address['CareOf'] ?? '',
			$address['Street'] ?? '',
			$address['Street2'] ?? '',
			trim( ( $address['PostalCode'] ?? '' ) . ' ' . ( $address['City'] ?? '' ) ),
		);

		return sanitize_text_field( implode( ', ', array_filter( $parts ) ) );
	}
}
