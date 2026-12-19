<?php
/**
 * Two WooCommerce stores on one VEX Pay account (1.6.2): references are unique per store, and a
 * webhook or poll result is applied only to the order whose saved payment or session it names.
 *
 * @package VEXPay_Gateway
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use VexPay\WooGateway\Core\Contract;

final class CrossStoreTest extends TestCase {

	private const SITE   = 'a1b2c3d4e5';
	private const SECRET = 'whsec_store_b';
	private const NOW    = 1_800_000_000;

	protected function setUp(): void {
		vexpay_test_reset();
		update_option( VEXPay_Helpers::OPTION_SITE_ID, self::SITE );
		update_option(
			'woocommerce_vexpay_settings',
			array(
				'webhook_secret' => self::SECRET,
				'debug'          => 'yes',
			)
		);
		$GLOBALS['vexpay_test']['gateways'] = array(
			'vexpay'            => new VEXPay_Gateway(),
			'vexpay_usdt'       => new VEXPay_Gateway_USDT(),
			'vexpay_pago_movil' => new VEXPay_Gateway_Pago_Movil(),
		);
	}

	/** A signed delivery to this store's endpoint (the other store's event is signed for us too). */
	private function deliver( string $event, array $data ): array {
		$raw    = (string) json_encode( array( 'event' => $event, 'data' => $data ) );
		$header = 't=' . self::NOW . ',v1=' . hash_hmac( 'sha256', self::NOW . '.' . $raw, self::SECRET );
		return VEXPay_Webhook::process( $raw, $header, self::NOW );
	}

	private function order( int $id, string $method, array $meta ): WC_Order {
		$order = new WC_Order( $id, array(), 10.0 );
		$order->update_meta_data( '_payment_method', $method );
		$order->update_meta_data( VEXPay_Helpers::META_STATUS, 'PENDING' );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->status = 'pending';
		return $order;
	}

	private function logged( string $needle ): bool {
		foreach ( $GLOBALS['vexpay_test']['logs'] as $log ) {
			if ( str_contains( $log[1], $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/*
	 * References.
	 */

	public function test_site_id_is_made_once_and_kept(): void {
		vexpay_test_reset();
		$id = VEXPay_Helpers::site_id();
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{10}$/', $id );
		$this->assertSame( $id, get_option( VEXPay_Helpers::OPTION_SITE_ID ) );
		$this->assertSame( $id, VEXPay_Helpers::site_id() );
	}

	public function test_new_references_are_unique_per_store_and_fit_the_contract(): void {
		$ref = VEXPay_Helpers::external_ref_for_order( 42 );
		$this->assertSame( 'wc_order_42_' . self::SITE, $ref );
		$this->assertNotNull( Contract::parseReference( $ref, VEXPay_Contract::PREFIXES ) );
		$this->assertLessThanOrEqual( Contract::MAX_REFERENCE_LENGTH, strlen( VEXPay_Helpers::external_ref_for_order( PHP_INT_MAX ) ) );

		$this->assertSame( 42, VEXPay_Helpers::order_id_from_reference( $ref ) );
		$this->assertSame( 42, VEXPay_Helpers::order_id_from_reference( 'wc_order_42' ) );
		$this->assertNull( VEXPay_Helpers::order_id_from_reference( 'wc_order_42_ffffffffff' ) );
		$this->assertTrue( VEXPay_Helpers::is_own_reference( $ref ) );
		$this->assertFalse( VEXPay_Helpers::is_own_reference( 'wc_order_42' ) );
		$this->assertFalse( VEXPay_Helpers::is_own_reference( 'wc_order_42_ffffffffff' ) );
	}

	/*
	 * Webhooks.
	 */

	public function test_other_stores_event_with_the_old_reference_is_ignored(): void {
		// Store A's order 42 paid; store B (this one) also has an order 42 with its own session.
		$order = $this->order( 42, 'vexpay_usdt', array( VEXPay_Helpers::META_SESSION_ID => 'cs_store_b' ) );

		$r = $this->deliver(
			'payment.completed',
			array(
				'paymentId'       => 'pay_store_a',
				'status'          => 'COMPLETED',
				'checkoutSession' => array( 'id' => 'cs_store_a', 'reference' => 'wc_order_42' ),
			)
		);

		$this->assertSame( 200, $r['http'] );
		$this->assertSame( array( 'received' => true, 'ignored' => 'not_this_store' ), $r['body'] );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->status );
		$this->assertSame( '', $order->get_meta( VEXPay_Helpers::META_PAYMENT_ID ) );
		$this->assertTrue( $this->logged( 'session_mismatch' ) );
	}

	public function test_other_stores_card_event_never_fails_or_refunds_our_order(): void {
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_PAYMENT_ID => 'pay_store_b', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );

		foreach ( array( 'payment.failed' => 'FAILED', 'payment.reversed' => 'REVERSED' ) as $event => $status ) {
			$r = $this->deliver( $event, array( 'paymentId' => 'pay_store_a', 'externalRef' => 'wc_order_42', 'status' => $status ) );
			$this->assertSame( 'not_this_store', $r['body']['ignored'] ?? null );
		}
		$this->assertSame( 'pending', $order->status );
		$this->assertTrue( $this->logged( 'payment_mismatch' ) );
	}

	public function test_old_reference_with_nothing_to_compare_is_ignored(): void {
		// Card order still waiting for its OTP: no payment id yet, reference from before 1.6.2.
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );

		$r = $this->deliver( 'payment.completed', array( 'paymentId' => 'pay_store_a', 'externalRef' => 'wc_order_42', 'status' => 'COMPLETED' ) );

		$this->assertSame( 'not_this_store', $r['body']['ignored'] ?? null );
		$this->assertFalse( $order->is_paid() );
		$this->assertTrue( $this->logged( 'unverified' ) );
	}

	public function test_other_stores_new_reference_never_finds_our_order(): void {
		$order = $this->order( 42, 'vexpay', array() );

		$r = $this->deliver( 'payment.completed', array( 'paymentId' => 'pay_x', 'externalRef' => 'wc_order_42_ffffffffff', 'status' => 'COMPLETED' ) );

		$this->assertSame( array( 'received' => true ), $r['body'] );
		$this->assertSame( 'ignored', $r['outcome'] );
		$this->assertFalse( $order->is_paid() );
	}

	public function test_same_stores_event_is_applied(): void {
		$ref   = VEXPay_Helpers::external_ref_for_order( 42 );
		$order = $this->order( 42, 'vexpay_usdt', array( VEXPay_Helpers::META_SESSION_ID => 'cs_store_b', VEXPay_Helpers::META_EXTERNAL_REF => $ref ) );

		$r = $this->deliver(
			'payment.completed',
			array(
				'paymentId'       => 'pay_b',
				'status'          => 'COMPLETED',
				'amountUsdt'      => '10',
				'network'         => 'polygon',
				'checkoutSession' => array( 'id' => 'cs_store_b', 'reference' => $ref ),
			)
		);

		$this->assertSame( array( 'received' => true ), $r['body'] );
		$this->assertSame( 'applied', $r['outcome'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'pay_b', $order->get_meta( VEXPay_Helpers::META_PAYMENT_ID ) );
	}

	public function test_first_card_event_with_our_reference_is_applied_before_the_id_is_saved(): void {
		$ref   = VEXPay_Helpers::external_ref_for_order( 42 );
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_EXTERNAL_REF => $ref ) );
		$order->status = 'on-hold';

		$this->deliver( 'payment.completed', array( 'paymentId' => 'pay_new', 'externalRef' => $ref, 'status' => 'COMPLETED' ) );

		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'pay_new', $order->get_meta( VEXPay_Helpers::META_PAYMENT_ID ) );
	}

	public function test_order_from_an_older_version_is_still_applied(): void {
		// Pago Móvil order created by 1.6.1: `wc_order_42`, its session saved.
		$order = $this->order( 42, 'vexpay_pago_movil', array( VEXPay_Helpers::META_SESSION_ID => 'cs_old', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );

		$r = $this->deliver(
			'payment.completed',
			array(
				'paymentId'       => 'pay_old',
				'status'          => 'COMPLETED',
				'checkoutSession' => array( 'id' => 'cs_old', 'reference' => 'wc_order_42' ),
			)
		);

		$this->assertSame( 'applied', $r['outcome'] );
		$this->assertTrue( $order->is_paid() );

		// And a card order from 1.6.1, by its saved payment id.
		$card = $this->order( 43, 'vexpay', array( VEXPay_Helpers::META_PAYMENT_ID => 'pay_43', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_43' ) );
		$card->status = 'on-hold';
		$this->deliver( 'payment.completed', array( 'paymentId' => 'pay_43', 'externalRef' => 'wc_order_43', 'status' => 'COMPLETED' ) );
		$this->assertTrue( $card->is_paid() );
	}

	public function test_pago_movil_refund_note_of_an_earlier_session_still_lands(): void {
		$order = $this->order( 42, 'vexpay_pago_movil', array( VEXPay_Helpers::META_SESSION_ID => 'cs_first' ) );
		VEXPay_Helpers::remember_session_id( $order, 'cs_second' ); // The buyer tried again.

		$this->assertSame( 'cs_second', $order->get_meta( VEXPay_Helpers::META_SESSION_ID ) );
		$this->deliver(
			'payment.refund_updated',
			array(
				'refundRequestId' => 'rr_1',
				'paymentId'       => 'pay_first',
				'status'          => 'sent',
				'refundVesAmount' => '100.00',
				'checkoutSession' => array( 'id' => 'cs_first', 'reference' => 'wc_order_42' ),
			)
		);

		$this->assertSame( 'rr_1:sent', $order->get_meta( VEXPay_Helpers::META_PM_REFUND_NOTED ) );
	}

	/*
	 * Ownership rule and polling.
	 */

	public function test_retired_payment_id_stays_known_but_is_not_polled(): void {
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_PAYMENT_ID => 'pay_try1', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );
		VEXPay_Helpers::retire_payment_id( $order );

		$this->assertSame( '', $order->get_meta( VEXPay_Helpers::META_PAYMENT_ID ) );
		$this->assertSame( '', VEXPay_Helpers::foreign_payment_reason( $order, array( 'paymentId' => 'pay_try1', 'externalRef' => 'wc_order_42' ) ) );
		$this->assertSame( 'payment_mismatch', VEXPay_Helpers::foreign_payment_reason( $order, array( 'paymentId' => 'pay_other', 'externalRef' => 'wc_order_42' ) ) );
	}

	public function test_poll_result_of_another_payment_is_not_applied(): void {
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_PAYMENT_ID => 'pay_b', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );
		$order->status = 'on-hold';

		$client = $this->createMock( VEXPay_API_Client::class );
		$client->method( 'poll_payment_operation' )->willReturn( new WP_Error( 'down', 'down' ) );
		// by-ref with the old shared reference finds the other store's payment.
		$client->method( 'get_payment_by_ref' )->willReturn( array( 'paymentId' => 'pay_a', 'externalRef' => 'wc_order_42', 'status' => 'FAILED' ) );

		$gateway = $this->getMockBuilder( VEXPay_Gateway::class )->onlyMethods( array( 'get_api_client' ) )->getMock();
		$gateway->method( 'get_api_client' )->willReturn( $client );
		$gateway->enabled = 'yes';
		$GLOBALS['vexpay_test']['gateways'] = array( 'vexpay' => $gateway );

		VEXPay_Poller::run();

		$this->assertSame( 'on-hold', $order->status );
		$this->assertSame( 'pay_b', $order->get_meta( VEXPay_Helpers::META_PAYMENT_ID ) );
		$this->assertTrue( $this->logged( "isn't this order's" ) );
	}

	public function test_poll_result_of_our_payment_is_applied(): void {
		$order = $this->order( 42, 'vexpay', array( VEXPay_Helpers::META_PAYMENT_ID => 'pay_b', VEXPay_Helpers::META_EXTERNAL_REF => 'wc_order_42' ) );
		$order->status = 'on-hold';

		$client = $this->createMock( VEXPay_API_Client::class );
		// operations/poll answers without the payment id: it was read by ours.
		$client->method( 'poll_payment_operation' )->willReturn( array( 'status' => 'COMPLETED' ) );

		$gateway = $this->getMockBuilder( VEXPay_Gateway::class )->onlyMethods( array( 'get_api_client' ) )->getMock();
		$gateway->method( 'get_api_client' )->willReturn( $client );
		$gateway->enabled = 'yes';
		$GLOBALS['vexpay_test']['gateways'] = array( 'vexpay' => $gateway );

		VEXPay_Poller::run();

		$this->assertTrue( $order->is_paid() );
	}
}
