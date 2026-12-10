<?php
/**
 * Order management class file.
 *
 * @package Qliro_One_For_WooCommerce/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Order management class.
 */
class Qliro_One_Order_Management {

	public const CAPTURE_RETRY_HOOK  = 'qliro_retry_capture';
	public const CAPTURE_RETRY_GROUP = 'qliro_order_management';
	public const CAPTURE_RETRY_DELAY = 30;
	public const CAPTURE_MAX_RETRIES = 5;

	/**
	 * The plugin settings.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * Class constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'order_status_changed' ), 10, 4 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_shipping_metadata' ) );

		add_action( 'woocommerce_admin_order_items_after_shipping', array( $this, 'add_return_fee_order_lines_html' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_order_refund_item_name', array( $this, 'show_return_fee_info' ) );
		add_action( 'woocommerce_admin_order_totals_after_refunded', array( $this, 'add_return_fee_to_order_totals_summary' ) );
		add_filter( 'woocommerce_order_refund_get_reason', array( $this, 'add_return_fee_info_to_refund_reason' ), 10, 2 );

		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'maybe_sync_order' ), 9999 );
		add_action( self::CAPTURE_RETRY_HOOK, array( $this, 'retry_capture' ), 10, 2 );

		// Register the action to set the transaction meta data when reading the Qliro order from the admin endpoint.
		add_action( 'qliro_admin_order_received', Qliro_Order_Utility::class . '::maybe_update_transaction_meta', 10, 2 );

		$this->settings = get_option( 'woocommerce_qliro_one_settings' );
	}

	/**
	 * Maybe triggers capture or cancel order requests on order status changes.
	 *
	 * @param int      $order_id The WooCommerce Order ID.
	 * @param string   $status_from The status the order was originally.
	 * @param string   $status_to The status the order is changing to.
	 * @param WC_Order $order The WooCommerce order.
	 * @return void
	 */
	public function order_status_changed( $order_id, $status_from, $status_to, $order ) {
		// If this order wasn't created using Qliro payment method, bail.
		if ( 'qliro_one' !== $order->get_payment_method() ) {
			return;
		}

		// Check if the order has been paid.
		if ( null === $order->get_date_paid() ) {
			return;
		}

		// Skip the order is order sync is not enabled for it.
		if ( ! self::is_order_sync_enabled( $order ) ) {
			return;
		}

		$cancel_status  = str_replace( 'wc-', '', $this->settings['cancel_status'] );
		$capture_status = str_replace( 'wc-', '', $this->settings['capture_status'] );

		if ( $cancel_status === $status_to ) {
			$this->cancel_qliro_one_order( $order_id, $order );
		}

		if ( $capture_status === $status_to ) {
			$this->capture_qliro_one_order( $order_id, $order );
		}
	}

	/**
	 * Captures a Qliro order.
	 *
	 * @param int      $order_id The WooCommerce order ID.
	 * @param WC_Order $order The WooCommerce order.
	 * @param int      $attempt The number of retries already made for this capture.
	 */
	public function capture_qliro_one_order( $order_id, $order, $attempt = 0 ) {
		if ( qliro_is_fully_captured( $order ) ) {
			return;
		}

		// Read the Qliro order first to ensure we have the latest transaction data before proceeding.
		$qliro_order_id = $order->get_meta( '_qliro_one_order_id' );
		$qliro_order    = QLIRO_WC()->api->get_qliro_one_admin_order( $qliro_order_id, $order );

		// Qliro rejects the capture while another transaction is in process, e.g. the new preauthorization created when the merchant reference is updated.
		if ( ! is_wp_error( $qliro_order ) && Qliro_Order_Utility::has_transaction_in_process( $qliro_order ) && $this->maybe_schedule_capture_retry( $order, $attempt ) ) {
			return;
		}

		$items = qliro_is_partially_captured( $order ) ? qliro_get_remaining_items_to_capture( $order ) : '';

		$response = QLIRO_WC()->api->capture_qliro_one_order( $order_id, $items );
		if ( is_wp_error( $response ) ) {
			$prefix        = 'Evaluation, ';
			$error_message = trim( str_replace( $prefix, '', $response->get_error_message() ) );

			// The Qliro error code.
			$system_code = $response->get_error_data()['ErrorCode'] ?? null;
			if ( 'NO_ITEMS_LEFT_IN_RESERVATION' === $system_code ) {
				$order->add_order_note( __( 'The order has already been captured.', 'qliro-for-woocommerce' ) );
				$order->update_meta_data( '_qliro_order_captured', Qliro_Order_Utility::get_last_capture_transaction_id( $order ) ?? $order->get_meta( '_qliro_payment_transaction_id' ) );
			} elseif ( 'OPERATION_NOT_SUPPORTED' === $system_code && $this->maybe_schedule_capture_retry( $order, $attempt ) ) {
				// Qliro asks us to retry shortly, so the order is not set to On hold yet.
				return;
			} else {
				// translators: %s is the error message from Qliro.
				$order->update_status( 'on-hold', sprintf( __( 'The order failed to be captured with Qliro: %s.', 'qliro-for-woocommerce' ), $error_message ) );
			}

			$order->save();
			return;
		}

		$payment_transaction_id = $response['PaymentTransactions'][0]['PaymentTransactionId'];

		// Save the captured data to the order.
		if ( empty( $items ) ) {
			// Full order capture - save captured data to the order.
			$order->update_meta_data( '_qliro_order_captured', $payment_transaction_id );
		} else {
			// Partial capture.
			foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $order_item ) {
				if ( isset( $items[ $order_item->get_id() ] ) ) {
					// Save captured data to the order line.
					$captured_history = ! empty( $order_item->get_meta( '_qliro_captured_data' ) ) ? $order_item->get_meta( '_qliro_captured_data' ) . ',' : '';
					$order_item->update_meta_data( '_qliro_captured_data', $captured_history . $payment_transaction_id . ':' . intval( $items[ $order_item->get_id() ] ) );
					$order_item->save();
				}
			}
		}

		// translators: %s is transaction ID.
		$order_note = sprintf( __( 'The order has been requested to be captured with Qliro and is in process. Payment transaction id: %s ', 'qliro-for-woocommerce' ), $payment_transaction_id );
		if ( 'none' !== $this->settings['capture_pending_status'] && qliro_is_fully_captured( $order ) ) {
			$order->update_status( $this->settings['capture_pending_status'], $order_note );
		} else {
			$order->add_order_note( $order_note );
		}
		$order->save();
	}

	/**
	 * Schedule a new capture attempt, unless the retries are used up.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param int      $attempt The number of retries already made for this capture.
	 *
	 * @return bool True if a retry was scheduled or is already pending.
	 */
	private function maybe_schedule_capture_retry( $order, $attempt ) {
		$attempt = absint( $attempt );
		if ( $attempt >= self::CAPTURE_MAX_RETRIES ) {
			return false;
		}

		// A new capture trigger must not start a second retry chain for the same order.
		if ( $this->has_pending_capture_retry( $order->get_id() ) ) {
			Qliro_One_Logger::log( "A capture retry is already pending for WooCommerce order {$order->get_id()}." );
			return true;
		}

		$next_attempt = $attempt + 1;
		$action_id    = as_schedule_single_action( time() + self::CAPTURE_RETRY_DELAY, self::CAPTURE_RETRY_HOOK, array( $order->get_id(), $next_attempt ), self::CAPTURE_RETRY_GROUP, true );

		// Without a scheduled retry nothing would capture the order later, so let the caller set it to On hold instead.
		if ( empty( $action_id ) ) {
			Qliro_One_Logger::log( "Failed to schedule capture retry {$next_attempt} for WooCommerce order {$order->get_id()}." );
			return false;
		}

		Qliro_One_Logger::log( "Qliro is processing another transaction for WooCommerce order {$order->get_id()}. Capture retry {$next_attempt} of " . self::CAPTURE_MAX_RETRIES . ' scheduled.' );
		$order->add_order_note(
			sprintf(
				// translators: %1$d is the number of seconds until the retry, %2$d is the retry number, %3$d is the maximum number of retries.
				__( 'Qliro is still processing a payment transaction for this order. The capture will be retried in %1$d seconds (retry %2$d of %3$d).', 'qliro-for-woocommerce' ),
				self::CAPTURE_RETRY_DELAY,
				$next_attempt,
				self::CAPTURE_MAX_RETRIES
			)
		);
		$order->save();

		return true;
	}

	/**
	 * Check whether a capture retry is already waiting to run for the order.
	 *
	 * @param int $order_id The WooCommerce order ID.
	 *
	 * @return bool
	 */
	private function has_pending_capture_retry( $order_id ) {
		for ( $retry = 1; $retry <= self::CAPTURE_MAX_RETRIES; $retry++ ) {
			$pending = as_get_scheduled_actions(
				array(
					'hook'     => self::CAPTURE_RETRY_HOOK,
					'group'    => self::CAPTURE_RETRY_GROUP,
					'args'     => array( $order_id, $retry ),
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);

			if ( ! empty( $pending ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Retry a capture that Qliro could not process earlier. Runs from Action Scheduler.
	 *
	 * @param int $order_id The WooCommerce order ID.
	 * @param int $attempt The number of retries made, including this one.
	 */
	public function retry_capture( $order_id, $attempt ) {
		$order = wc_get_order( $order_id );
		if ( empty( $order ) || 'qliro_one' !== $order->get_payment_method() || ! self::is_order_sync_enabled( $order ) ) {
			return;
		}

		// Like a regular capture, only capture while the order still has the capture status. It may have been moved, e.g. cancelled, while the retry was waiting.
		$capture_status = str_replace( 'wc-', '', $this->settings['capture_status'] );
		$cancel_status  = str_replace( 'wc-', '', $this->settings['cancel_status'] );
		$is_cancelled   = $order->has_status( array( 'cancelled', 'refunded', 'failed', $cancel_status ) ) || $order->get_meta( '_qliro_order_canceled' );
		if ( ! $order->has_status( $capture_status ) || $is_cancelled ) {
			Qliro_One_Logger::log( "Skipping capture retry for WooCommerce order {$order_id}, the order has status {$order->get_status()}." );
			return;
		}

		$this->capture_qliro_one_order( $order_id, $order, $attempt );
	}

	/**
	 * Cancels a Qliro order.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order The WooCommerce order.
	 */
	public function cancel_qliro_one_order( $order_id, $order ) {
		if ( $order->get_meta( '_qliro_order_canceled' ) ) {
			return;
		}

		if ( $order->get_meta( '_qliro_order_refunded' ) ) {
			return;
		}

		// Set a metadata to indicate that a cancellation is pending. This is used to prevent processing Reversal callbacks that are not related to cancellations.
		$order->update_meta_data( '_qliro_order_pending_cancellation', true );

		// Read the Qliro order first to ensure we have the latest transaction data before proceeding.
		$qliro_order_id = $order->get_meta( '_qliro_one_order_id' );
		QLIRO_WC()->api->get_qliro_one_admin_order( $qliro_order_id, $order );

		$response = QLIRO_WC()->api->cancel_qliro_one_order( $order_id );
		if ( is_wp_error( $response ) ) {
			$prefix        = 'Evaluation, ';
			$error_message = trim( str_replace( $prefix, '', $response->get_error_message() ) );

			// translators: %s is the error message from Qliro.
			$order->update_status( 'on-hold', sprintf( __( 'The order failed to be cancelled with Qliro: %s.', 'qliro-for-woocommerce' ), $error_message ) );
			$order->save();
			return;
		}

		$payment_transaction_id = $response['PaymentTransactions'][0]['PaymentTransactionId'];
		$order->update_meta_data( '_qliro_order_canceled', true );
		$order_note = __( 'The order has been requested to be cancelled with Qliro and is in process. Payment transaction id: ', 'qliro-for-woocommerce' ) . $payment_transaction_id;
		if ( 'none' !== $this->settings['cancel_pending_status'] ) {
			$order->update_status( $this->settings['cancel_pending_status'], $order_note );
		} else {
			$order->add_order_note( $order_note );
		}
		$order->save();
	}

	/**
	 * Process legacy refund for orders without payment transactions meta.
	 *
	 * @param WC_Order        $order The WooCommerce order being refunded.
	 * @param WC_Order_Refund $refund_order The refund order.
	 * @param float           $amount The refund amount.
	 * @param array           $return_fees The return fee data.
	 * @return bool|WP_Error
	 */
	private function process_legacy_refund( $order, $refund_order, $amount, $return_fees ) {
		if ( $order->get_meta( '_qliro_order_captured' ) ) {
			return $this->create_refund( $order, $amount, $refund_order->get_id(), '', array(), $return_fees );
		}

		// If the order has been partially captured, we need to get the capture id from the order item meta.
		foreach ( $refund_order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $order_item ) {
			$refunded_items[ $order_item->get_meta( '_refunded_item_id' ) ] = $order_item->get_quantity();
		}

		// Prepare the items to refund.
		$prepped_items = $this->get_formatted_items_to_refund( $refunded_items, $order );

		// If the prepped items array is empty, return false.
		if ( empty( $prepped_items ) ) {
			// translators: %s is the error message from Qliro.
			$order->add_order_note( sprintf( __( 'Failed to refund the order with Qliro: %s', 'qliro-for-woocommerce' ), __( 'No captured data found for the order items.', 'qliro-for-woocommerce' ) ) );
			return false;
		}

		// Structure the prepped items array so that each capture id has its own array of items.
		$prepped_items = array_reduce(
			$prepped_items,
			function ( $carry, $item ) {
				$carry[ $item['capture_id'] ][] = array(
					'item_id'  => $item['item_id'],
					'quantity' => $item['quantity'],
				);
				return $carry;
			},
			array()
		);

		// Do not allow refunds with more than one capture id.
		if ( count( $prepped_items ) > 1 ) {
			// translators: %s is the error message from Qliro.
			$order->add_order_note( sprintf( __( 'Failed to refund the order with Qliro: %s', 'qliro-for-woocommerce' ), __( 'Multiple capture IDs found for the order items.', 'qliro-for-woocommerce' ) ) );
			return new WP_Error( 'qliro_one_refund_issue', __( 'Failed to refund the order with Qliro. Multiple capture IDs can not be used in one refund request.', 'qliro-for-woocommerce' ) );
		}

		// Create one or more refunds based on the prepped items array.
		foreach ( $prepped_items as $capture_id => $items ) {
			$response = $this->create_refund( $order, $amount, $refund_order->get_id(), $capture_id, $items );
			// If the response is an error, continue to the next capture id.
			if ( is_wp_error( $response ) ) {
				continue;
			}
			$this->save_refunded_data_to_order_lines( $order, $capture_id, $items );
		}

		return $response;
	}

	/**
	 * Request for refunding a Qliro Order.
	 *
	 * @param int   $order_id The WooCommerce order ID.
	 * @param float $amount The refund amount.
	 * @param array $return_fees The return fee data.
	 *
	 * @return bool|WP_Error
	 */
	public function refund( $order_id, $amount, $return_fees = array() ) {
		$order = wc_get_order( $order_id );

		// Skip the order is order management is not enabled for it, and return an error.
		if ( ! self::is_order_sync_enabled( $order ) ) {
			return new WP_Error( 'qliro_one_order_sync_disabled', __( 'The order management with Qliro is disabled for this order, either enable it and try again or use the manual refund option.', 'qliro-for-woocommerce' ) );
		}

		$refund_order_id = $order->get_refunds()[0]->get_id();
		$refund_order    = wc_get_order( $refund_order_id );

		// Qliro returns whole items, so an amount entered without a quantity would be dropped from the return.
		$items_without_quantity = self::get_refund_items_without_quantity( $refund_order );
		if ( ! empty( $items_without_quantity ) ) {
			$message = sprintf(
				// translators: %s is a comma separated list of product names.
				__( 'A refund amount was entered without a quantity for: %s. Qliro refunds whole items, so enter the quantity being returned. To refund less than the item price, charge the difference as a return fee.', 'qliro-for-woocommerce' ),
				implode( ', ', $items_without_quantity )
			);
			// translators: %s is the reason the refund was stopped.
			$order->add_order_note( sprintf( __( 'Failed to refund the order with Qliro: %s', 'qliro-for-woocommerce' ), $message ) );
			return new WP_Error( 'qliro_one_refund_missing_quantity', $message );
		}

		// Read the Qliro order first to ensure we have the latest transaction data before proceeding.
		$qliro_order_id = $order->get_meta( '_qliro_one_order_id' );
		QLIRO_WC()->api->get_qliro_one_admin_order( $qliro_order_id, $order );

		// If we have the metadata '_qliro_payment_transactions' stored, we can just create a refund normally. Otherwise we will need to use the legacy version.
		if ( empty( $order->get_meta( '_qliro_payment_transactions' ) ) ) {
			$did_refund = $this->process_legacy_refund( $order, $refund_order, $amount, $return_fees );
		} else {
			$did_refund = $this->create_refund( $order, $amount, $refund_order_id, '', array(), $return_fees );
		}

		if ( true === $did_refund ) {
			$order->update_meta_data( '_qliro_order_refunded', true );
			$order->save_meta_data();
		}

		return $did_refund;
	}

	/**
	 * Get the names of the refunded products that have an amount but no quantity.
	 *
	 * @param WC_Order_Refund $refund_order The refund order.
	 * @return string[]
	 */
	public static function get_refund_items_without_quantity( $refund_order ) {
		$names = array();

		/**
		 * The refunded product lines.
		 *
		 * @var WC_Order_Item_Product $refund_item
		 */
		foreach ( $refund_order->get_items( 'line_item' ) as $refund_item ) {
			$amount = abs( (float) $refund_item->get_total() + (float) $refund_item->get_total_tax() );
			if ( 0 === absint( $refund_item->get_quantity() ) && $amount > 0 ) {
				$names[] = $refund_item->get_name();
			}
		}

		return $names;
	}

	/**
	 * Get the items to refund.
	 *
	 * @param array    $refunded_items The refunded items.
	 * @param WC_Order $order The WooCommerce order.
	 * @return array
	 */
	public function get_formatted_items_to_refund( $refunded_items, $order ) {
		$prepped_items = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $order_item ) {

			if ( isset( $refunded_items[ $order_item->get_id() ] ) ) {
				$captured_data                = explode( ',', $order_item->get_meta( '_qliro_captured_data' ) );
				$qliro_previous_refunded_data = explode( ',', $order_item->get_meta( '_qliro_refunded_data' ) );

				// Loop through the captured data to assign correct refund quantity to each capture_id.
				foreach ( $captured_data as $key => $capture ) {
					$capture = explode( ':', $capture );

					// Check if the capture id is in the Qliro previous refunded data. If so, skip the capture id.
					foreach ( $qliro_previous_refunded_data as $qliro_previous_refunded ) {
						$qliro_previous_refunded = explode( ':', $qliro_previous_refunded );
						if ( $capture[0] === $qliro_previous_refunded[0] ) {
							continue 2;
						}
					}

					// If the captured quantity is greater than or equal to the refunded quantity, add it to the prepped items array.
					if ( $capture[1] >= abs( $refunded_items[ $order_item->get_id() ] ) ) {
						$prepped_items[] = array(
							'item_id'    => $order_item->get_id(),
							'quantity'   => abs( $refunded_items[ $order_item->get_id() ] ),
							'capture_id' => $capture[0],
						);
						break;
					} else {
						// If the captured quantity is less than the refunded quantity, add it to the prepped items array and subtract the captured quantity from the refunded quantity.
						$prepped_items[]                          = array(
							'item_id'    => $order_item->get_id(),
							'quantity'   => $capture[1],
							'capture_id' => $capture[0],
						);
						$refunded_items[ $order_item->get_id() ] -= $capture[1];
					}
				}
			}
		}

		return $prepped_items;
	}

	/**
	 * Save refunded data to the order lines.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param string   $capture_id The capture ID.
	 * @param array    $items The refunded items.
	 */
	public function save_refunded_data_to_order_lines( $order, $capture_id, $items ) {

		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $order_item ) {

			// If the order item is in the refunded items (multidimensional) array, save the refunded data to the order line.
			foreach ( $items as $item ) {
				if ( isset( $item['item_id'] ) ) {
					if ( strval( $order_item->get_id() ) === strval( $item['item_id'] ) ) {
						// Save refunded data to the order line.
						$refunded_history = ! empty( $order_item->get_meta( '_qliro_refunded_data' ) ) ? $order_item->get_meta( '_qliro_refunded_data' ) . ',' : '';
						$order_item->update_meta_data( '_qliro_refunded_data', $refunded_history . $capture_id . ':' . intval( $item['quantity'] ) );
						$order->save();
					}
				}
			}
		}
	}

	/**
	 * Create the refund.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param float    $amount The refund amount.
	 * @param int      $refund_order_id The refund order ID.
	 * @param string   $capture_id The capture ID.
	 * @param array    $items The items to refund.
	 * @param array    $return_fees The return fee data.
	 *
	 * @return bool|WP_Error
	 */
	public function create_refund( $order, $amount, $refund_order_id, $capture_id = '', $items = '', $return_fees = array() ) {
		$response = QLIRO_WC()->api->refund_qliro_one_order( $order->get_id(), $refund_order_id, $capture_id, $items, $return_fees );

		if ( is_wp_error( $response ) ) {
			// Regex matches any string that starts with "Evaluation," or "Message:" and ends with "Evaluation," or "Property: " or end of string.
			preg_match_all( '/(?:Evaluation,\s*|Message:\s*)(.*?)(?=(Evaluation,|Property: |$))/s', $response->get_error_message(), $matches );

			// translators: %s is the error message from Qliro (if any).
			$note = sprintf( __( 'Failed to refund the order with Qliro%s', 'qliro-for-woocommerce' ), ': ' . ( ! empty( $matches[1] ) ? trim( implode( ' ', $matches[1] ) ) : $response->get_error_message() ) );
			$order->add_order_note( $note );
			$response->errors[ $response->get_error_code() ] = array( $note );
			return $response;
		}

		$applied_return_fees = apply_filters( 'qliro_applied_return_fees', array() );
		$currency            = array( 'currency' => $order->get_currency() );

		if ( ! empty( $applied_return_fees ) ) {
			$manual_fees     = 0;
			$calculated_fees = 0;
			foreach ( $applied_return_fees as $return_fee ) {
				if ( 'return-fee-calculated' === ( $return_fee['MerchantReference'] ?? '' ) ) {
					$calculated_fees += floatval( $return_fee['PricePerItemIncVat'] ?? 0 );
				} else {
					$manual_fees += floatval( $return_fee['PricePerItemIncVat'] ?? 0 );
				}
			}

			// Manual fees are not included in the refund amount, while calculated fees already are.
			$gross_amount = $amount + $calculated_fees;
			$net_amount   = $amount - $manual_fees;

			$formatted_text = sprintf(
				// translators: 1: the total refund amount, 2: the return fee amount, 3: the amount paid back to the customer.
				__( 'Processing a refund of %1$s with Qliro. Return fee %2$s deducted, %3$s paid back to the customer.', 'qliro-for-woocommerce' ),
				wc_price( $gross_amount, $currency ),
				wc_price( $manual_fees + $calculated_fees, $currency ),
				wc_price( $net_amount, $currency )
			);
		} else {
			// translators: %1$s: the refund amount.
			$formatted_text = sprintf( __( 'Processing a refund of %1$s with Qliro', 'qliro-for-woocommerce' ), wc_price( $amount, $currency ) );
		}

		$order->add_order_note( $formatted_text );

		$refund_order = wc_get_order( $refund_order_id );
		if ( $refund_order && ! empty( $applied_return_fees ) ) {
			// Add the return fees as meta data to the refund order. The return fees are added to the filter when the request is made.
			$refund_order->update_meta_data( '_qliro_return_fees', $applied_return_fees );
			$refund_order->save();
		}
		return true;
	}

	/**
	 * Check if the order has order sync enabled on it or not.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	public static function is_order_sync_enabled( $order ) {
		$sync_enabled = $order->get_meta( '_qliro_order_sync_enabled' );

		// Return true if the value is not set to no, since empty metadata is considered as enabled and will be returned as an empty string.
		return 'no' !== $sync_enabled;
	}

	/**
	 * Register shipping metadata as hidden.
	 *
	 * @param array $hidden_order_itemmeta The hidden order item metadata.
	 *
	 * @return array
	 */
	public function hide_shipping_metadata( $hidden_order_itemmeta ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['debug'] ) ) {
			return $hidden_order_itemmeta;
		}

		$hidden_order_itemmeta[] = 'qliro_shipping_method';
		$hidden_order_itemmeta[] = 'qliro_shipping_option';

		return $hidden_order_itemmeta;
	}

	/**
	 * Add the return fee order line.
	 *
	 * @param int $order_id The WooCommerce order.
	 *
	 * @return void
	 */
	public function add_return_fee_order_lines_html( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( 'qliro_one' !== $order->get_payment_method() ) {
			return;
		}

		if ( ! qliro_is_fully_captured( $order ) ) {
			return;
		}

		?>
		</tbody>
		<tbody id="qliro_return_fee" data-qliro-hide="yes" style="display: none;">
			<tr class="qliro-return-fee" data-order_item_id="qliro_return_fee">
				<td class="thumb"><div></div></td>
				<td class="name" >
					<div class="view">
						<?php esc_html_e( 'Qliro return fee', 'qliro-for-woocommerce' ); ?>
					</div>
				</td>
				<td class="item_cost" width="1%">&nbsp;</td>
				<td class="quantity" width="1%">&nbsp;</td>
				<td class="line_cost" width="1%">
					<div class="refund" style="display: none;">
						<input type="text" name="qliro_return_fee_amount" placeholder="0" class="refund_line_total wc_input_price" />
					</div>
				</td>
				<?php foreach ( $order->get_taxes() as $tax ) : ?>
					<?php if ( empty( $tax->get_rate_percent() ) ) : ?>
						<td class="line_tax" width="1%">&nbsp;</td>
					<?php else : ?>
						<td class="line_tax" width="1%">
							<div class="refund" style="display: none;">
								<input
									type="text"
									name="qliro_return_fee_tax_amount[<?php echo esc_attr( $tax->get_rate_id() ); ?>]"
									placeholder="0"
									class="refund_line_tax wc_input_price"
									data-tax_id="<?php echo esc_attr( $tax->get_rate_id() ); ?>"
								/>
							</div>
						</td>
						<?php break; ?>
				<?php endif; ?>
			<?php endforeach; ?>
				<td class="wc-order-edit-line-item">&nbsp;</td>
			</tr>
		<?php
	}

	/**
	 * Show a breakdown of how the return fee affects the refund under the refund line in the order admin.
	 *
	 * @param WC_Order_Refund $refund_order The refund order.
	 */
	public function show_return_fee_info( $refund_order ) {
		$fee_totals = self::get_return_fee_totals_for_refund( $refund_order );
		$fee_total  = $fee_totals['manual'] + $fee_totals['calculated'];

		// If the total is 0, just return.
		if ( $fee_total <= 0 ) {
			return;
		}

		$currency = array( 'currency' => $refund_order->get_currency() );
		// The refund total is negative. Manual fees are not included in the refund total, while calculated fees already are.
		$refund_value         = $refund_order->get_total() - $fee_totals['calculated'];
		$refunded_to_customer = $refund_order->get_total() + $fee_totals['manual'];
		?>
		<span class="qliro-return-fee-info display_meta" style="display: block; margin-top: 10px; color: #888; font-size: .92em!important;">
			<span style="font-weight: bold;"><?php esc_html_e( 'Refund value: ', 'qliro-for-woocommerce' ); ?></span>
			<?php echo wp_kses_post( wc_price( $refund_value, $currency ) ); ?><br>
			<span style="font-weight: bold;"><?php esc_html_e( 'Return fee: ', 'qliro-for-woocommerce' ); ?></span>
			<?php echo wp_kses_post( wc_price( $fee_total, $currency ) ); ?><br>
			<span style="font-weight: bold;"><?php esc_html_e( 'Refunded to customer: ', 'qliro-for-woocommerce' ); ?></span>
			<?php echo wp_kses_post( wc_price( $refunded_to_customer, $currency ) ); ?>
		</span>
		<?php
	}

	/**
	 * Show the total return fee for the order in the order totals summary, after the refunded row.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return void
	 */
	public function add_return_fee_to_order_totals_summary( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || 'qliro_one' !== $order->get_payment_method() ) {
			return;
		}

		$fee_total = self::get_return_fee_total_for_order( $order );
		if ( $fee_total <= 0 ) {
			return;
		}
		?>
		<tr>
			<td class="label"><?php esc_html_e( 'Return fee', 'qliro-for-woocommerce' ); ?>:</td>
			<td width="1%"></td>
			<td class="total"><?php echo wp_kses_post( wc_price( $fee_total, array( 'currency' => $order->get_currency() ) ) ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Add information about the deducted return fee to the refund reason shown to the customer.
	 *
	 * The reason is only modified while it is being rendered on the customer account page or in an
	 * email to the customer, and is never persisted to the refund.
	 *
	 * @param string          $reason The refund reason.
	 * @param WC_Order_Refund $refund The refund order.
	 * @return string
	 */
	public function add_return_fee_info_to_refund_reason( $reason, $refund ) {
		if ( ! $this->should_return_fee_info_be_shown() ) {
			return $reason;
		}

		$order = wc_get_order( $refund->get_parent_id() );
		if ( ! $order || 'qliro_one' !== $order->get_payment_method() ) {
			return $reason;
		}

		$fee_totals = self::get_return_fee_totals_for_refund( $refund );
		$fee_total  = $fee_totals['manual'] + $fee_totals['calculated'];
		if ( $fee_total <= 0 ) {
			return $reason;
		}

		$currency = array( 'currency' => $refund->get_currency() );
		// Manual fees are not included in the refund total, so the amount paid back to the customer is the total minus the manual fees.
		$refunded_to_customer = abs( $refund->get_total() + $fee_totals['manual'] );

		$return_fee_info = sprintf(
			// translators: 1: the return fee amount, 2: the amount paid back to the customer.
			__( 'Return fee %1$s deducted, %2$s paid back to you.', 'qliro-for-woocommerce' ),
			wc_price( $fee_total, $currency ),
			wc_price( $refunded_to_customer, $currency )
		);

		// The space keeps the two apart in plain text emails, where the line break is stripped.
		return empty( $reason ) ? $return_fee_info : $return_fee_info . ' <br>' . $reason;
	}

	/**
	 * Whether the return fee information should be added to the refund reason.
	 *
	 * Only when rendering the customer account page or an email to the customer, so the modified
	 * reason is never displayed in the admin or saved with the refund.
	 *
	 * @return bool
	 */
	private function should_return_fee_info_be_shown() {
		if ( is_account_page() ) {
			return true;
		}

		if ( did_action( 'woocommerce_email_order_details' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Get the return fee totals for a refund, split by how the fee was added.
	 *
	 * Manual fees are entered in the return fee row and are not included in the refund total,
	 * while calculated fees are the difference between the original and the refunded order line
	 * amounts and are therefore already part of the refund total.
	 *
	 * @param WC_Order_Refund $refund_order The refund order.
	 * @return array The return fee totals including VAT, keyed by 'manual' and 'calculated'.
	 */
	public static function get_return_fee_totals_for_refund( $refund_order ) {
		$fee_totals = array(
			'manual'     => 0,
			'calculated' => 0,
		);

		$return_fees = $refund_order->get_meta( '_qliro_return_fees' );
		if ( empty( $return_fees ) ) {
			return $fee_totals;
		}

		foreach ( $return_fees as $return_fee ) {
			$type = 'return-fee-calculated' === ( $return_fee['MerchantReference'] ?? '' ) ? 'calculated' : 'manual';

			$fee_totals[ $type ] += floatval( $return_fee['PricePerItemIncVat'] ?? 0 );
		}

		return $fee_totals;
	}

	/**
	 * Get the total return fee including VAT for all refunds on an order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return float
	 */
	public static function get_return_fee_total_for_order( $order ) {
		$total = 0;

		foreach ( $order->get_refunds() as $refund_order ) {
			$fee_totals = self::get_return_fee_totals_for_refund( $refund_order );
			$total     += $fee_totals['manual'] + $fee_totals['calculated'];
		}

		return $total;
	}

	/**
	 * Get the return fee from the posted data.
	 *
	 * @return array
	 */
	public static function get_return_fee_from_post() {
		$return_fee = array(
			'amount'      => 0,
			'tax_amount'  => 0,
			'tax_rate_id' => 0,
		);

		$line_item_totals_json     = filter_input( INPUT_POST, 'line_item_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$line_item_tax_totals_json = filter_input( INPUT_POST, 'line_item_tax_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$line_item_totals     = json_decode( htmlspecialchars_decode( $line_item_totals_json ), true ) ?? array();
		$line_item_tax_totals = json_decode( htmlspecialchars_decode( $line_item_tax_totals_json ), true ) ?? array();

		foreach ( $line_item_totals as $key => $total ) {
			if ( 'qliro_return_fee' === $key ) {
				$return_fee['amount'] = str_replace( ',', '.', $total );
			}
		}

		foreach ( $line_item_tax_totals as $key => $tax_line ) {
			if ( 'qliro_return_fee' === $key ) {
				// Get the rate id from the tax by the first key in the line.
				$tax_rate_id               = array_keys( $tax_line )[0];
				$return_fee['tax_rate_id'] = $tax_rate_id;
				$return_fee['tax_amount']  = str_replace( ',', '.', $tax_line[ $tax_rate_id ] );
			}
		}

		return $return_fee;
	}

	/**
	 * Maybe sync the order with Qliro when the order is updated.
	 *
	 * @param int $order_id The WooCommerce Order ID.
	 */
	public function maybe_sync_order( $order_id ) {

		// If the order automatic sync on update is not enabled, bail.
		if ( ! apply_filters( 'qliro_sync_order_on_update', false, $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$order_sync = $order->get_meta( '_qliro_order_sync_enabled' );
		// If the order sync is disabled for this order, bail.
		if ( 'no' === $order_sync ) {
			return;
		}

		$is_captured  = qliro_is_fully_captured( $order ) || qliro_is_partially_captured( $order );
		$is_cancelled = $order->get_meta( '_qliro_order_cancelled' );
		// If the order is captured or cancelled, bail.
		if ( $is_captured || $is_cancelled ) {
			return;
		}

		self::sync_order_with_qliro( $order_id, $order->get_meta( '_qliro_one_order_id' ) );
	}

	/**
	 * Sync the order with Qliro.
	 *
	 * @param int    $order_id The WooCommerce Order ID.
	 * @param string $qliro_order_id The Qliro Order ID.
	 */
	public static function sync_order_with_qliro( $order_id, $qliro_order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || 'qliro_one' !== $order->get_payment_method() ) {
			return;
		}

		$response = QLIRO_WC()->api->om_update_qliro_one_order( $qliro_order_id, $order_id );

		if ( is_wp_error( $response ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'Failed to sync order with Qliro. Error: %s', 'qliro-for-woocommerce' ),
					$response->get_error_message()
				)
			);
			return;
		}

		// Get the new payment transaction id from the response, and update the order meta with it.
		$transaction_id = $response['PaymentTransactions'][0]['PaymentTransactionId'] ?? '';
		$order->update_meta_data( '_qliro_payment_transaction_id', $transaction_id );
		$order->save();

		$order->add_order_note(
			// translators: %s: new transaction id from Qliro.
			sprintf( __( 'Order synced with Qliro. Transaction ID: %s', 'qliro-for-woocommerce' ), $transaction_id )
		);
	}
}
