<?php
namespace WCPOS\WooCommercePOS\MollieTerminal\Server;

use InvalidArgumentException;
use RuntimeException;
use WCPOS\WooCommercePOS\MollieTerminal\Legacy_Adoption;
use WCPOS\WooCommercePOS\MollieTerminal\Logger;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentAttempt;
use WCPOS\WooCommercePOS\MollieTerminal\RefundReconciler;
use WCPOS\WooCommercePOS\MollieTerminal\Settings;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieApiClient;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieNotFoundException;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieRefundPostUnansweredException;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieUnansweredException;
use WCPOS\WooCommercePOS\MollieTerminal\Services\TerminalService;
use WCPOS\WooCommercePOS\MollieTerminal\Utils\Money;

/** Mollie transport and normalization; Free owns the payment ledger. */
class Mollie_Server_Provider extends \WCPOS\WooCommercePOSPro\Payments\Server\Abstract_Provider_Adapter {
	private $settings;
	private $client;
	private $terminals;

	/**
	 * Mollie's documented error answers that refuse a request (docs.mollie.com/reference/handling-errors,
	 * read 2026-12-02). 409 and 429 are absent: the client reads them as unanswered. A status Mollie does
	 * not document, such as 423, is not a refusal and keeps the 502.
	 */
	private const REFUSED_STATUSES = array( 400, 401, 403, 404, 405, 410, 415, 422 );

	public function __construct( ?Settings $settings = null, ?MollieApiClient $client = null, ?TerminalService $terminals = null ) {
		$this->settings = $settings ?: new Settings();
		$this->client = $client ?: new MollieApiClient( $this->settings->api_key() );
		$this->terminals = $terminals ?: new TerminalService( $this->client, $this->settings );
	}

	public function provider(): string { return 'mollie'; }

	public function describe( \WC_Payment_Gateway $gateway ): array {
		// Mollie's confirmed amount includes reader tips; Free records the excess as a fee.
		return array( 'capabilities' => array( 'tips' => 'on_reader', 'refunds' => array( 'via' => 'provider', 'partial' => true ), 'void' => true ), 'provider_data' => array( 'mode' => $this->settings->mode() ) );
	}

	public function list_readers() {
		try {
			$readers = array();
			foreach ( $this->terminals->list_terminals() as $terminal ) {
				if ( 'active' !== ( $terminal['status'] ?? '' ) || ( isset( $terminal['mode'] ) && $terminal['mode'] !== $this->settings->mode() ) ) { continue; }
				$id = (string) ( $terminal['id'] ?? '' );
				if ( '' === $id ) { continue; }
				$label = trim( (string) ( $terminal['description'] ?? '' ) );
				if ( '' === $label ) { $label = trim( ( $terminal['brand'] ?? '' ) . ' ' . ( $terminal['model'] ?? '' ) ); }
				// Mollie exposes activation, not connectivity.
				$readers[] = array( 'id' => $id, 'label' => '' === $label ? $id : $label, 'status' => 'online' );
			}
			return $readers;
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			return self::provider_error( $e->getMessage() );
		}
	}

	public function create_reader_action( array $row, string $reader_id ) {
		try {
			try {
				$amount = Money::to_mollie_value( $row['amount'], $row['currency'] );
			} catch ( InvalidArgumentException $e ) {
				// Refused before Mollie is asked: no payment exists, so the leg ends with a 4xx.
				return self::provider_error( $e->getMessage(), 'EUR' !== strtoupper( $row['currency'] ) ? 'currency_unsupported' : 'amount_invalid', 400 );
			}
			$order = wc_get_order( (int) $row['order_id'] );
			if ( ! $order ) { return new \WP_Error( 'wcpos_order_not_found', __( 'Order not found.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 404 ) ); }
			// No tile payment beside an attempt Mollie reported paid on this unpaid order either: first,
			// since the open check below also catches a `paid_unverified` attempt, with the wrong advice.
			$paid_hold = Legacy_Adoption::paid_hold_message( $order );
			if ( '' !== $paid_hold ) {
				return new \WP_Error( 'mtfwc_legacy_attempt_paid', $paid_hold, array( 'status' => 409 ) );
			}
			// No tile payment beside the old panel's open attempt: a double charge. A replay meets one only if
			// it predates this fix: the old panel now refuses a start beside a live row, under this same order lock.
			$current = PaymentAttempt::current( $order );
			if ( $current && ! PaymentAttempt::is_final( (string) $current['status'] ) && ! Legacy_Adoption::owned_by_pro( $order, (string) $current['payment_id'] ) ) {
				return new \WP_Error( 'mtfwc_legacy_attempt_open', __( 'An earlier payment for this sale is still open on the payment page. Finish or cancel it there first.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 409 ) );
			}
			$payload = array(
				'amount' => array( 'currency' => $row['currency'], 'value' => $amount ),
				'description' => sprintf( 'Order #%s', $order->get_order_number() ),
				'method' => 'pointofsale',
				'terminalId' => $reader_id,
				'redirectUrl' => $order->get_checkout_order_received_url(),
				'webhookUrl' => self::webhook_url(),
				'metadata' => array( 'wcpos_payment_id' => $row['id'], 'order_id' => (string) $order->get_id(), 'terminal_id' => $reader_id ),
			);
			$payment = $this->client->create_payment( $payload, array(), $row['id'] );
			return array( 'ref' => $payment['id'], 'expires_at' => $payment['expiresAt'] ?? null );
		} catch ( MollieUnansweredException $e ) {
			// The payment may exist: Free keeps the row pending, and the replay carries the same
			// Idempotency-Key (the row id), so Mollie hands back the payment the lost response made.
			return $this->indeterminate( 'mollie_unanswered', $e->getMessage() );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			// Mollie refused the create, so no payment exists: a 4xx ends the leg and the client shows Mollie's
			// message. Always 400: a client reads Mollie's own 401 or 403 as a lost register session.
			return self::provider_error( $e->getMessage(), 'mollie_api_error', in_array( $e->getCode(), self::REFUSED_STATUSES, true ) ? 400 : 502 );
		}
	}

	public function fetch( string $ref ) {
		try {
			return self::normalize( $this->client->get_payment( $ref ) );
		} catch ( MollieUnansweredException $e ) {
			return $this->indeterminate( 'mollie_unanswered', $e->getMessage() ); // Nothing observed; the next poll asks again.
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			return self::provider_error( $e->getMessage() );
		}
	}

	/** Pure projection of Mollie's observation, not a ledger transition. */
	public static function normalize( array $payment ): array {
		$statuses = array( 'open' => 'pending', 'pending' => 'in_progress', 'authorized' => 'in_progress', 'paid' => 'completed', 'canceled' => 'cancelled', 'expired' => 'expired', 'failed' => 'failed' );
		$status = $payment['status'] ?? '';
		$result = array(
			'status' => $statuses[ $status ] ?? 'failed',
			'amount' => $payment['amount']['value'] ?? null,
			'currency' => $payment['amount']['currency'] ?? null,
			// `transaction_id` is what Free copies into the order's transaction id on capture, as the
			// old panel did, so refunds and "Payment via" read the same Mollie payment id.
			'provider_refs' => array( 'mollie_payment' => $payment['id'], 'transaction_id' => $payment['id'], 'mollie_mode' => $payment['mode'] ?? null ),
			'receipt' => self::receipt( $payment ),
		);
		if ( isset( $payment['details']['terminalId'] ) ) { $result['provider_refs']['reader'] = $payment['details']['terminalId']; }
		if ( 'failed' === $result['status'] ) {
			$result['failure_reason'] = 'failed' === $status ? ( $payment['statusReason']['code'] ?? $payment['details']['failureReason'] ?? 'provider_error' ) : 'provider_error';
		}
		return $result;
	}

	private static function receipt( array $payment ): array {
		$details = $payment['details'] ?? array();
		return array_filter( array(
			'card_label' => $details['cardLabel'] ?? null,
			'card_last4' => $details['cardNumber'] ?? null,
			'card_country' => $details['cardCountryCode'] ?? null,
			'card_audience' => $details['cardAudience'] ?? null,
			'card_funding' => $details['cardFunding'] ?? null,
			'auth_code' => $details['receipt']['authorizationCode'] ?? null,
			'read_method' => $details['receipt']['cardReadMethod'] ?? null,
			'verification' => $details['receipt']['cardVerificationMethod'] ?? null,
			'mollie_payment' => $payment['id'] ?? null,
		), static function ( $value ) { return is_string( $value ) && '' !== $value; } );
	}

	public function cancel( string $ref ) {
		try {
			$payment = $this->client->get_payment( $ref );
			$status = $payment['status'] ?? '';
			if ( in_array( $status, array( 'paid', 'authorized' ), true ) ) { return 'requested'; }
			if ( in_array( $status, array( 'canceled', 'expired', 'failed' ), true ) ) { return 'final'; }
			if ( isset( $payment['isCancelable'] ) && ! $payment['isCancelable'] ) { return 'requested'; }
			try {
				$this->client->cancel_payment( $ref );
			} catch ( RuntimeException | InvalidArgumentException $e ) { /* Completion race: only the re-read can confirm no capture. */ }
			$payment = $this->client->get_payment( $ref );
			return in_array( $payment['status'] ?? '', array( 'canceled', 'expired', 'failed' ), true ) ? 'final' : 'requested';
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			return self::provider_error( $e->getMessage() );
		}
	}

	public function refund( array $row, int $refund_id, string $amount ) {
		try {
			$refund = wc_get_order( $refund_id );
			// A historical webview row (refunded by its transaction reference) names no order; the
			// refund record does.
			$order = wc_get_order( (int) ( $row['order_id'] ?? ( $refund ? $refund->get_parent_id() : 0 ) ) );
			if ( ! $order || ! $refund ) { return new \WP_Error( 'wcpos_refund_not_found', __( 'Order or refund not found.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 404 ) ); }
			// The leg's own action, or, for a historical webview row, the Mollie payment id Free kept as
			// the transaction reference.
			$payment_id = (string) ( $row['provider_refs']['action'] ?? $row['provider_refs']['transaction_id'] ?? '' );
			if ( '' === $payment_id ) { return self::provider_error( __( 'No Mollie payment found for refund.', 'mollie-terminal-for-woocommerce' ), 'missing_payment_ref' ); }
			$result = ( new RefundReconciler( $this->client ) )->refund( $order, $refund, $amount, (string) $refund->get_reason(), $payment_id );
			return array( 'status' => RefundReconciler::pro_status( (string) $result['mollie_status'] ), 'provider_ref' => $result['refund_id'] ?: null );
		} catch ( MollieRefundPostUnansweredException $e ) {
			// The POST itself went unanswered: the refund may exist. An error here would make
			// WooCommerce delete the refund record, and a later refund would be a new record Mollie's
			// metadata cannot be matched to: a second refund. So the record stands as pending, the
			// order says so, and the reconciler's own ask finds the refund Mollie made by its attempt
			// id (the Idempotency-Key) or makes it under that same id.
			Logger::log( 'Mollie did not answer a refund POST; the refund record stays pending and is checked again.', array( 'refund_id' => $refund_id, 'message' => $e->getMessage() ), 'warning' );
			RefundReconciler::unanswered_post( $order, $refund_id, '' !== $e->payment_id ? $e->payment_id : $payment_id, $amount );
			return array( 'status' => 'pending', 'provider_ref' => null );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			// A read Mollie did not answer, or a refusal: nothing was created, and the merchant sees it.
			return self::provider_error( $e->getMessage() );
		}
	}

	/**
	 * Pro's refund sweep asking about an allocation that was answered pending. Every Mollie refund
	 * starts queued, so this is the path that moves Pro's ledger from pending to refunded (or
	 * failed) once Mollie has processed it. A refund the record cannot name yet (the POST went
	 * unanswered) is looked for by its metadata, and the reference is handed back while still
	 * pending so the sweep can keep it.
	 *
	 * @param array $row        Ledger row, or Pro's stand-in for a historical sale.
	 * @param array $allocation The pending allocation: id (refund record), amount, status, provider_ref.
	 * @return array|\WP_Error
	 */
	public function fetch_refund( array $row, array $allocation ) {
		$refund = wc_get_order( (int) ( $allocation['id'] ?? 0 ) );
		if ( ! $refund ) { return new \WP_Error( 'wcpos_refund_not_found', __( 'Order or refund not found.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 404 ) ); }
		$payment_id = (string) ( $row['provider_refs']['action'] ?? $row['provider_refs']['transaction_id'] ?? '' );
		if ( '' === $payment_id ) { return self::provider_error( __( 'No Mollie payment found for refund.', 'mollie-terminal-for-woocommerce' ), 'missing_payment_ref' ); }
		try {
			// Under the same lock as the refund and its scheduled ask, which write the same record;
			// one of them holding it is not an answer from Mollie, so the sweep asks again next run.
			// The record is read again inside the lock, so a write the ask made is seen.
			$result = \WCPOS\WooCommercePOS\MollieTerminal\PaymentLock::with_lock( (int) $refund->get_parent_id(), 'refund', function () use ( $refund, $payment_id, $allocation ) {
				$fresh = wc_get_order( $refund->get_id() );
				return ( new RefundReconciler( $this->client ) )->read( $fresh ? $fresh : $refund, $payment_id, (string) ( $allocation['provider_ref'] ?? '' ) );
			} );
		} catch ( \WCPOS\WooCommercePOS\MollieTerminal\PaymentLockHeldException | \WCPOS\WooCommercePOS\MollieTerminal\PaymentLockErrorException $e ) {
			return $this->indeterminate( 'mollie_refund_locked', $e->getMessage() );
		} catch ( MollieUnansweredException $e ) {
			return $this->indeterminate( 'mollie_unanswered', $e->getMessage() );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			// A read Mollie refused (a key it rejects, a refund it cannot show under it) proves
			// nothing about the refund: the question stays open.
			return self::provider_error( $e->getMessage() );
		}
		if ( null === $result ) { return array( 'status' => 'pending', 'provider_ref' => null ); }
		return array( 'status' => RefundReconciler::pro_status( (string) $result['mollie_status'] ), 'provider_ref' => $result['refund_id'] ?: null );
	}

	public function verify_webhook( \WP_REST_Request $request ) {
		$id = (string) $request->get_param( 'id' );
		if ( ! preg_match( '/^tr_[A-Za-z0-9]+$/', $id ) ) { return new \WP_Error( 'mollie_webhook_invalid_id', __( 'Invalid Mollie payment ID.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 400 ) ); }
		// An attempt Pro adopted from the old panel carries no ledger id in its metadata; Pro's
		// adoption record names its row. A local read, before any call to Mollie.
		$adopted = function_exists( 'wcpos_pro_payment_id_for_action' ) ? wcpos_pro_payment_id_for_action( $this->provider(), $id ) : null;
		try {
			// The authenticated fetch, not the posted body, is the payment evidence.
			$payment = $this->client->get_payment( $id );
		} catch ( MollieNotFoundException $e ) {
			// A forged or foreign id: this key sees no such payment, and nothing is settled.
			return new \WP_Error( 'mollie_webhook_unknown_payment', __( 'Unknown POS payment.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 404 ) );
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			return self::provider_error( $e->getMessage() );
		}
		if ( ( $payment['mode'] ?? null ) !== $this->settings->mode() ) { return new \WP_Error( 'mollie_webhook_mode_mismatch', __( 'Mollie payment mode mismatch.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 403 ) ); }
		$payment_id = null !== $adopted ? $adopted : ( $payment['metadata']['wcpos_payment_id'] ?? '' );
		if ( ! is_string( $payment_id ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $payment_id ) ) { return new \WP_Error( 'mollie_webhook_unknown_payment', __( 'Unknown POS payment.', 'mollie-terminal-for-woocommerce' ), array( 'status' => 404 ) ); }
		return array( 'payment_id' => strtolower( $payment_id ), 'patch' => self::webhook_patch( $payment ) );
	}

	/** Non-money outcomes belong to polling, which knows whether a void was requested. */
	public static function webhook_patch( array $payment ): array {
		$patch = array( 'event_id' => $payment['id'] . ':' . $payment['status'] );
		if ( 'paid' === $payment['status'] ) {
			// Settlement replaces the row's refs with the patch's, so a capture carries the complete
			// set: the action and reader Pro keeps, and the transaction id Free copies onto the
			// order, which a leg settled by webhook before any poll would otherwise lack.
			$patch += array( 'status' => 'captured', 'amount' => $payment['amount']['value'] ?? null, 'currency' => $payment['amount']['currency'] ?? null, 'provider_refs' => array( 'action' => $payment['id'] ) + self::normalize( $payment )['provider_refs'], 'receipt' => self::receipt( $payment ) );
		}
		return $patch;
	}

	public static function webhook_url(): string { return add_query_arg( 'provider', 'mollie', rest_url( 'wcpos/v2/payments/webhook' ) ); }

	private static function provider_error( string $message, string $code = 'mollie_api_error', int $status = 502 ): \WP_Error {
		return new \WP_Error( 'wcpos_provider_error', $message, array( 'status' => $status, 'detail' => array( 'code' => $code, 'message' => $message ) ) );
	}
}
