<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * The order received page: its fallback confirmation and the Qliro snippet it prints.
 *
 * @covers \Qliro_One_Gateway::show_thank_you_snippet
 */
class ThankYouPageTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	public function test_an_unconfirmed_order_paid_in_qliro_is_confirmed_on_the_thank_you_page(): void {
		$order = $this->havePlacedOrder();
		$this->willRetrieveOrder();
		$this->willRetrieveAdminOrder( [ 'MerchantReference' => $order->get_order_number() ] );
		$this->willRetrieveAdminOrder( [ 'MerchantReference' => $order->get_order_number() ] );

		$output = $this->showThankYouPage( $order );

		$order = $this->reload( $order );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertStringContainsString( 'qliro-one-snippet', $output );
	}

	public function test_an_already_paid_order_is_not_confirmed_again_on_the_thank_you_page(): void {
		$order = $this->havePlacedOrder( [ 'paid' => true, 'status' => 'processing' ] );
		$this->willRetrieveOrder();

		$output = $this->showThankYouPage( $order );

		$this->assertGatewayRequestCount( 0, 'adminapi', 'A confirmed order must not be looked up in Qliro again.' );
		$this->assertSame( 'processing', $this->statusOf( $order ) );
		$this->assertStringContainsString( 'qliro-one-snippet', $output );
	}

	/** Runs the gateway's `woocommerce_thankyou_qliro_one` callback and returns what it printed. */
	private function showThankYouPage( \WC_Order $order ): string {
		$gateway = WC()->payment_gateways()->payment_gateways()['qliro_one'];

		ob_start();
		$gateway->show_thank_you_snippet( $order->get_id() );

		return (string) ob_get_clean();
	}

	/** A gateway order for 2 x 100.00 + 25% VAT (250.00), placed but not yet confirmed. */
	private function havePlacedOrder( array $args = [] ): \WC_Order {
		return $this->haveGatewayOrder(
			array_merge(
				[
					'items'  => [ [ $this->haveGatewayOrderProduct(), 2 ] ],
					'status' => 'pending',
				],
				$args
			)
		);
	}
}
