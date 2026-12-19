<?php
/**
 * VEX Pay store-plugin contract for WooCommerce orders (commerce-plugin-core 7.2).
 *
 * Every VEX Pay store plugin answers webhooks and moves orders by the same rules (the contract,
 * see tests/contract). This class maps a WooCommerce order to the contract's "stored attempt",
 * a VEX Pay payment to an "observation", and the shared core's decision back to an order action.
 * The functions here are pure (plain arrays in, arrays out) except {@see self::facts()} and
 * {@see self::remember()}, which read and write order meta.
 *
 * @package VEXPay_Gateway
 */

use VexPay\WooGateway\Core\Contract;
use VexPay\WooGateway\Core\Webhook;

defined( 'ABSPATH' ) || exit;

/**
 * Contract bridge.
 */
class VEXPay_Contract {

	/**
	 * Checkout references: `wc_order_<id>_<site id>` (1.6.2; `wc_order_<id>` before) is prefix `wc_` + attempt id `order_<id>_<site id>`.
	 */
	const PREFIXES = array( 'wc_' );

	/**
	 * Order meta: the contract says the attempt is closed (a later event can't report again).
	 */
	const META_CLOSED = '_vexpay_closed';

	/**
	 * Order meta: why the order needs a person (`underpaid`, `paid_after_cancel`).
	 */
	const META_FOLLOW_UP = '_vexpay_follow_up';

	/**
	 * Statuses the contract ranks. Anything else stored in `_vexpay_status` counts as none yet.
	 */
	const KNOWN_STATUSES = array( 'PENDING', 'FAILED', 'CANCELED', 'COMPLETED', 'UNDERPAID', 'REVERSED' );

	/**
	 * The checkout reference of a VEX Pay payment: the hosted session's reference, else the
	 * payment's own externalRef (card débito and other direct payments).
	 *
	 * @param array $data Webhook `data` or a payment.
	 * @return string|null
	 */
	public static function reference_of( array $data ): ?string {
		if ( isset( $data['checkoutSession'] ) && is_array( $data['checkoutSession'] ) && is_string( $data['checkoutSession']['reference'] ?? null ) && '' !== $data['checkoutSession']['reference'] ) {
			return $data['checkoutSession']['reference'];
		}
		return is_string( $data['externalRef'] ?? null ) && '' !== $data['externalRef'] ? $data['externalRef'] : null;
	}

	/**
	 * VEX Pay's status for a payment, from `status`, else from the event name. Bank codes the
	 * old card flow returned (ACCP, AC00) count as COMPLETED and PENDING.
	 *
	 * @param array  $data  Payment data.
	 * @param string $event Webhook event, '' for polls.
	 * @return string Upper-case status, '' when unknown.
	 */
	public static function status_of( array $data, string $event = '' ): string {
		$status = strtoupper( (string) ( $data['status'] ?? '' ) );
		if ( '' === $status ) {
			$map    = array(
				'payment.pending'   => 'PENDING',
				'payment.completed' => 'COMPLETED',
				'payment.failed'    => 'FAILED',
				'payment.canceled'  => 'CANCELED',
				'payment.reversed'  => 'REVERSED',
			);
			$status = $map[ $event ] ?? '';
		}
		$aliases = array(
			'ACCP' => 'COMPLETED',
			'AC00' => 'PENDING',
		);
		return $aliases[ $status ] ?? $status;
	}

	/**
	 * The contract's observation of one payment update.
	 *
	 * @param array     $data           Payment data.
	 * @param string    $event          Webhook event, '' for polls.
	 * @param bool|null $session_closed True when the checkout is over (direct payments, an expired
	 *                                  session), false when the buyer can still pay, null unknown.
	 * @return array
	 */
	public static function observation( array $data, string $event, ?bool $session_closed ): array {
		$obs = array( 'status' => self::status_of( $data, $event ) );
		if ( true === ( $data['underpaid'] ?? null ) || 'UNDERPAID' === ( $data['failureCode'] ?? '' ) ) {
			$obs['underpaid'] = true;
		}
		if ( is_string( $data['cancelReason'] ?? null ) ) {
			$obs['cancelReason'] = $data['cancelReason'];
		}
		if ( null !== $session_closed ) {
			$obs['sessionClosed'] = $session_closed;
		}
		return $obs;
	}

	/**
	 * The contract's stored attempt for an order, from the facts {@see self::facts()} reads.
	 *
	 * @param array $f Facts: vexpay_status, is_paid, wc_status, closed, follow_up.
	 * @return array{status: ?string, reported: string, closed: bool, canceled: bool, followUp: ?string}
	 */
	public static function stored( array $f ): array {
		$raw    = strtoupper( (string) ( $f['vexpay_status'] ?? '' ) );
		$status = array(
			'ACCP'           => 'COMPLETED',
			'AC00'           => 'PENDING',
			'PARTIAL'        => 'PENDING',
			'EXPIRED_REFUND' => 'CANCELED',
		)[ $raw ] ?? $raw;
		$status = in_array( $status, self::KNOWN_STATUSES, true ) ? $status : null;
		$wc     = (string) ( $f['wc_status'] ?? '' );
		$paid   = ! empty( $f['is_paid'] );

		if ( 'refunded' === $wc ) {
			$reported = 'refunded';
		} elseif ( $paid ) {
			$reported = 'paid';
		} elseif ( 'failed' === $wc && ! empty( $f['closed'] ) ) {
			// Failed by this attempt. A failed order from an earlier try (or before this version)
			// can still be paid by a later outcome.
			$reported = 'failed';
		} elseif ( 'PENDING' === $status && in_array( $wc, array( 'on-hold', 'pending' ), true ) ) {
			$reported = 'pending';
		} else {
			$reported = 'none';
		}

		return array(
			'status'   => $status,
			'reported' => $reported,
			'closed'   => ! empty( $f['closed'] ) || $paid || 'refunded' === $wc,
			// Cancelled by the store (or by WooCommerce's unpaid-order timeout), not by a VEX Pay outcome.
			'canceled' => 'cancelled' === $wc && ! in_array( $status, array( 'CANCELED', 'FAILED' ), true ),
			'followUp' => is_string( $f['follow_up'] ?? null ) && '' !== $f['follow_up'] ? $f['follow_up'] : null,
		);
	}

	/**
	 * What a VEX Pay update does to an order: the shared core's decision.
	 *
	 * @param array     $facts          {@see self::facts()}.
	 * @param array     $data           Payment data.
	 * @param string    $event          Webhook event, '' for polls.
	 * @param bool|null $session_closed See {@see self::observation()}.
	 * @return array{apply: bool, status: ?string, close: bool, followUp: ?string, report: ?string}
	 */
	public static function decide( array $facts, array $data, string $event, ?bool $session_closed ): array {
		$obs = self::observation( $data, $event, $session_closed );
		if ( ! in_array( $obs['status'], array_merge( self::KNOWN_STATUSES, array( 'EXPIRED' ) ), true ) ) {
			// Not a status the contract knows (or none at all): change nothing.
			$stored = self::stored( $facts );
			return array(
				'apply'    => false,
				'status'   => $stored['status'],
				'close'    => false,
				'followUp' => null,
				'report'   => null,
			);
		}
		return Contract::decideUpdate( self::stored( $facts ), $obs );
	}

	/**
	 * The order action for a decision: `ignore` (nothing changes), `none` (store the status
	 * only), `complete`, `fail`, `hold`, `refund`, `underpaid`, `paid_after_cancel`.
	 *
	 * @param array $d Decision.
	 * @return string
	 */
	public static function action( array $d ): string {
		if ( empty( $d['apply'] ) ) {
			return 'ignore';
		}
		$by_report = array(
			'paid'     => 'complete',
			'failed'   => 'fail',
			'pending'  => 'hold',
			'refunded' => 'refund',
		);
		if ( null !== ( $d['report'] ?? null ) && isset( $by_report[ $d['report'] ] ) ) {
			return $by_report[ $d['report'] ];
		}
		if ( 'underpaid' === ( $d['followUp'] ?? null ) ) {
			return 'underpaid';
		}
		if ( 'paid_after_cancel' === ( $d['followUp'] ?? null ) ) {
			return 'paid_after_cancel';
		}
		return 'none';
	}

	/**
	 * The webhook answer, in the order every VEX Pay plugin follows: valid JSON → our reference →
	 * a known order → `VexPay-Signature` → decide. A payment that isn't ours and an unknown order
	 * get the same 200, so VEX Pay doesn't retry and the endpoint reveals nothing.
	 *
	 * @param string   $raw     Raw body.
	 * @param string   $header  `VexPay-Signature` header ('' when absent).
	 * @param callable $lookup  Reference → null, or ['secret' => ?string, 'stored' => facts or
	 *                          stored attempt, 'sessionClosed' => ?bool] (see {@see self::stored()}).
	 * @param array    $options prefixes (default {@see self::PREFIXES}), now, toleranceSeconds.
	 * @return array http, outcome, body; plus reference, event, data, observation, decision when applied.
	 */
	public static function webhook( string $raw, string $header, callable $lookup, array $options = array() ): array {
		$payload = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return array(
				'http'    => 400,
				'outcome' => 'invalid_json',
				'body'    => array( 'error' => 'Invalid JSON' ),
			);
		}
		$ignored  = array(
			'http'    => 200,
			'outcome' => 'ignored',
			'body'    => array( 'received' => true ),
		);
		$data     = is_array( $payload ) && is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		$event    = is_array( $payload ) && is_string( $payload['event'] ?? null ) ? $payload['event'] : '';
		$prefixes = $options['prefixes'] ?? self::PREFIXES;

		$reference = self::reference_of( $data );
		if ( null === Contract::parseReference( $reference, $prefixes ) ) {
			return $ignored;
		}
		$attempt = $lookup( $reference );
		if ( null === $attempt ) {
			return $ignored;
		}
		$now       = (int) ( $options['now'] ?? time() );
		$tolerance = (int) ( $options['toleranceSeconds'] ?? Webhook::DEFAULT_TOLERANCE_SECONDS );
		if ( ! Webhook::verifySignature( $raw, '' !== $header ? $header : null, $attempt['secret'] ?? null, $now, $tolerance ) ) {
			return array(
				'http'    => 401,
				'outcome' => 'bad_signature',
				'body'    => array( 'error' => 'Invalid signature' ),
			);
		}

		$session_closed = isset( $attempt['sessionClosed'] ) && is_bool( $attempt['sessionClosed'] ) ? $attempt['sessionClosed'] : null;
		$stored         = $attempt['stored'] ?? array();
		$stored         = array_key_exists( 'reported', $stored ) ? $stored : self::stored( $stored );
		$observation    = self::observation( $data, $event, $session_closed );

		return array(
			'http'        => 200,
			'outcome'     => 'applied',
			'body'        => array( 'received' => true ),
			'reference'   => $reference,
			'event'       => $event,
			'data'        => $data,
			'observation' => $observation,
			'decision'    => Contract::decideUpdate( $stored, $observation ),
		);
	}

	/**
	 * Facts {@see self::stored()} needs, read from the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function facts( WC_Order $order ): array {
		return array(
			'vexpay_status' => (string) $order->get_meta( VEXPay_Helpers::META_STATUS ),
			'is_paid'       => $order->is_paid(),
			'wc_status'     => (string) $order->get_status(),
			'closed'        => 'yes' === $order->get_meta( self::META_CLOSED ),
			'follow_up'     => (string) $order->get_meta( self::META_FOLLOW_UP ),
		);
	}

	/**
	 * Tell the merchant about an outcome the contract flags instead of reporting: an underpaid
	 * payment (order on hold) or a payment that arrived after the order was cancelled (a note;
	 * the order stays cancelled). Does nothing for other actions. Doesn't save.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $action     {@see self::action()}.
	 * @param string   $payment_id VEX Pay payment id.
	 */
	public static function note_follow_up( WC_Order $order, string $action, string $payment_id ): void {
		if ( 'underpaid' === $action ) {
			$note = sprintf(
				/* translators: %s: payment id */
				__( 'VEXPay: less than the order total was paid (%s). The funds are in your VEXPay balance — settle the difference with the buyer before fulfilling.', 'vexpay-gateway-for-woocommerce' ),
				$payment_id
			);
			if ( ! $order->has_status( 'on-hold' ) ) {
				$order->update_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
			}
		} elseif ( 'paid_after_cancel' === $action ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: payment id */
					__( 'VEXPay: the buyer paid after this order was cancelled (%s). The funds are in your VEXPay balance — fulfil the order or refund the buyer.', 'vexpay-gateway-for-woocommerce' ),
					$payment_id
				)
			);
		}
	}

	/**
	 * A new payment attempt on this order (checkout or "pay for order" after a failure): forget
	 * the earlier attempt's contract state. Doesn't save.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function start_attempt( WC_Order $order ): void {
		$order->delete_meta_data( self::META_CLOSED );
		$order->delete_meta_data( self::META_FOLLOW_UP );
		$order->delete_meta_data( VEXPay_Helpers::META_STATUS );
	}

	/**
	 * Store what the decision says on the order (status, closed, follow-up). Doesn't save.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $d     Decision.
	 */
	public static function remember( WC_Order $order, array $d ): void {
		if ( empty( $d['apply'] ) ) {
			return;
		}
		if ( null !== ( $d['status'] ?? null ) ) {
			$order->update_meta_data( VEXPay_Helpers::META_STATUS, (string) $d['status'] );
		}
		if ( ! empty( $d['close'] ) ) {
			$order->update_meta_data( self::META_CLOSED, 'yes' );
		}
		if ( null !== ( $d['followUp'] ?? null ) ) {
			$order->update_meta_data( self::META_FOLLOW_UP, (string) $d['followUp'] );
		}
	}
}
