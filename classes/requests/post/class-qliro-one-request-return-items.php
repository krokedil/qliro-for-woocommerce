<?php
/**
 * Class Qliro_One_Request_Return_Items.
 *
 * @package Qliro_One_For_WooCommerce/Classes/Requests/POST
 */

defined( 'ABSPATH' ) || exit;

/**
 * Qliro_One_Request_Return_Items class.
 */
class Qliro_One_Request_Return_Items extends Qliro_One_Request_Post {

	/**
	 * Class constructor.
	 *
	 * @param array $arguments The request arguments.
	 */
	public function __construct( $arguments ) {
		parent::__construct( $arguments );
		$this->log_title = 'Return items';
	}

	/**
	 * Get the request url.
	 *
	 * @return string
	 */
	protected function get_request_url() {
		return $this->get_api_url_base() . 'checkout/adminapi/v2/ReturnItems';
	}

	/**
	 * Make the request, unless what would be returned differs from the WooCommerce refund.
	 *
	 * @return array|WP_Error
	 */
	public function request() {
		$url  = $this->get_request_url();
		$args = $this->get_request_args();

		$mismatch = $this->validate_return_amount( json_decode( $args['body'], true ) );
		if ( is_wp_error( $mismatch ) ) {
			$this->log_response( $mismatch, $args, $url );
			return $mismatch;
		}

		$response = wp_remote_request( $url, $args );
		return $this->process_response( $response, $args, $url );
	}

	/**
	 * Compare what the returns add up to, less calculated return fees, with the WooCommerce refund amount.
	 *
	 * @param array $body The decoded request body.
	 * @return true|WP_Error
	 */
	protected function validate_return_amount( $body ) {
		$refund_order = wc_get_order( $this->arguments['refund_order_id'] );
		if ( ! $refund_order ) {
			return true;
		}

		$returned = 0.0;
		$units    = 0;
		foreach ( $body['Returns'] ?? array() as $return ) {
			foreach ( $return['OrderItems'] ?? array() as $item ) {
				$quantity  = abs( (float) ( $item['Quantity'] ?? 0 ) );
				$returned += $quantity * (float) ( $item['PricePerItemIncVat'] ?? 0 );
				$units    += (int) ceil( $quantity );
			}

			// A calculated return fee is the part of the items not refunded. A manual fee comes on top of the refund amount.
			foreach ( $return['Fees'] ?? array() as $fee ) {
				if ( 'return-fee-calculated' === ( $fee['MerchantReference'] ?? '' ) ) {
					$returned -= (float) ( $fee['PricePerItemIncVat'] ?? 0 );
				}
			}
		}

		// Unit prices are rounded to two decimals, so allow a cent per unit.
		$expected  = abs( (float) $refund_order->get_amount() );
		$tolerance = 0.01 * max( 1, $units );
		if ( abs( $returned - $expected ) <= $tolerance ) {
			return true;
		}

		$currency = $refund_order->get_currency();
		return new WP_Error(
			'qliro_one_refund_amount_mismatch',
			sprintf(
				// translators: 1: the amount the items sent to Qliro add up to, 2: the WooCommerce refund amount.
				__( 'The items to return add up to %1$s, but the refund is %2$s. The refund was not sent to Qliro. Enter the quantity for each item being refunded.', 'qliro-for-woocommerce' ),
				wc_format_decimal( $returned, 2 ) . ' ' . $currency,
				wc_format_decimal( $expected, 2 ) . ' ' . $currency
			)
		);
	}

	/**
	 * Get the body for the request.
	 *
	 * @return array
	 */
	protected function get_body() {
		$order_data             = new Qliro_One_Helper_Order();
		$request_id             = $order_data->generate_request_id();
		$order_id               = $this->arguments['order_id'];
		$order                  = wc_get_order( $order_id );
		$refund_order_id        = $this->arguments['refund_order_id'];
		$items                  = $this->arguments['items'];
		$return_fee             = $this->arguments['return_fee'];
		$this->qliro_order_id   = $order->get_meta( '_qliro_one_order_id' );
		$capture_transaction_id = ! empty( $this->arguments['capture_id'] ) ? $this->arguments['capture_id'] : $order->get_meta( '_qliro_order_captured' );
		$calc_return_fee        = wc_string_to_bool( $this->settings['calculate_return_fee'] ?? 'no' );

		$order_items = ! empty( $items ) ? $order_data->get_return_items_from_items( $items, $refund_order_id ) : $order_data->get_return_items( $refund_order_id );
		$return_fees = apply_filters( 'qliro_one_return_fees', $order_data->get_return_fees( $return_fee, $order_items, $order, $calc_return_fee ), $order_id, $refund_order_id, $order_items );
		add_filter( 'qliro_applied_return_fees', fn( $fees ) => array_merge( $fees, $return_fees ), 10, 1 );

		$returns = Qliro_Order_Utility::maybe_convert_to_split_transactions( $order_items, $order, array( Qliro_Order_Utility::TRANSACTION_TYPE_CAPTURE ) );
		// If we failed to convert the order items to returns, use the old logic to send the returns in a single return.
		if ( empty( $returns ) ) {
			$order_items = ! empty( $items ) ? $order_data->get_return_items_from_items( $items, $refund_order_id ) : $order_data->get_return_items( $refund_order_id );
			$returns = array(
				array(
					'PaymentTransactionId' => $capture_transaction_id,
					'OrderItems'           => $order_items,
					'Fees'                 => $return_fees,
				),
			);
		} else {
			// If we have split returns, we need to add the fees to the first return only.
			if ( ! empty( $return_fees ) ) {
				$returns[0]['Fees'] = $return_fees;
			}
		}

		return array(
			'RequestId'      => $request_id,
			'MerchantApiKey' => $this->get_qliro_key(),
			'OrderId'        => $this->qliro_order_id,
			'Currency'       => $order->get_currency(),
			'Returns'        => $returns,
		);
	}
}
