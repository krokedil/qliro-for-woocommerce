<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * Creating the Qliro order the checkout iframe renders from, and `process_payment()`
 * handing the placed WooCommerce order over to it.
 *
 * @covers \Qliro_One_Request_Create_Order
 * @covers \Qliro_One_Gateway::process_payment
 * @covers \Qliro_One_Merchant_URLS
 */
class CheckoutTest extends IntegrationTestCase {

	private const PAYMENT_LINK = 'https://pago.qit.nu/checkout?orderId=' . self::QLIRO_ORDER_ID;

	private const EARLIER_QLIRO_ORDER_ID = '7777777';

	private const EARLIER_PAYMENT_LINK = 'https://pago.qit.nu/checkout?orderId=7777777';

	protected ?string $storeProfile = 'se';

	/** @dataProvider provide_carts */
	public function test_the_create_body_matches_the_snapshot( string $snapshot, callable $arrange ): void {
		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
		$arrange( $this );
		$this->willCreateOrder();

		QLIRO_WC()->api->create_qliro_one_order();

		$request = $this->gatewayRequestTo( 'merchantapi/orders' );
		$this->assertRequestMatchesSnapshot(
			$request,
			$snapshot,
			[
				'<merchant-reference>' => WC()->session->get( 'qliro_one_merchant_reference' ),
				'<confirmation-id>'    => WC()->session->get( 'qliro_order_confirmation_id' ),
				// The zone's instance id comes from an autoincrement the rollback does not reset.
				'<shipping-rate>'      => WC()->session->get( 'chosen_shipping_methods' )[0] ?? '',
			] + $this->callbackTokensIn( $request )
		);
	}

	/** @return array<string, array{0: string, 1: callable}> */
	public function provide_carts(): array {
		return [
			'one taxed product'   => [
				'create-se-b2c',
				static function ( self $test ): void {
					$test->haveCartWith( [ [ $test->haveSnapshotProduct(), 2 ] ] );
				},
			],
			'with a cart fee'     => [
				'create-cart-fee',
				static function ( self $test ): void {
					$test->haveCartWith( [ [ $test->haveSnapshotProduct(), 1 ] ] );
					$test->haveCartFee( 'Handling fee', 20.0, true );
				},
			],
			'with flat rate shipping' => [
				'create-shipping',
				static function ( self $test ): void {
					$test->haveCartWith( [ [ $test->haveSnapshotProduct(), 1 ] ] );
					$test->haveChosenFlatRateShipping( 'SE', '49.00' );
				},
			],
		];
	}

	public function test_the_merchant_reference_is_kept_for_the_session(): void {
		$this->haveCartWith( [ [ $this->haveSimpleProduct(), 1 ] ] );
		$this->willCreateOrder();
		$this->willCreateOrder();

		QLIRO_WC()->api->create_qliro_one_order();
		QLIRO_WC()->api->create_qliro_one_order();

		$references = array_map(
			static function ( $request ) {
				return $request['json']['MerchantReference'];
			},
			$this->gatewayRequestsTo( 'merchantapi/orders' )
		);
		$this->assertCount( 2, $references );
		$this->assertSame( $references[0], $references[1] );
		$this->assertSame( WC()->session->get( 'qliro_one_merchant_reference' ), $references[0] );
	}

	/** @dataProvider provide_optional_settings */
	public function test_an_optional_setting_is_only_sent_when_set( array $settings, string $key, $expected ): void {
		$this->haveGatewayCredentials( $settings );
		$this->haveCartWith( [ [ $this->haveSimpleProduct(), 1 ] ] );
		$this->willCreateOrder();

		QLIRO_WC()->api->create_qliro_one_order();

		$body = $this->gatewayRequestTo( 'merchantapi/orders' )['json'];
		if ( null === $expected ) {
			$this->assertArrayNotHasKey( $key, $body );
		} else {
			$this->assertSame( $expected, $body[ $key ] ?? null );
		}
	}

	/** @return array<string, array{0: array, 1: string, 2: mixed}> */
	public function provide_optional_settings(): array {
		return [
			'fasttrack off'          => [ [], 'EnableFastTrack', null ],
			'fasttrack on'           => [ [ 'enable_fasttrack' => 'yes' ], 'EnableFastTrack', true ],
			'no enforced type'       => [ [], 'EnforcedJuridicalType', null ],
			'enforced business'      => [ [ 'qliro_one_enforced_juridical_type' => 'Company' ], 'EnforcedJuridicalType', 'Company' ],
			'no primary colour'      => [ [], 'PrimaryColor', null ],
			'primary colour'         => [ [ 'qliro_one_primary_color' => '#ff0000' ], 'PrimaryColor', '#ff0000' ],
			'newsletter not offered' => [ [], 'AskForNewsletterSignup', false ],
			'newsletter offered'     => [ [ 'qliro_one_button_ask_for_newsletter_signup' => 'yes' ], 'AskForNewsletterSignup', true ],
		];
	}

	public function test_process_payment_hands_the_session_over_to_the_order(): void {
		WC()->session->set( 'qliro_one_order_id', self::QLIRO_ORDER_ID );
		WC()->session->set( 'qliro_order_confirmation_id', 'confirmation-id-1' );
		WC()->session->set( 'qliro_one_merchant_reference', 'q1-reference' );
		WC()->session->set( 'chosen_shipping_methods', [ 'flat_rate:3' ] );
		$order = $this->haveOrder( [ 'items' => [ [ $this->haveSimpleProduct(), 1 ] ] ] );

		$result = ( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );

		$this->assertSame( [ 'result' => 'success' ], $result );
		$order = $this->reload( $order );
		$this->assertSame( self::QLIRO_ORDER_ID, $order->get_meta( '_qliro_one_order_id' ) );
		$this->assertSame( 'confirmation-id-1', $order->get_meta( '_qliro_one_order_confirmation_id' ) );
		$this->assertSame( 'q1-reference', $order->get_meta( '_qliro_one_merchant_reference' ) );
		$this->assertSame( 'flat_rate:3', $order->get_meta( '_qliro_one_shipping_reference' ) );
		$this->assertNoGatewayRequests();
	}

	/** @dataProvider provide_missing_session_keys */
	public function test_process_payment_refuses_an_incomplete_session( string $missing ): void {
		foreach ( [ 'qliro_one_order_id' => self::QLIRO_ORDER_ID, 'qliro_order_confirmation_id' => 'confirmation-id-1', 'qliro_one_merchant_reference' => 'q1-reference' ] as $key => $value ) {
			if ( $key !== $missing ) {
				WC()->session->set( $key, $value );
			}
		}
		$order = $this->haveOrder( [ 'items' => [ [ $this->haveSimpleProduct(), 1 ] ] ] );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'The order could not be processed. Please reload the page and try again.' );

		( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );
	}

	/** @return array<string, array{0: string}> */
	public function provide_missing_session_keys(): array {
		return [
			'no Qliro order id'       => [ 'qliro_one_order_id' ],
			'no confirmation id'      => [ 'qliro_order_confirmation_id' ],
			'no merchant reference'   => [ 'qliro_one_merchant_reference' ],
		];
	}

	public function test_the_redirect_flow_sends_the_customer_to_the_payment_link(): void {
		$this->haveGatewayCredentials( [ 'checkout_flow' => 'redirect' ] );
		WC()->session->set( 'chosen_shipping_methods', [ 'table_rate:3:7' ] );
		$order = $this->haveRedirectOrder();
		$this->willCreateOrder();

		$result = ( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );

		$this->assertSame( [ 'result' => 'success', 'redirect' => self::PAYMENT_LINK ], $result );
		$order = $this->reload( $order );
		$this->assertSame( self::QLIRO_ORDER_ID, (string) $order->get_meta( '_qliro_one_order_id' ) );
		$this->assertSame( self::PAYMENT_LINK, $order->get_meta( '_qliro_one_hpp_url' ) );
		$this->assertSame( $order->get_order_number(), $order->get_meta( '_qliro_one_merchant_reference' ) );
		$this->assertSame( 'table_rate:3:7', $order->get_meta( '_qliro_one_shipping_reference' ), 'Refunds match the shipping line on the full rate id.' );

		$request = $this->gatewayRequestTo( 'merchantapi/orders' );
		$this->assertRequestMatchesSnapshot(
			$request,
			'create-redirect-order',
			[
				// Before the order id, which the order number starts with.
				'<order-number>'    => $order->get_order_number(),
				'<order-id>'        => (string) $order->get_id(),
				'<order-key>'       => $order->get_order_key(),
				'<confirmation-id>' => $order->get_meta( '_qliro_one_order_confirmation_id' ),
			] + $this->callbackTokensIn( $request )
		);
	}

	/** @dataProvider provide_redirect_failures */
	public function test_the_redirect_flow_keeps_the_customer_on_checkout_when_there_is_no_payment_link( callable $arrange, string $message ): void {
		$this->haveGatewayCredentials( [ 'checkout_flow' => 'redirect' ] );
		$order = $this->haveRedirectOrder();
		$arrange( $this );

		try {
			ob_start();
			$result = ( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );
		} catch ( \Exception $e ) {
			$result = $e->getMessage();
		} finally {
			ob_end_clean();
		}

		$this->assertSame( $message, $result );
		$this->assertSame( '', $this->reload( $order )->get_meta( '_qliro_one_hpp_url' ) );
		$this->assertSame( '', $this->reload( $order )->get_meta( '_qliro_one_order_id' ), 'A retry must create a new Qliro order, not get stuck on one with no payment link.' );
	}

	/** @return array<string, array{0: callable, 1: string}> */
	public function provide_redirect_failures(): array {
		return [
			'Qliro rejects the order' => [
				static function ( self $test ): void {
					$test->willRejectWith( 'merchantapi/orders', 'Invalid order' );
				},
				'Invalid order',
			],
			'no payment link'         => [
				static function ( self $test ): void {
					$test->willCreateOrder( [ 'PaymentLink' => '' ] );
				},
				'Could not retrieve the Qliro payment link. Please contact the store administrator.',
			],
		];
	}

	/**
	 * Placing the same order again must not replace a Qliro order the customer can still pay, or that payment is orphaned.
	 *
	 * @dataProvider provide_earlier_qliro_orders
	 */
	public function test_placing_the_order_again_reuses_an_open_qliro_order( $earlier, string $expected, ?callable $change = null ): void {
		$this->haveGatewayCredentials( [ 'checkout_flow' => 'redirect' ] );
		WC()->session->set( 'chosen_shipping_methods', [ 'flat_rate:1' ] );
		$order = $this->haveRedirectOrder();
		$this->willCreateOrder( [ 'OrderId' => (int) self::EARLIER_QLIRO_ORDER_ID, 'PaymentLink' => self::EARLIER_PAYMENT_LINK ] );
		( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );
		$confirmation_id = $this->reload( $order )->get_meta( '_qliro_one_order_confirmation_id' );

		$order = $this->reload( $order );
		if ( null !== $change ) {
			$change( $order );
		}

		$lookup = 'merchantapi/orders/' . self::EARLIER_QLIRO_ORDER_ID;
		if ( null === $earlier ) {
			$this->willTimeOut( $lookup );
		} elseif ( is_int( $earlier ) ) {
			$this->willRejectWith( $lookup, 'Lookup failed', $earlier );
		} else {
			$this->willRetrieveOrder( [ 'OrderId' => (int) self::EARLIER_QLIRO_ORDER_ID ] + $earlier );
		}
		$this->willCreateOrder();

		try {
			$result = ( new \Qliro_One_Gateway() )->process_payment( $order->get_id() );
		} catch ( \Exception $e ) {
			$result = $e->getMessage();
		}

		$order    = $this->reload( $order );
		$redirect = [
			'reuse'   => self::EARLIER_PAYMENT_LINK,
			'create'  => self::PAYMENT_LINK,
			'confirm' => add_query_arg( 'qliro_one_confirm_page', $confirmation_id, $order->get_checkout_order_received_url() ),
		];
		if ( 'error' === $expected ) {
			$this->assertSame( 'We could not check the status of your earlier payment. Please try again in a moment.', $result );
		} else {
			$this->assertSame( $redirect[ $expected ], $result['redirect'] ?? null );
		}
		$creates = array_filter(
			$this->gatewayRequestsTo( 'merchantapi/orders' ),
			static function ( $request ) {
				return 'POST' === $request['method'];
			}
		);
		$this->assertCount( 'create' === $expected ? 2 : 1, $creates, 'Only an unusable Qliro order may be replaced.' );
		if ( 'create' !== $expected ) {
			$this->assertSame( $confirmation_id, $order->get_meta( '_qliro_one_order_confirmation_id' ) );
			$this->assertSame( self::EARLIER_QLIRO_ORDER_ID, (string) $order->get_meta( '_qliro_one_order_id' ) );
		}
	}

	/** @return array<string, array{0: array|int|null, 1: string, 2?: callable}> Null is a timeout, an int an HTTP error status. */
	public function provide_earlier_qliro_orders(): array {
		return [
			'still open for the same amount' => [ [], 'reuse' ],
			'open for another amount'        => [ [ 'TotalPrice' => 250.0 ], 'create' ],
			'another address'                => [
				[],
				'create',
				static function ( \WC_Order $order ): void {
					$order->set_shipping_address_1( 'Kungsgatan 2' );
					$order->save();
				},
			],
			'another shipping method'        => [
				[],
				'create',
				static function (): void {
					WC()->session->set( 'chosen_shipping_methods', [ 'flat_rate:2' ] );
				},
			],
			'refused'                        => [ [ 'CustomerCheckoutStatus' => 'Refused' ], 'create' ],
			'no longer at Qliro'             => [ 404, 'create' ],
			'Qliro unavailable'              => [ 503, 'error' ],
			'the lookup times out'           => [ null, 'error' ],
			'already paid'                   => [ [ 'CustomerCheckoutStatus' => 'Completed' ], 'confirm' ],
		];
	}

	/** A pending 125.00 order placed with Qliro in the redirect flow, before any Qliro order exists. */
	private function haveRedirectOrder(): \WC_Order {
		$order = $this->haveGatewayOrder( [ 'qliro' => false ] );
		$order->set_payment_method( 'qliro_one' );
		$order->save();

		return $order;
	}

	/** A 100.00 product with a fixed SKU, so the snapshots stay stable. */
	public function haveSnapshotProduct(): \WC_Product_Simple {
		return $this->haveGatewayOrderProduct();
	}

	/**
	 * The per-request callback auth tokens in the merchant URLs, so they can be masked.
	 *
	 * @return array<string, string>
	 */
	private function callbackTokensIn( array $request ): array {
		$tokens = [];

		foreach ( $request['json'] as $key => $value ) {
			if ( ! is_string( $value ) || 0 !== strpos( $key, 'Merchant' ) ) {
				continue;
			}

			parse_str( (string) wp_parse_url( $value, PHP_URL_QUERY ), $query );
			foreach ( $query as $param => $param_value ) {
				if ( is_string( $param_value ) && strlen( $param_value ) >= 16 ) {
					$tokens[ "<{$param}>" ] = $param_value;
				}
			}
		}

		return $tokens;
	}
}
