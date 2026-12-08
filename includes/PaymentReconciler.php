<?php
namespace WCPOS\WooCommercePOS\MollieTerminal;

use WCPOS\WooCommercePOS\MollieTerminal\Utils\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;

class PaymentReconciler {
	private $settings;
	public function __construct( ?Settings $settings = null ) { $this->settings = $settings ?: new Settings(); }

	/**
	 * A paid payment completes its order through Pro's host step: under Free's per-order lock (the one
	 * ledger writes and adoption take), on a storage read, after its paid check, so webhook, poll and
	 * sweep complete an order at most once. The adoption check, the verification and the attempt's
	 * status run as its prepare. An order gone from storage throws Free's Ledger_Persistence_Exception;
	 * every entry point (webhook, AJAX, sweep, cleanup) catches it.
	 */
	public function reconcile( $order, array $payment, string $source ): array {
		if ( 'paid' !== ( $payment['status'] ?? 'unknown' ) ) {
			return $this->apply_payment( $order, $payment, $source );
		}
		$order_id = (int) $order->get_id();
		$payment_id = PaymentAttempt::payment_id( $payment );
		$answer = null;
		$fresh = null;
		$result = wcpos_pro_complete_order( $order_id, Settings::GATEWAY_ID, $this->settings->title(), $payment_id, function ( $read ) use ( $payment, $source, &$answer, &$fresh ) {
			$fresh = $read;
			$answer = $this->settle_paid( $read, $payment, $source );
			return null === $answer ? true : new \WP_Error( 'mtfwc_not_completed', 'The paid payment does not complete this order.' );
		} );
		if ( 'busy' === $result ) {
			return $this->unclaimed_paid_result( $order, $payment, $source );
		}
		if ( 'completed' === $result ) {
			$fresh->add_order_note( sprintf( 'Mollie Terminal payment completed via %s.', $source ) );
			PaymentAttempt::forget_abandoned( $fresh, $payment_id );
			return array( 'status' => 'paid' );
		}
		if ( 'already_paid' === $result ) {
			// Paid before this request took the lock: answered from storage under the lock, as the old claim
			// serialized it (idempotent, or a conflict noted), so two payments' history writes cannot
			// overwrite each other. Unpaid again by now (a status changed by hand): the next poll completes it.
			$answer = Legacy_Adoption::with_order_lock( $order_id, function () use ( $order_id, $payment, $source ) {
				return $this->settle_paid( Ledger::instance()->fresh( $order_id ), $payment, $source ) ?? array( 'status' => 'pending', 'completing' => true, 'retry_allowed' => false );
			} );
			if ( is_wp_error( $answer ) ) {
				return $this->unclaimed_paid_result( $order, $payment, $source );
			}
		}
		return $answer;
	}

	/**
	 * The answer for a paid payment on an order read from storage, or null when this payment completes
	 * it: not WooCommerce POS's leg, verified, the order unpaid and in a status payment_complete() acts on.
	 */
	private function settle_paid( $order, array $payment, string $source ): ?array {
		$payment_id = PaymentAttempt::payment_id( $payment );
		// Adoption takes the same lock: a payment WooCommerce POS adopted while this request was asking
		// Mollie is the POS's leg now, and this path completes nothing for it.
		if ( class_exists( Legacy_Adoption::class ) && Legacy_Adoption::owned_by_pro( $order, $payment_id ) ) {
			Logger::log( 'Mollie Terminal payment adopted by WooCommerce POS meanwhile; left to the POS.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $payment_id, 'source' => $source ), 'info' );
			return array( 'status' => 'pending', 'completing' => true, 'retry_allowed' => false );
		}
		$answer = $this->apply_payment( $order, $payment, $source );
		// payment_complete() changes nothing from any other status (refunded, for one): never report that as paid.
		if ( null === $answer && ! $order->has_status( apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order ) ) ) {
			$order->add_order_note( sprintf( 'Mollie Terminal payment paid via %s, but the order is %s, so it was not completed.', $source, $order->get_status() ) );
			PaymentAttempt::forget_abandoned( $order, $payment_id );
			return array( 'status' => 'conflict' );
		}
		return $answer;
	}

	/**
	 * Answer for a paid payment this request could not complete: Free's order lock stayed busy (another
	 * completion, or a ledger write). Busy proves nothing: report paid only when storage shows the order
	 * completed by this payment. Otherwise stay non-terminal ('completing' tells the panel a cancel did
	 * not cancel) so the poll keeps polling and completes it once the lock is free.
	 */
	private function unclaimed_paid_result( $order, array $payment, string $source ): array {
		Logger::log( 'Mollie Terminal payment completion already in progress for this order; will retry.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => PaymentAttempt::payment_id( $payment ), 'source' => $source ), 'info' );
		$order = Ledger::instance()->fresh( (int) $order->get_id() );
		if ( $order->is_paid() && $order->get_transaction_id() === PaymentAttempt::payment_id( $payment ) ) {
			return array( 'status' => 'paid', 'idempotent' => true );
		}
		if ( ! $this->verify_payment( $order, $payment )['valid'] ) {
			return array( 'status' => 'pending', 'retry_allowed' => false );
		}
		return array( 'status' => 'pending', 'completing' => true, 'retry_allowed' => false );
	}

	/** Null only for a verified paid payment on an unpaid order: reconcile() completes it through Pro's host step. */
	private function apply_payment( $order, array $payment, string $source ): ?array {
		$verification = $this->verify_payment( $order, $payment );
		$status = (string) ( $payment['status'] ?? 'unknown' );
		// A stored "paid" means "verified, complete the order": the sweep recovers it
		// when a completion dies. A paid payment that failed verification is
		// stored apart so the sweep does not re-verify and re-note it every run.
		$unverified = 'paid' === $status && ! $verification['valid'];
		PaymentAttempt::update_status( $order, $payment, $unverified ? PaymentAttempt::STATUS_PAID_UNVERIFIED : '' );
		// Whatever resolved it — webhook, poll, cancel or the stale sweep — a
		// payment in a final state no longer needs the sweep to chase it. A verified
		// paid one is forgotten only once its order is completed (reconcile()), so the
		// abandoned-payment sweep can still recover a completion that died.
		if ( PaymentAttempt::is_final( $status ) && ( 'paid' !== $status || $unverified ) ) {
			PaymentAttempt::forget_abandoned( $order, PaymentAttempt::payment_id( $payment ) );
		}
		if ( ! $verification['valid'] ) {
			$order->add_order_note( sprintf( 'Mollie Terminal payment verification failed via %s: %s', $source, implode( '; ', $verification['errors'] ) ) );
			$order->save();
			return array( 'status' => 'verification_failed', 'payment_status' => $status, 'errors' => $verification['errors'] );
		}
		if ( 'paid' === $status ) {
			if ( ! $order->is_paid() ) { return null; }
			$result = $this->paid_order_result( $order, PaymentAttempt::payment_id( $payment ) );
			PaymentAttempt::forget_abandoned( $order, PaymentAttempt::payment_id( $payment ) );
			return $result;
		}
		if ( in_array( $status, array( 'failed', 'canceled', 'expired' ), true ) ) {
			$order->add_order_note( sprintf( 'Mollie Terminal payment %s via %s.', $status, $source ) );
			$order->save();
			return array( 'status' => $status, 'retry_allowed' => true );
		}
		return array( 'status' => in_array( $status, array( 'open', 'pending', 'authorized' ), true ) ? $status : 'unknown', 'retry_allowed' => false );
	}

	private function verify_payment( $order, array $payment ): array {
		$errors = array();
		$payment_id = PaymentAttempt::payment_id( $payment );
		$current = PaymentAttempt::current( $order );
		$metadata_order_id = (int) ( $payment['metadata']['order_id'] ?? 0 );
		if ( $current && $current['payment_id'] !== $payment_id && $metadata_order_id !== (int) $order->get_id() ) { $errors[] = 'payment ID does not match this order'; }
		if ( isset( $payment['amount']['value'] ) && ! Money::equals( (string) $payment['amount']['value'], (string) $order->get_total(), (string) $order->get_currency() ) ) { $errors[] = 'amount mismatch'; }
		if ( isset( $payment['amount']['currency'] ) && strtoupper( (string) $payment['amount']['currency'] ) !== strtoupper( (string) $order->get_currency() ) ) { $errors[] = 'currency mismatch'; }
		if ( 'paid' === ( $payment['status'] ?? '' ) && ! isset( $payment['amount']['value'], $payment['amount']['currency'] ) ) { $errors[] = 'paid payment carries no amount'; }
		$method   = (string) ( $payment['method'] ?? '' );
		$recorded = self::recorded_method( $order, $payment_id );
		if ( null === $recorded ) {
			// Every payment this plugin creates is written to the attempt history,
			// so an ID we never recorded cannot pay this order — even when its
			// metadata order_id collides (shops sharing one Mollie profile).
			$errors[] = 'payment is not known for this order';
		} elseif ( '' !== $recorded ) {
			if ( $method !== $recorded ) { $errors[] = 'payment method mismatch'; }
		} elseif ( ! in_array( $method, array_merge( array( 'pointofsale' ), $this->settings->qr_methods() ), true ) ) {
			// Attempts recorded before 0.5.0 carry no method: accept only what
			// this shop can actually have started.
			$errors[] = 'payment method is not supported';
		}
		if ( isset( $payment['mode'] ) && $payment['mode'] !== $this->settings->mode() ) { $errors[] = 'environment mismatch'; }
		return array( 'valid' => empty( $errors ), 'errors' => $errors );
	}

	/**
	 * Method this shop recorded when it created $payment_id for $order: the
	 * current attempt first, then the attempt history (abandoned attempts lose
	 * their current pointer but keep their history entry). Returns '' for an
	 * attempt recorded before methods were stored, null for an unknown payment.
	 */
	private static function recorded_method( $order, string $payment_id ): ?string {
		$current = PaymentAttempt::current( $order );
		if ( $current && $current['payment_id'] === $payment_id ) { return (string) $current['method']; }
		foreach ( PaymentAttempt::history( $order ) as $attempt ) {
			if ( ( $attempt['payment_id'] ?? '' ) === $payment_id ) { return (string) ( $attempt['method'] ?? '' ); }
		}
		return in_array( $payment_id, PaymentAttempt::abandoned( $order ), true ) ? '' : null;
	}

	private function paid_order_result( $order, string $payment_id ): array {
		if ( $order->get_transaction_id() === $payment_id ) { return array( 'status' => 'paid', 'idempotent' => true ); }
		$order->add_order_note( 'Mollie Terminal payment paid but order already paid by another transaction.' );
		$order->save();
		return array( 'status' => 'conflict' );
	}
}
