<?php
/**
 * Helper class to get loyalty configuration for the Qliro order.
 *
 * @package Qliro_One/Classes/Requests/Helpers
 */

/**
 * Helper class to get loyalty configuration for the Qliro order.
 */
class Qliro_One_Helper_Loyalty {
	/**
	 * Get the loyalty configuration for the Qliro order.
	 *
	 * @return array
	 */
	public static function get_loyalty_configuration() {
		return apply_filters( 'qliro_loyalty_configuration', null );
	}

	/**
	 * Add the loyalty configuration to a request body, but only when one is set.
	 *
	 * @param array $body The request body.
	 *
	 * @return array
	 */
	public static function maybe_add_loyalty_configuration( $body ) {
		$loyalty_configuration = self::get_loyalty_configuration();

		if ( null !== $loyalty_configuration ) {
			$body['LoyaltyConfiguration'] = $loyalty_configuration;
		}

		return $body;
	}
}
