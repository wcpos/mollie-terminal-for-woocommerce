<?php
namespace WCPOS\WooCommercePOS\MollieTerminal\Services;

use RuntimeException;
use WCPOS\WooCommercePOS\MollieTerminal\Legacy_Adoption;
use WCPOS\WooCommercePOS\MollieTerminal\Logger;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentAttempt;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentCleanup;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentLock;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentReconciler;
use WCPOS\WooCommercePOS\MollieTerminal\Settings;
use WCPOS\WooCommercePOS\MollieTerminal\Utils\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;

/** A start refused before anything was created (the till took the sale): the panel gets a 409, not a 500. */
class StartRefusedException extends RuntimeException {}

class MolliePaymentService {
	private $client;
	private $settings;
	private $terminals;
	private $reconciler;

	public function __construct( MollieApiClient $client, Settings $settings, ?TerminalService $terminals = null, ?PaymentReconciler $reconciler = null ) {
		$this->client = $client;
		$this->settings = $settings;
		$this->terminals = $terminals ?: new TerminalService( $client, $settings );
		$this->reconciler = $reconciler ?: new PaymentReconciler( $settings );
	}

	public function start_payment_for_order( $order, string $terminal_id = '' ): array {
		$terminal_id = $terminal_id ?: $this->settings->default_terminal_id();
		return $this->start_attempt( $order, 'pointofsale', $terminal_id, function () use ( $order, $terminal_id ) {
			$this->terminals->validate_terminal( $terminal_id );
			$amount = Money::to_mollie_value( $order->get_total(), $order->get_currency() );
			return array(
				'amount' => array( 'currency' => $order->get_currency(), 'value' => $amount ),
				'description' => sprintf( 'Order #%s', $order->get_order_number() ),
				'method' => 'pointofsale',
				'terminalId' => $terminal_id,
				'redirectUrl' => $order->get_checkout_order_received_url(),
				'webhookUrl' => $this->settings->webhook_url(),
				'metadata' => array( 'order_id' => (string) $order->get_id(), 'terminal_id' => $terminal_id ),
			);
		} );
	}

	public function start_qr_payment_for_order( $order, string $method ): array {
		return $this->start_attempt( $order, $method, '', function () use ( $order, $method ) {
			$amount = Money::to_mollie_value( $order->get_total(), $order->get_currency() );
			return array(
				'amount' => array( 'currency' => $order->get_currency(), 'value' => $amount ),
				'description' => sprintf( 'Order #%s', $order->get_order_number() ),
				'method' => $method,
				'redirectUrl' => $order->get_checkout_order_received_url(),
				'webhookUrl' => $this->settings->webhook_url(),
				'metadata' => array( 'order_id' => (string) $order->get_id(), 'channel' => 'qr' ),
			);
		}, array( 'details.qrCode' ) );
	}

	private function start_attempt( $order, string $method, string $terminal_id, callable $build_payload, array $include = array() ): array {
		return PaymentLock::with_lock( (int) $order->get_id(), 'create_payment', function () use ( $order, $method, $terminal_id, $build_payload, $include ) {
			if ( $order->is_paid() ) {
				Logger::log( 'Mollie terminal payment start skipped because order is already paid.', array( 'order_id' => (int) $order->get_id() ), 'info' );
				return array( 'status' => 'already_paid' );
			}
			$current = PaymentAttempt::current( $order );
			if ( $current && ! empty( $current['payment_id'] ) ) {
				$current_include = PaymentAttempt::is_qr_method( $current['method'] ) ? array( 'details.qrCode' ) : array();
				$remote = $this->client->get_payment( $current['payment_id'], $current_include );
				$result = $this->reconciler->reconcile( $order, $remote, 'create_reuse' );
				$status = $result['payment_status'] ?? $result['status'] ?? '';
				// The reused attempt may belong to the other channel than the one
				// the cashier just picked; tell the panel which one it is.
				$reused = array( 'reused' => true, 'method' => $current['method'], 'channel' => PaymentAttempt::is_qr_method( $current['method'] ) ? 'qr' : 'terminal' );
				if ( in_array( $status, array( 'open', 'pending', 'authorized', 'paid' ), true ) ) {
					Logger::log( 'Reusing active Mollie terminal payment.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'], 'status' => $status ), 'info' );
					return $this->with_qr_code( array_merge( $result, $reused, array( 'payment' => $remote ) ), $remote );
				}
				if ( ! PaymentAttempt::is_final_unpaid( (string) $status ) ) {
					Logger::log( 'Reusing non-final Mollie terminal payment state.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'], 'status' => $status ), 'info' );
					return array_merge( $result, $reused );
				}
			}
			$create = function () use ( $order, $method, $terminal_id, $build_payload, $include ) {
				$payload = $build_payload();
				Logger::log( 'Creating Mollie payment.', array( 'order_id' => (int) $order->get_id(), 'terminal_id' => $terminal_id, 'method' => $method, 'amount' => $payload['amount']['value'] ?? '', 'currency' => $order->get_currency() ), 'info' );
				$payment = $this->client->create_payment( $payload, $include );
				PaymentAttempt::record_new( $order, $payment, $terminal_id, $this->settings->mode(), $method );
				Logger::log( 'Mollie terminal payment created.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => PaymentAttempt::payment_id( $payment ), 'status' => PaymentAttempt::payment_status( $payment ), 'terminal_id' => $terminal_id ), 'success' );
				return $this->with_qr_code( array( 'status' => 'created', 'payment' => $payment, 'method' => $method, 'channel' => PaymentAttempt::is_qr_method( $method ) ? 'qr' : 'terminal' ), $payment );
			};
			// The till may have taken this sale since the AJAX check (Pro's leg, a tender): a new payment
			// is created only while Free's ledger holds no live row, read fresh under Free's order lock,
			// the lock Pro holds while it creates its own Mollie payment. Without Free's ledger there is
			// no till to collide with. A busy lock refuses too: the cashier tries again.
			if ( ! class_exists( '\WCPOS\WooCommercePOS\Payments\Contract\Ledger' ) ) {
				return $create();
			}
			$result = Legacy_Adoption::with_order_lock( (int) $order->get_id(), function () use ( $order, $create ) {
				if ( Legacy_Adoption::has_live_row( Ledger::instance()->fresh( (int) $order->get_id() ) ) ) {
					throw new StartRefusedException( Legacy_Adoption::till_message() );
				}
				return $create();
			} );
			if ( is_wp_error( $result ) ) {
				throw new StartRefusedException( $result->get_error_message() );
			}
			return $result;
		} );
	}

	public static function qr_code_from_payment( array $payment ): ?array {
		if ( 'open' !== ( $payment['status'] ?? '' ) || ! is_array( $payment['details']['qrCode'] ?? null ) ) { return null; }
		$qr = $payment['details']['qrCode'];
		$src = trim( (string) ( $qr['src'] ?? '' ) );
		if ( 0 !== strpos( $src, 'data:image/' ) && 0 !== strpos( $src, 'https://' ) ) { return null; }
		return array( 'src' => $src, 'width' => (int) ( $qr['width'] ?? 0 ), 'height' => (int) ( $qr['height'] ?? 0 ) );
	}

	private function with_qr_code( array $result, array $payment ): array {
		$qr_code = self::qr_code_from_payment( $payment );
		if ( $qr_code ) { $result['qr_code'] = $qr_code; }
		return $result;
	}

	public function poll_order( $order, string $source = 'poll' ): array {
		$current = PaymentAttempt::current( $order );
		if ( ! $current ) {
			Logger::log( 'Mollie terminal poll skipped because no payment attempt exists.', array( 'order_id' => (int) $order->get_id() ), 'info' );
			return array( 'status' => 'idle' );
		}
		$status = (string) ( $current['status'] ?? '' );
		// A completion that died after saving the attempt as paid, before
		// payment_complete(), leaves a paid attempt on an unpaid order: ask Mollie
		// again and reconcile, so the poll completes it rather than echo "paid".
		// A paid attempt that failed verification is verified again the same way.
		if ( PaymentAttempt::is_non_final( $status ) || ( PaymentAttempt::reported_paid( $status ) && ! $order->is_paid() ) ) {
			Logger::log( 'Polling Mollie terminal payment.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'] ?? '' ), 'info' );
			$include = PaymentAttempt::is_qr_method( $current['method'] ) ? array( 'details.qrCode' ) : array();
			$payment = $this->client->get_payment( $current['payment_id'], $include );
			$result = $this->reconciler->reconcile( $order, $payment, $source );
			$result = $this->with_qr_code( $result, $payment );
		} else {
			// The panel knows verification_failed, not the stored paid_unverified.
			$result = array( 'status' => PaymentAttempt::STATUS_PAID_UNVERIFIED === $status ? 'verification_failed' : $status );
		}
		Logger::log( 'Mollie terminal poll completed.', array( 'order_id' => (int) $order->get_id(), 'status' => $result['status'] ?? '' ), 'info' );
		$created = strtotime( $current['created_at'] ?? '' );
		if ( $created && time() - $created > 60 && in_array( $result['status'] ?? '', array( 'open', 'pending' ), true ) ) {
			$result['message'] = __( 'Still waiting; refresh terminal status or cancel/retry.', 'mollie-terminal-for-woocommerce' );
		}
		return $result;
	}

	/**
	 * @param string $only_payment_id Set by the cleanup retry: the order is re-read
	 *                                under the lock and the cancel proceeds only if
	 *                                the order is still non-payable and this is still
	 *                                its current payment, so a payment the cashier
	 *                                resumed or replaced in the meantime is not canceled.
	 */
	public function cancel_order_payment( $order, string $only_payment_id = '' ): array {
		return PaymentLock::with_lock( (int) $order->get_id(), 'cancel_payment', function () use ( $order, $only_payment_id ) {
			if ( '' !== $only_payment_id ) {
				$order = Ledger::instance()->fresh( (int) $order->get_id() );
				if ( ! in_array( (string) $order->get_status(), PaymentCleanup::NON_PAYABLE, true ) ) {
					Logger::log( 'Mollie terminal cancel skipped: the order is payable again.', array( 'order_id' => (int) $order->get_id(), 'status' => (string) $order->get_status() ), 'info' );
					return array( 'status' => 'skipped' );
				}
			}
			$current = PaymentAttempt::current( $order );
			if ( ! $current ) {
				Logger::log( 'Mollie terminal cancel skipped because no payment attempt exists.', array( 'order_id' => (int) $order->get_id() ), 'info' );
				return array( 'status' => 'idle' );
			}
			if ( '' !== $only_payment_id && (string) ( $current['payment_id'] ?? '' ) !== $only_payment_id ) {
				Logger::log( 'Mollie terminal cancel skipped: the order now has a different current payment.', array( 'order_id' => (int) $order->get_id(), 'expected' => $only_payment_id, 'current' => $current['payment_id'] ?? '' ), 'info' );
				return array( 'status' => 'skipped' );
			}
			Logger::log( 'Canceling Mollie terminal payment.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'] ?? '' ), 'info' );
			$payment = $this->client->get_payment( $current['payment_id'] );
			if ( ! PaymentAttempt::is_non_final( (string) ( $payment['status'] ?? '' ) ) ) {
				Logger::log( 'Mollie terminal cancel reconciled final payment state.', array( 'order_id' => (int) $order->get_id(), 'status' => $payment['status'] ?? '' ), 'info' );
				return $this->reconciler->reconcile( $order, $payment, 'cancel' );
			}
			// The payment is still open. Ask Mollie to cancel it when it allows
			// that (a payment already dispatched to and accepted by a terminal
			// reports isCancelable = false).
			$cancelable = ! isset( $payment['isCancelable'] ) || $payment['isCancelable'];
			if ( $cancelable ) {
				try { $this->client->cancel_payment( $current['payment_id'] ); } catch ( RuntimeException $e ) { /* completion race or transient failure: re-fetch below */ }
				$payment = $this->client->get_payment( $current['payment_id'] );
			}
			if ( ! PaymentAttempt::is_non_final( (string) ( $payment['status'] ?? '' ) ) ) {
				Logger::log( 'Mollie terminal cancel request completed.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'] ?? '', 'status' => $payment['status'] ?? '' ), 'success' );
				return $this->reconciler->reconcile( $order, $payment, 'cancel' );
			}
			// Mollie will not (or cannot yet) cancel — most often an unresponsive
			// or powered-off terminal holding the payment open. Detach the attempt
			// locally so the cashier regains control and can start a fresh payment
			// or choose another method; the webhook and the stale-payment sweep
			// reconcile the lingering Mollie payment.
			if ( ! PaymentAttempt::abandon_current( $order ) ) {
				// The abandoned list is busy (another request is finishing an earlier
				// set-aside payment on this order). Keep the current pointer so the
				// payment stays visible to the sweep; the cashier cancels again.
				Logger::log( 'Mollie terminal payment not abandoned: the order is busy.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'] ?? '' ), 'warning' );
				throw new RuntimeException( __( 'Another Mollie Terminal operation is finishing on this order. Try cancelling again in a moment.', 'mollie-terminal-for-woocommerce' ) );
			}
			$order->add_order_note( __( 'Mollie Terminal: payment could not be canceled (terminal unresponsive); attempt abandoned locally and left for automatic cleanup.', 'mollie-terminal-for-woocommerce' ) );
			$order->save();
			Logger::log( 'Mollie terminal payment abandoned locally; still open at Mollie.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $current['payment_id'] ?? '', 'status' => $payment['status'] ?? '' ), 'warning' );
			return array( 'status' => 'abandoned', 'message' => __( 'The terminal did not respond, so the payment was set aside. Start a new payment or choose another method.', 'mollie-terminal-for-woocommerce' ) );
		} );
	}

	/**
	 * Resolve payments that were detached from the order while still open at Mollie.
	 *
	 * cancel_order_payment() clears the current-attempt pointer so the cashier
	 * regains control, but the payment can still be open on the Mollie side. Those
	 * IDs are parked in order meta and retried here by the stale-payment sweep:
	 * cancel what Mollie will cancel, and complete the order when the terminal
	 * turns out to have approved the payment after all. Returns a
	 * payment_id => outcome map. Uses its own lock so it can run alongside (not
	 * inside) cancel_order_payment.
	 */
	public function cancel_abandoned_payments( $order ): array {
		$payment_ids = PaymentAttempt::abandoned( $order );
		if ( empty( $payment_ids ) ) { return array(); }
		return PaymentLock::with_lock( (int) $order->get_id(), 'cancel_abandoned', function () use ( $order, $payment_ids ) {
			$results = array();
			foreach ( $payment_ids as $payment_id ) {
				// An interrupted set-aside can leave one open payment both current and abandoned;
				// adopted by WooCommerce POS as the current attempt, it is the POS's leg and leaves
				// this list without a call to Mollie.
				if ( Legacy_Adoption::owned_by_pro( $order, $payment_id ) ) {
					PaymentAttempt::forget_abandoned( $order, $payment_id );
					$results[ $payment_id ] = 'adopted';
					continue;
				}
				try {
					$results[ $payment_id ] = $this->resolve_abandoned_payment( $order, $payment_id );
				} catch ( RuntimeException $e ) {
					Logger::log( 'Could not resolve abandoned Mollie terminal payment: ' . $e->getMessage(), array( 'order_id' => (int) $order->get_id(), 'payment_id' => $payment_id ), 'error' );
					$results[ $payment_id ] = 'error';
				}
				// reconcile() saves a paid result on a re-read copy, not on $order (#21).
				// Carry the database's version forward so a later payment's save cannot
				// write back stale attempt history and abandoned IDs, resurrecting a paid one (#27).
				$order = Ledger::instance()->fresh( (int) $order->get_id() );
			}
			return $results;
		} );
	}

	private function resolve_abandoned_payment( $order, string $payment_id ): string {
		$payment = $this->client->get_payment( $payment_id );
		$status = PaymentAttempt::payment_status( $payment );
		if ( ! PaymentAttempt::is_final( $status ) ) {
			// Still holding the terminal hostage: only Mollie can tell us whether it
			// has given up on it yet.
			if ( isset( $payment['isCancelable'] ) && ! $payment['isCancelable'] ) {
				Logger::log( 'Abandoned Mollie terminal payment is still open and not cancelable; retrying on the next sweep.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $payment_id, 'status' => $status ), 'warning' );
				return 'still_open';
			}
			try { $this->client->cancel_payment( $payment_id ); } catch ( RuntimeException $e ) { /* completion race or transient failure: re-fetch below */ }
			$payment = $this->client->get_payment( $payment_id );
			$status = PaymentAttempt::payment_status( $payment );
		}
		if ( ! PaymentAttempt::is_final( $status ) ) { return 'still_open'; }
		// reconcile() completes the order when the payment turns out paid, and
		// drops the ID from the abandoned list now that it is final.
		$this->reconciler->reconcile( $order, $payment, 'abandoned_sweep' );
		Logger::log( 'Abandoned Mollie terminal payment resolved.', array( 'order_id' => (int) $order->get_id(), 'payment_id' => $payment_id, 'status' => $status ), 'success' );
		return $status;
	}
}
