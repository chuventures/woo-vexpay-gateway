<?php
/**
 * Incoming VEXPay webhooks.
 *
 * @package VEXPay_Gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook handler.
 */
class VEXPay_Webhook {

	/**
	 * Register WC API endpoint.
	 */
	public static function init(): void {
		add_action( 'woocommerce_api_vexpay_webhook', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Handle POST, in the VEX Pay store-plugin contract's order: valid JSON → our reference → a
	 * known order → `VexPay-Signature` (timestamped, 5 minutes) → this order's payment → apply. A
	 * payment that isn't this store's gets 200, like an unknown order, so VEX Pay doesn't retry.
	 */
	public static function handle(): void {
		$raw = file_get_contents( 'php://input' );
		if ( false === $raw ) {
			$raw = '';
		}
		$header = '';
		if ( isset( $_SERVER['HTTP_VEXPAY_SIGNATURE'] ) ) {
			$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_VEXPAY_SIGNATURE'] ) );
		}

		$result = self::process( $raw, $header );

		status_header( (int) $result['http'] );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $result['body'] );
		exit;
	}

	/**
	 * Answer one delivery and apply it when it is this store's (no output).
	 *
	 * A signed event whose order is found but whose payment or checkout session isn't the one this
	 * store saved on the order (another store on the same VEX Pay account has an order with the same
	 * number) changes nothing: 200 `{"received":true,"ignored":"…"}`, and a log line.
	 *
	 * @param string   $raw    Raw body.
	 * @param string   $header `VexPay-Signature` header ('' when absent).
	 * @param int|null $now    Unix time (tests).
	 * @return array http, outcome, body (see {@see VEXPay_Contract::webhook()}).
	 */
	public static function process( string $raw, string $header, ?int $now = null ): array {
		$options = null === $now ? array() : array( 'now' => $now );
		$result  = VEXPay_Contract::webhook( $raw, $header, array( __CLASS__, 'lookup' ), $options );
		if ( 'bad_signature' === $result['outcome'] ) {
			VEXPay_Logger::error( 'Webhook signature verification failed.' );
			return $result;
		}
		if ( 'applied' !== $result['outcome'] ) {
			return $result;
		}

		$event  = (string) $result['event'];
		$data   = (array) $result['data'];
		$order  = self::find_order( $data );
		$reason = $order ? VEXPay_Helpers::foreign_payment_reason( $order, $data ) : 'order_not_found';
		if ( '' !== $reason ) {
			VEXPay_Logger::info(
				sprintf(
					'Webhook %s ignored: not this store\'s payment (%s; reference=%s paymentId=%s session=%s order=%s).',
					$event,
					$reason,
					(string) ( VEXPay_Contract::reference_of( $data ) ?? '-' ),
					is_scalar( $data['paymentId'] ?? null ) ? (string) $data['paymentId'] : '-',
					is_scalar( $data['checkoutSession']['id'] ?? null ) ? (string) $data['checkoutSession']['id'] : '-',
					$order ? '#' . $order->get_id() : '-'
				)
			);
			$result['outcome'] = 'ignored';
			$result['body']    = array(
				'received' => true,
				'ignored'  => 'not_this_store',
			);
			return $result;
		}

		VEXPay_Logger::info( 'Webhook received: ' . $event );
		self::reconcile( $event, $data, $order );
		return $result;
	}

	/**
	 * What the contract needs about the order a reference names, or null when there is none.
	 *
	 * @param string $reference Checkout reference.
	 * @return array|null
	 */
	public static function lookup( string $reference ): ?array {
		$order = self::find_order( array( 'externalRef' => $reference ) );
		if ( ! $order && null === VEXPay_Helpers::order_id_from_reference( $reference ) && str_starts_with( $reference, 'wc_order_' ) ) {
			VEXPay_Logger::debug( 'Webhook for another store\'s reference ignored: ' . $reference );
		}
		if ( ! $order ) {
			return null;
		}
		$settings = get_option( 'woocommerce_vexpay_settings', array() );
		return array(
			'secret'        => isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '',
			'stored'        => VEXPay_Contract::facts( $order ),
			'sessionClosed' => self::session_closed_for( $order->get_payment_method() ),
		);
	}

	/**
	 * Whether a payment method's checkout is over when VEX Pay reports an outcome. Card débito
	 * and Pago Móvil outcomes are final (owner 2026-12-17); USDT's hosted session can still be paid
	 * after a failed try, so its webhook doesn't know (the thank-you sync reads the session).
	 *
	 * @param string $method WooCommerce payment method id.
	 * @return bool|null
	 */
	public static function session_closed_for( string $method ): ?bool {
		return 'vexpay_usdt' === $method ? null : true;
	}

	/**
	 * Reconcile the order of an accepted webhook.
	 *
	 * @param string        $event Event name.
	 * @param array         $data  Payload data.
	 * @param WC_Order|null $order The order {@see self::process()} found and checked (null: find it).
	 */
	public static function reconcile( string $event, array $data, ?WC_Order $order = null ): void {
		$order = $order ?? self::find_order( $data );
		if ( ! $order ) {
			VEXPay_Logger::debug( 'Webhook: order not found for event ' . $event );
			return;
		}

		// Refund-request events exist only for Pago Móvil payments; never let them touch another gateway's order.
		if ( str_starts_with( $event, 'payment.refund_' ) && $order->get_payment_method() !== 'vexpay_pago_movil' ) {
			return;
		}

		// Marketplace mode: keep the per-comercio breakdown (commission, fee, net). No-op without `splits`.
		VEXPay_Marketplace::capture_reported_splits( $order, $data );

		$gateways = WC()->payment_gateways()->payment_gateways();

		if ( $order->get_payment_method() === 'vexpay_usdt' ) {
			if ( str_starts_with( $event, 'payment.' ) && ! empty( $gateways['vexpay_usdt'] ) && $gateways['vexpay_usdt'] instanceof VEXPay_Gateway_USDT ) {
				$gateways['vexpay_usdt']->apply_payment_result( $order, $data, $event );
			}
			return;
		}

		if ( $order->get_payment_method() === 'vexpay_pago_movil' ) {
			if ( str_starts_with( $event, 'payment.' ) && ! empty( $gateways['vexpay_pago_movil'] ) && $gateways['vexpay_pago_movil'] instanceof VEXPay_Gateway_Pago_Movil ) {
				$gateways['vexpay_pago_movil']->apply_payment_result( $order, $data, $event );
			}
			return;
		}

		if ( $order->get_payment_method() !== 'vexpay' ) {
			return;
		}

		if ( empty( $gateways['vexpay'] ) || ! $gateways['vexpay'] instanceof VEXPay_Gateway ) {
			return;
		}

		/** @var VEXPay_Gateway $gateway */
		$gateway = $gateways['vexpay'];
		$gateway->apply_payment_result( $order, $data, $event );
	}

	/**
	 * Find order by externalRef or paymentId meta. Payments from a hosted checkout
	 * session (USDT, Pago Móvil) carry the session's own externalRef; the order's is then
	 * `checkoutSession.reference`. Finding an order doesn't make the payment its own: see
	 * {@see VEXPay_Helpers::foreign_payment_reason()}.
	 *
	 * @param array $data Webhook data.
	 * @return WC_Order|null
	 */
	private static function find_order( array $data ): ?WC_Order {
		$session_ref  = isset( $data['checkoutSession']['reference'] ) ? (string) $data['checkoutSession']['reference'] : '';
		$external_ref = '' !== $session_ref ? $session_ref : ( isset( $data['externalRef'] ) ? (string) $data['externalRef'] : '' );
		$payment_id   = isset( $data['paymentId'] ) ? (string) $data['paymentId'] : '';

		if ( '' !== $external_ref && str_starts_with( $external_ref, 'wc_order_' ) ) {
			$order_id = VEXPay_Helpers::order_id_from_reference( $external_ref );
			if ( null === $order_id ) {
				// Another store's `wc_order_<id>_<site id>`: never one of ours.
				return null;
			}
			$order = wc_get_order( $order_id );
			if ( $order ) {
				return $order;
			}
		}

		if ( '' !== $external_ref ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					// Necessary lookup: external reference is stored as order meta and has no WC native field.
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => VEXPay_Helpers::META_EXTERNAL_REF,
							'value' => $external_ref,
						),
					),
				)
			);
			if ( ! empty( $orders[0] ) ) {
				return $orders[0];
			}
		}

		if ( '' !== $payment_id ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					// Necessary lookup: VEXPay payment ID is stored as order meta and has no WC native field.
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => VEXPay_Helpers::META_PAYMENT_ID,
							'value' => $payment_id,
						),
					),
				)
			);
			if ( ! empty( $orders[0] ) ) {
				return $orders[0];
			}
		}

		return null;
	}
}
