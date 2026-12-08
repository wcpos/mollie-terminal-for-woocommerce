<?php
// Regression #21: webhook and poll can complete one Mollie payment twice,
// reducing stock twice. Both requests load the unpaid order before either
// reconciles, so the second request still holds an unpaid in-memory copy
// after the first has paid the database row. Completion must use fresh state.
// Completion is Pro's host step (stubs/complete-order.php): under Free's order lock, on a storage read,
// after its paid check. Its cache handling is Pro's and Free's (Pro's Test_Order_Completion runs it
// against real WooCommerce in both storages), so here every read is a storage read; what this script
// pins is the outcome of each path.
function expect( $condition, $message = 'expectation failed' ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
class NoopWooLoggerForRace { public function log( $level, $message, $context = array() ) {} }
function wc_get_logger() { return new NoopWooLoggerForRace(); }

require_once __DIR__ . '/support/fake-wpdb.php';
require_once __DIR__ . '/stubs/complete-order.php';
require_once __DIR__ . '/../../includes/PaymentLock.php';
require_once __DIR__ . '/../../includes/Logger.php';
require_once __DIR__ . '/../../includes/Settings.php';
require_once __DIR__ . '/../../includes/Utils/Money.php';
require_once __DIR__ . '/../../includes/PaymentAttempt.php';
require_once __DIR__ . '/../../includes/PaymentReconciler.php';
require_once __DIR__ . '/../../includes/Services/MollieApiClient.php';
require_once __DIR__ . '/../../includes/Services/TerminalService.php';
require_once __DIR__ . '/../../includes/Services/MolliePaymentService.php';
require_once __DIR__ . '/../../includes/Legacy_Adoption.php';
require_once __DIR__ . '/../../includes/PaymentSweeper.php';

use WCPOS\WooCommercePOS\MollieTerminal\PaymentAttempt;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentLock;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentReconciler;
use WCPOS\WooCommercePOS\MollieTerminal\PaymentSweeper;
use WCPOS\WooCommercePOS\MollieTerminal\Settings;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieApiClient;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MolliePaymentService;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;

class FakeRaceClient extends MollieApiClient {
	public $payment;
	public $gets = 0;
	public function __construct( array $payment ) { $this->payment = $payment; }
	public function get_payment( string $payment_id, array $include = array() ): array { $this->gets++; return $this->payment; }
}

class FakeRaceOrder {
	private $row;
	private $changed_fields = array();
	private $changed_meta = array();

	public function __construct( array $row ) { $this->row = $row; }
	public function get_id() { return 38029; }
	public function get_total() { return '45.00'; }
	public function get_currency() { return 'EUR'; }
	public function get_meta( $key ) { return $this->row['meta'][ $key ] ?? ''; }
	public function get_transaction_id() { return $this->row['transaction_id']; }
	public function get_payment_method() { return $this->row['payment_method']; }
	public function get_payment_method_title() { return $this->row['payment_method_title']; }
	public function is_paid() { return in_array( $this->row['status'], array( 'processing', 'completed' ), true ); }
	public function get_status() { return $this->row['status']; }
	public function has_status( $statuses ) { return in_array( $this->row['status'], (array) $statuses, true ); }

	public function update_meta_data( $key, $value ) {
		if ( ! array_key_exists( $key, $this->row['meta'] ) || $this->row['meta'][ $key ] !== $value ) {
			$this->row['meta'][ $key ] = $value;
			$this->changed_meta[ $key ] = true;
		}
	}

	public function delete_meta_data( $key ) {
		if ( array_key_exists( $key, $this->row['meta'] ) ) {
			unset( $this->row['meta'][ $key ] );
			$this->changed_meta[ $key ] = true;
		}
	}

	public function set_transaction_id( $id ) {
		if ( $this->row['transaction_id'] !== $id ) {
			$this->row['transaction_id'] = $id;
			$this->changed_fields['transaction_id'] = true;
		}
	}

	public function set_payment_method( $method ) {
		if ( $this->row['payment_method'] !== $method ) {
			$this->row['payment_method'] = $method;
			$this->changed_fields['payment_method'] = true;
		}
	}

	public function set_payment_method_title( $title ) {
		if ( $this->row['payment_method_title'] !== $title ) {
			$this->row['payment_method_title'] = $title;
			$this->changed_fields['payment_method_title'] = true;
		}
	}

	public function add_order_note( $note ) { $GLOBALS['mtfwc_order_notes'][] = $note; }

	public function save() {
		$GLOBALS['mtfwc_saves']++;
		if ( ! empty( $GLOBALS['mtfwc_on_save'] ) ) { ( $GLOBALS['mtfwc_on_save'] )(); }
		// WC_Data persists changes, not the entire stale snapshot; notes are immediate.
		foreach ( $this->changed_fields as $field => $changed ) {
			$GLOBALS['mtfwc_order_rows'][ $this->get_id() ][ $field ] = $this->row[ $field ];
		}
		foreach ( $this->changed_meta as $key => $changed ) {
			if ( array_key_exists( $key, $this->row['meta'] ) ) {
				$GLOBALS['mtfwc_order_rows'][ $this->get_id() ]['meta'][ $key ] = $this->row['meta'][ $key ];
			} else {
				unset( $GLOBALS['mtfwc_order_rows'][ $this->get_id() ]['meta'][ $key ] );
			}
		}
		$this->changed_fields = array();
		$this->changed_meta = array();
	}

	public function payment_complete( $transaction_id ) {
		expect( Order_Lock::$held, 'completion must hold Free\'s order lock' );
		if ( $GLOBALS['mtfwc_throw_completion'] ) {
			$GLOBALS['mtfwc_throw_completion'] = false;
			throw new RuntimeException( 'completion failed' );
		}
		if ( $GLOBALS['mtfwc_during_completion'] ) {
			$during = $GLOBALS['mtfwc_during_completion'];
			$GLOBALS['mtfwc_during_completion'] = null;
			$during();
		}
		// WooCommerce: only from a status in woocommerce_valid_order_statuses_for_payment_complete.
		if ( ! in_array( $this->row['status'], array( 'pending', 'failed', 'on-hold', 'cancelled' ), true ) ) { return true; }
		$this->row['status'] = 'processing';
		$this->changed_fields['status'] = true;
		$this->set_transaction_id( $transaction_id );
		// Stand in for wc_maybe_reduce_stock_levels on woocommerce_payment_complete:
		// its stock guard is also read-then-write across requests.
		$GLOBALS['mtfwc_stock_reductions']++;
		$GLOBALS['mtfwc_payment_complete_calls']++;
		$this->save();
		return true;
	}
}

// Every read is a storage read: a copy a test holds stays as it was loaded.
function wc_get_order( $id ) {
	if ( ! isset( $GLOBALS['mtfwc_order_rows'][ $id ] ) ) { return false; }
	return new FakeRaceOrder( $GLOBALS['mtfwc_order_rows'][ $id ] );
}

function reset_race_order() {
	$GLOBALS['mtfwc_order_rows'] = array(
		38029 => array(
			'status' => 'pending',
			'transaction_id' => '',
			'payment_method' => '',
			'payment_method_title' => '',
			'meta' => array(
				PaymentAttempt::META_CURRENT_PAYMENT_ID => 'tr_7urSttWjQiFgHYcNHfYXJ',
				PaymentAttempt::META_CURRENT_PAYMENT_STATUS => 'open',
				PaymentAttempt::META_CURRENT_PAYMENT_METHOD => 'pointofsale',
			),
		),
	);
	$GLOBALS['mtfwc_order_notes'] = array();
	$GLOBALS['mtfwc_stock_reductions'] = 0;
	$GLOBALS['mtfwc_payment_complete_calls'] = 0;
	$GLOBALS['mtfwc_saves'] = 0;
	$GLOBALS['mtfwc_throw_completion'] = false;
	Order_Lock::$refuse = array();
	Order_Lock::$held = false;
	$GLOBALS['mtfwc_during_completion'] = null;
	$GLOBALS['mtfwc_on_save'] = null;
}

$payment = array(
	'id' => 'tr_7urSttWjQiFgHYcNHfYXJ',
	'status' => 'paid',
	'method' => 'pointofsale',
	'mode' => 'live',
	'amount' => array( 'value' => '45.00', 'currency' => 'EUR' ),
	'metadata' => array( 'order_id' => '38029' ),
);
$reconciler = new PaymentReconciler( new Settings( array( 'mode' => 'live' ) ) );

// Scenario 1: webhook and poll load their copies while the same order is unpaid.
reset_race_order();
$webhook_copy = wc_get_order( 38029 );
$poll_copy = wc_get_order( 38029 );
$webhook_result = $reconciler->reconcile( $webhook_copy, $payment, 'webhook' );
expect( 'paid' === ( $webhook_result['status'] ?? '' ), 'the webhook must reconcile the paid payment successfully' );
$poll_result = $reconciler->reconcile( $poll_copy, $payment, 'poll' );
expect( 'paid' === ( $poll_result['status'] ?? '' ), 'the poll must reconcile the same paid payment successfully' );
// Check stock first so the unfixed code fails on the merchant-visible regression.
expect( 1 === $GLOBALS['mtfwc_stock_reductions'], 'a paid payment reconciled by webhook and poll must reduce stock once (reduced ' . $GLOBALS['mtfwc_stock_reductions'] . ' times)' );
expect( 1 === $GLOBALS['mtfwc_payment_complete_calls'], 'webhook and poll must complete payment once (completed ' . $GLOBALS['mtfwc_payment_complete_calls'] . ' times)' );
expect( true === ( $poll_result['idempotent'] ?? false ), 'the poll using a stale unpaid copy must report idempotent completion' );
expect( $payment['id'] === $GLOBALS['mtfwc_order_rows'][38029]['transaction_id'], 'the order must retain the Mollie payment transaction ID' );
expect( 'processing' === $GLOBALS['mtfwc_order_rows'][38029]['status'], 'the paid order must remain processing' );
$completion_notes = array_filter( $GLOBALS['mtfwc_order_notes'], function ( $note ) {
	return false !== strpos( $note, 'Mollie Terminal payment completed via' );
} );
expect( 1 === count( $completion_notes ), 'webhook and poll must write exactly one payment completion note (wrote ' . count( $completion_notes ) . ')' );
expect( 'mollie_terminal_for_woocommerce' === $GLOBALS['mtfwc_order_rows'][38029]['payment_method'] && 'Mollie Terminal' === $GLOBALS['mtfwc_order_rows'][38029]['payment_method_title'], 'the completed order is claimed for the Mollie gateway' );
expect( array( 38029, 'mollie_terminal_for_woocommerce', 'Mollie Terminal', $payment['id'] ) === $GLOBALS['host_calls'][0], 'the host step gets the order, the gateway, its title and the Mollie payment id' );

// Scenario 2: another transaction paid the order after this request loaded it.
reset_race_order();
$stale = wc_get_order( 38029 );
$GLOBALS['mtfwc_order_rows'][38029]['status'] = 'processing';
$GLOBALS['mtfwc_order_rows'][38029]['transaction_id'] = 'tr_otherPayment';
$conflict_result = $reconciler->reconcile( $stale, $payment, 'poll' );
expect( 'conflict' === ( $conflict_result['status'] ?? '' ), 'a stale copy of an order paid by another transaction must report conflict' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'], 'a conflicting payment must not call payment_complete()' );
expect( 0 === $GLOBALS['mtfwc_stock_reductions'], 'a conflicting payment must not reduce stock' );
expect( 'tr_otherPayment' === $GLOBALS['mtfwc_order_rows'][38029]['transaction_id'], 'a conflicting payment must not overwrite the other transaction ID' );

// Scenario 3: Free's order lock stays busy (another completion, or a ledger write). Holding it is no
// proof the order gets completed: the poll stays non-terminal until storage shows the order paid by
// this payment, and nothing is written (#27).
reset_race_order();
$unchanged = $GLOBALS['mtfwc_order_rows'][38029];
Order_Lock::$refuse = array( 38029 );
$busy = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'poll' );
expect( array( 'status' => 'pending', 'completing' => true, 'retry_allowed' => false ) === $busy, 'a busy lock on a still-unpaid order must keep the poll non-terminal (got ' . json_encode( $busy ) . ')' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && 0 === $GLOBALS['mtfwc_stock_reductions'], 'a busy completion must not complete or reduce stock' );
expect( $unchanged === $GLOBALS['mtfwc_order_rows'][38029] && 0 === $GLOBALS['mtfwc_saves'], 'a busy completion must not touch or save the order' );
$invalid_payment = $payment;
$invalid_payment['amount']['value'] = '99.00';
$invalid_busy = $reconciler->reconcile( wc_get_order( 38029 ), $invalid_payment, 'poll' );
expect( array( 'status' => 'pending', 'retry_allowed' => false ) === $invalid_busy, 'a busy completion must not report an unverified payment as paid' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && $unchanged === $GLOBALS['mtfwc_order_rows'][38029] && 0 === $GLOBALS['mtfwc_saves'], 'an unverified busy completion must not complete, touch or save the order' );
Order_Lock::$refuse = array();
$retried = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'poll' );
expect( 'paid' === $retried['status'] && 1 === $GLOBALS['mtfwc_payment_complete_calls'] && 1 === $GLOBALS['mtfwc_stock_reductions'], 'the next poll must complete exactly once' );

// Scenario 3b: the lock holder has completed the order; this request still holds an unpaid copy. The
// storage read shows it paid by this payment, so report paid.
reset_race_order();
$stale = wc_get_order( 38029 );
Order_Lock::$refuse = array( 38029 );
$GLOBALS['mtfwc_order_rows'][38029]['status'] = 'processing';
$GLOBALS['mtfwc_order_rows'][38029]['transaction_id'] = $payment['id'];
$done = $reconciler->reconcile( $stale, $payment, 'poll' );
expect( 'paid' === ( $done['status'] ?? '' ) && true === ( $done['idempotent'] ?? false ), 'a busy lock on an order already paid by this payment must report paid (got ' . json_encode( $done ) . ')' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && 0 === $GLOBALS['mtfwc_saves'], 'reporting a completed order must not complete or save again' );
// Paid by another transaction while the lock is busy: not this payment's completion.
$GLOBALS['mtfwc_order_rows'][38029]['transaction_id'] = 'tr_otherPayment';
$other = $reconciler->reconcile( $stale, $payment, 'poll' );
expect( 'paid' !== ( $other['status'] ?? '' ), 'a busy lock must not report paid for an order paid by another transaction' );
Order_Lock::$refuse = array();

// PaymentLock stays for refunds and the create, cancel and abandoned-list locks: a failed claim insert
// (database error) is named apart from a held lock.
reset_race_order();
$wpdb->insert_error = true;
expect( PaymentLock::ERROR === PaymentLock::claim( 38029, 'refund', 120 ), 'a failed claim insert must report a database error, not a held claim' );
try {
	PaymentLock::with_lock( 38029, 'refund', function () { expect( false, 'with_lock must not run its callback without the claim' ); } );
	expect( false, 'with_lock must throw when the claim cannot be written' );
} catch ( RuntimeException $e ) {
	expect( $e instanceof WCPOS\WooCommercePOS\MollieTerminal\PaymentLockErrorException && false !== strpos( $e->getMessage(), 'database error' ), 'with_lock names a database error on the claim' );
}
$wpdb->insert_error = false;

// Scenario 3e (#28 review): a completion died after update_status() saved the attempt as paid but
// before payment_complete(). poll_order() must not echo the stored "paid" for an unpaid order: it stays
// non-terminal while the lock is busy, and the poll after the lock is free completes the order once.
reset_race_order();
$holder_copy = wc_get_order( 38029 );
PaymentAttempt::update_status( $holder_copy, $payment );
expect( 'paid' === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_CURRENT_PAYMENT_STATUS ] && 'pending' === $GLOBALS['mtfwc_order_rows'][38029]['status'], 'setup: the attempt is saved paid on a still-unpaid order' );
Order_Lock::$refuse = array( 38029 );
$poll_client = new FakeRaceClient( $payment );
$service = new MolliePaymentService( $poll_client, new Settings( array( 'mode' => 'live' ) ) );
$first = $service->poll_order( wc_get_order( 38029 ) );
expect( 'paid' !== ( $first['status'] ?? '' ), 'a stored paid attempt on an unpaid order must not be reported paid while the lock is busy (got ' . json_encode( $first ) . ')' );
expect( true === ( $first['completing'] ?? false ), 'the poll must report the verified payment as completing' );
expect( 1 === $poll_client->gets && 0 === $GLOBALS['mtfwc_payment_complete_calls'], 'the poll must re-check Mollie and complete nothing while the lock is busy' );
Order_Lock::$refuse = array();
$second = $service->poll_order( wc_get_order( 38029 ) );
expect( 'paid' === ( $second['status'] ?? '' ), 'the poll once the lock is free must report paid (got ' . json_encode( $second ) . ')' );
expect( 1 === $GLOBALS['mtfwc_payment_complete_calls'] && 1 === $GLOBALS['mtfwc_stock_reductions'], 'the poll once the lock is free must complete the order exactly once' );
expect( 'processing' === $GLOBALS['mtfwc_order_rows'][38029]['status'] && $payment['id'] === $GLOBALS['mtfwc_order_rows'][38029]['transaction_id'], 'the order must be paid by the Mollie payment' );
$third = $service->poll_order( wc_get_order( 38029 ) );
expect( 'paid' === ( $third['status'] ?? '' ) && 2 === $poll_client->gets && 1 === $GLOBALS['mtfwc_payment_complete_calls'], 'once the order is paid, the stored paid attempt is answered without asking Mollie again' );

// Scenario 3f: the stale-payment sweep recovers a completion that died after
// storing the verified attempt as paid (nobody reopened the checkout): it
// completes the order once through the host step, and leaves it alone on the next run.
function race_notes_matching( string $needle ): int {
	return count( array_filter( $GLOBALS['mtfwc_order_notes'], function ( $note ) use ( $needle ) { return false !== strpos( $note, $needle ); } ) );
}
function race_stored_status(): array {
	$meta = $GLOBALS['mtfwc_order_rows'][38029]['meta'];
	return array( $meta[ PaymentAttempt::META_CURRENT_PAYMENT_STATUS ] ?? '', $meta[ PaymentAttempt::META_ATTEMPTS ][0]['status'] ?? '' );
}
function race_sweep_run( MolliePaymentService $service ): bool {
	return ( new PaymentSweeper( $service ) )->sweep_order( wc_get_order( 38029 ) );
}
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ATTEMPTS ] = array( array( 'payment_id' => $payment['id'], 'method' => 'pointofsale', 'status' => 'open' ) );
$holder_copy = wc_get_order( 38029 );
PaymentAttempt::update_status( $holder_copy, $payment );
expect( array( 'paid', 'paid' ) === race_stored_status() && 'pending' === $GLOBALS['mtfwc_order_rows'][38029]['status'], 'setup: a verified attempt is stored paid on a still-unpaid order' );
$sweep_client = new FakeRaceClient( $payment );
$sweep_service = new MolliePaymentService( $sweep_client, new Settings( array( 'mode' => 'live' ) ) );
expect( true === race_sweep_run( $sweep_service ), 'the sweep must act on a paid attempt whose order is unpaid' );
expect( 1 === $GLOBALS['mtfwc_payment_complete_calls'] && 1 === $GLOBALS['mtfwc_stock_reductions'], 'the sweep must complete the died-after-paid order exactly once (completed ' . $GLOBALS['mtfwc_payment_complete_calls'] . ' times)' );
expect( 'processing' === $GLOBALS['mtfwc_order_rows'][38029]['status'] && $payment['id'] === $GLOBALS['mtfwc_order_rows'][38029]['transaction_id'], 'the recovered order must be paid by the Mollie payment' );
expect( 1 === race_notes_matching( 'completed via stale_sweep' ), 'the recovery must be noted once as the sweep\'s' );
expect( false === Order_Lock::$held, 'the sweep must release the order lock' );
$gets_after_first = $sweep_client->gets;
$notes_after_first = count( $GLOBALS['mtfwc_order_notes'] );
expect( false === race_sweep_run( $sweep_service ), 'the next sweep leaves the completed order alone' );
expect( 1 === $GLOBALS['mtfwc_payment_complete_calls'] && $gets_after_first === $sweep_client->gets && $notes_after_first === count( $GLOBALS['mtfwc_order_notes'] ), 'the next sweep neither asks Mollie, completes nor notes again' );

// Scenario 3g: a paid payment that fails verification is stored as paid_unverified,
// noted once, and never re-verified or re-noted by later sweeps. This starts from
// what 0.5.7-0.5.10 stored for it ("paid"), so it also covers upgraded stores: the
// first sweep verifies it once more, notes it once and moves it to paid_unverified.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ATTEMPTS ] = array( array( 'payment_id' => $payment['id'], 'method' => 'pointofsale', 'status' => 'open' ) );
$mismatch = $payment;
$mismatch['amount']['value'] = '99.00';
PaymentAttempt::update_status( wc_get_order( 38029 ), $mismatch );
$unverified_client = new FakeRaceClient( $mismatch );
$unverified_service = new MolliePaymentService( $unverified_client, new Settings( array( 'mode' => 'live' ) ) );
race_sweep_run( $unverified_service );
expect( 1 === race_notes_matching( 'verification failed via stale_sweep' ), 'the sweep notes a verification failure once' );
expect( array( PaymentAttempt::STATUS_PAID_UNVERIFIED, PaymentAttempt::STATUS_PAID_UNVERIFIED ) === race_stored_status(), 'a paid payment that fails verification must be stored as paid_unverified (stored: ' . json_encode( race_stored_status() ) . ')' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && 'pending' === $GLOBALS['mtfwc_order_rows'][38029]['status'], 'an unverified payment must not complete the order' );
$gets_after_first = $unverified_client->gets;
$saves_after_first = $GLOBALS['mtfwc_saves'];
for ( $run = 2; $run <= 3; $run++ ) {
	expect( false === race_sweep_run( $unverified_service ), "sweep run $run must leave a paid_unverified attempt alone" );
}
expect( 1 === race_notes_matching( 'verification failed' ), 'later sweeps must not re-note a paid_unverified attempt (notes: ' . implode( ' | ', $GLOBALS['mtfwc_order_notes'] ) . ')' );
expect( $gets_after_first === $unverified_client->gets && $saves_after_first === $GLOBALS['mtfwc_saves'], 'later sweeps must neither ask Mollie nor save the order' );
// The cashier's poll still re-verifies it (as in 0.5.10): still mismatched ->
// verification_failed, which the panel treats as failed; once it verifies -> paid.
$cashier_poll = $unverified_service->poll_order( wc_get_order( 38029 ) );
expect( 'verification_failed' === ( $cashier_poll['status'] ?? '' ) && $gets_after_first + 1 === $unverified_client->gets, 'a poll of a paid_unverified attempt asks Mollie again and reports verification_failed' );
expect( array( PaymentAttempt::STATUS_PAID_UNVERIFIED, PaymentAttempt::STATUS_PAID_UNVERIFIED ) === race_stored_status(), 'a repeated verification failure keeps paid_unverified' );
$unverified_client->payment = $payment;
$verified_poll = $unverified_service->poll_order( wc_get_order( 38029 ) );
expect( 'paid' === ( $verified_poll['status'] ?? '' ) && 1 === $GLOBALS['mtfwc_payment_complete_calls'], 'a poll that now verifies a paid_unverified attempt completes the order once' );
expect( array( 'paid', 'paid' ) === race_stored_status(), 'a verified payment is stored paid again' );
// The panel never sees the stored name: a paid order's paid_unverified attempt reads as verification_failed.
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_CURRENT_PAYMENT_STATUS ] = PaymentAttempt::STATUS_PAID_UNVERIFIED;
expect( array( 'status' => 'verification_failed' ) === $unverified_service->poll_order( wc_get_order( 38029 ) ), 'the stored paid_unverified name never reaches the panel' );

// Scenario 3h: a set-aside (abandoned) payment that turns out paid stays on the
// abandoned list until its order is completed, so the abandoned-payment sweep
// retries it when the completing request dies before payment_complete().
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ABANDONED_PAYMENT_IDS ] = array( $payment['id'] );
$GLOBALS['mtfwc_throw_completion'] = true;
try {
	$reconciler->reconcile( wc_get_order( 38029 ), $payment, 'abandoned_sweep' );
	expect( false, 'the dying completion must throw' );
} catch ( RuntimeException $e ) {}
expect( array( $payment['id'] ) === ( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ABANDONED_PAYMENT_IDS ] ?? null ), 'a paid abandoned payment must stay listed until its order is completed' );
$retried = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'abandoned_sweep' );
expect( 'paid' === $retried['status'] && 1 === $GLOBALS['mtfwc_payment_complete_calls'], 'the retry completes the order once' );
expect( ! isset( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ABANDONED_PAYMENT_IDS ] ), 'a completed paid payment leaves the abandoned list' );

// Scenario 3i (#32 review): the abandoned list is read-modify-written as stored,
// never written back from a request's earlier snapshot. While payment A completes
// (stock, emails), the cashier's cancel abandons a newer payment B in another
// request; forgetting A must keep B listed, or B stays open at Mollie untracked.
$abandoned_key = PaymentAttempt::META_ABANDONED_PAYMENT_IDS;
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'] );
$GLOBALS['mtfwc_during_completion'] = function () use ( $abandoned_key, $payment ) {
	$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'], 'tr_newerB' );
};
$completed = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'abandoned_sweep' );
expect( 'paid' === $completed['status'] && 1 === $GLOBALS['mtfwc_payment_complete_calls'], 'setup: A completes the order once' );
expect( array( 'tr_newerB' ) === ( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ), 'forgetting A after completion must keep a payment another request abandoned meanwhile (stored: ' . json_encode( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ) . ')' );
// The same for a final unpaid A reconciled from a copy loaded before B was abandoned.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'] );
$webhook_copy = wc_get_order( 38029 );
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'], 'tr_newerB' );
$reconciler->reconcile( $webhook_copy, array_merge( $payment, array( 'status' => 'canceled' ) ), 'webhook' );
expect( array( 'tr_newerB' ) === ( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ), 'forgetting a canceled A from an earlier copy must keep B (stored: ' . json_encode( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ) . ')' );
// And abandon_current() adds to the stored list, not to its earlier copy's.
reset_race_order();
$cancel_copy = wc_get_order( 38029 );
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( 'tr_otherC' );
PaymentAttempt::abandon_current( $cancel_copy );
expect( array( 'tr_otherC', $payment['id'] ) === ( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ), 'abandoning must add to the stored list, keeping entries added since this copy loaded (stored: ' . json_encode( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] ?? null ) . ')' );
expect( ! isset( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_CURRENT_PAYMENT_ID ] ), 'abandoning still clears the current pointer' );

// Scenario 3j (#33 review): the abandoned list's read-modify-write runs under a
// per-order lock, so a completion forgetting A and a cancel adding B cannot both
// read [A] and the later save drop the other's change.
$list_lock = 'mtfwc_lock_order_38029_abandoned_list';
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'], 'tr_keepB' );
$wpdb->log = array();
$locked_saves = array();
$GLOBALS['mtfwc_on_save'] = function () use ( &$locked_saves, $wpdb, $list_lock ) { $locked_saves[] = isset( $wpdb->rows[ $list_lock ] ); };
PaymentAttempt::forget_abandoned( wc_get_order( 38029 ), $payment['id'] );
$GLOBALS['mtfwc_on_save'] = null;
$list_lock_log = array_values( array_filter( $wpdb->log, function ( $entry ) use ( $list_lock ) { return $list_lock === $entry[1]; } ) );
expect( array( array( 'INSERT', $list_lock ), array( 'DELETE', $list_lock ) ) === $list_lock_log, 'the list write must claim the lock and then compare-and-delete it (log: ' . json_encode( $list_lock_log ) . ')' );
expect( array( true ) === $locked_saves, 'the list must be saved while the lock is held' );
expect( ! isset( $wpdb->rows[ $list_lock ] ) && array( 'tr_keepB' ) === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ], 'the lock is released and only A is removed' );
// Another request holds the list: a removal gives up after the waits (~1.5 s) and saves nothing.
// The held lock is planted fresh and long-lived for each busy check, so a paused
// runner cannot let it expire mid-check; the schedule is asserted by counting
// claim attempts in the log, not by the wall clock.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( $payment['id'] );
$wpdb->rows[ $list_lock ] = json_encode( array( 'token' => 'other-request', 'expires_at' => time() + 300 ) );
$wpdb->log = array();
$started = microtime( true );
PaymentAttempt::forget_abandoned( wc_get_order( 38029 ), $payment['id'] );
$waited = microtime( true ) - $started;
$claims = count( array_filter( $wpdb->log, function ( $entry ) use ( $list_lock ) { return array( 'INSERT', $list_lock ) === $entry; } ) );
expect( array( $payment['id'] ) === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] && 0 === $GLOBALS['mtfwc_saves'], 'a removal must not write the list while another request holds it' );
expect( 5 === $claims && $waited >= 1.4, 'a removal claims once then once per wait before giving up (claims ' . $claims . ', waited ' . round( $waited, 2 ) . ' s)' );
expect( false !== strpos( $wpdb->rows[ $list_lock ], 'other-request' ), 'the other request keeps its lock' );
// Another request holds the list: abandoning does not write without the lock.
// It returns false and leaves the current pointer, so the payment stays visible
// to the sweep and the cashier is told to cancel again.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] = array( 'tr_otherC' );
$wpdb->rows[ $list_lock ] = json_encode( array( 'token' => 'other-request', 'expires_at' => time() + 300 ) );
$busy_order = wc_get_order( 38029 );
$abandoned_ok = PaymentAttempt::abandon_current( $busy_order );
expect( false === $abandoned_ok, 'abandoning must report failure when the list lock is busy' );
expect( array( 'tr_otherC' ) === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ] && 0 === $GLOBALS['mtfwc_saves'], 'a busy list must not be written and nothing saved' );
expect( $payment['id'] === (string) $busy_order->get_meta( PaymentAttempt::META_CURRENT_PAYMENT_ID ), 'the current pointer must stay when the payment could not be parked' );
expect( false !== strpos( $wpdb->rows[ $list_lock ], 'other-request' ), 'a refused addition must not release the other request\'s lock' );
unset( $wpdb->rows[ $list_lock ] );
// Lock free again: the same abandon parks the id and clears the pointer.
$abandoned_ok = PaymentAttempt::abandon_current( $busy_order );
expect( true === $abandoned_ok && array( 'tr_otherC', $payment['id'] ) === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ $abandoned_key ], 'a retry with the lock free parks the id' );
expect( '' === (string) $busy_order->get_meta( PaymentAttempt::META_CURRENT_PAYMENT_ID ), 'a retry with the lock free clears the current pointer' );

// Scenario 5: an exception must release the lock so the next request can finish.
reset_race_order();
$GLOBALS['mtfwc_throw_completion'] = true;
try {
	$reconciler->reconcile( wc_get_order( 38029 ), $payment, 'webhook' );
	expect( false, 'completion exception must propagate' );
} catch ( RuntimeException $e ) {
	expect( 'completion failed' === $e->getMessage(), 'the original exception must propagate' );
}
expect( false === Order_Lock::$held, 'a throwing completion must release the lock' );
$retried = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'poll' );
expect( 'paid' === $retried['status'] && 1 === $GLOBALS['mtfwc_payment_complete_calls'] && 1 === $GLOBALS['mtfwc_stock_reductions'], 'retry after an exception must complete once' );

// Scenario 6: non-paid payments do not take the order lock or reach the host step.
reset_race_order();
$GLOBALS['host_calls'] = array();
Order_Lock::$refuse = array( 38029 );
$open = $reconciler->reconcile( wc_get_order( 38029 ), array_merge( $payment, array( 'status' => 'open' ) ), 'poll' );
expect( 'open' === $open['status'] && array() === $GLOBALS['host_calls'], 'an open payment stays open without the host step, even while the lock is busy' );
Order_Lock::$refuse = array();

// Scenario 7: payment_complete() acts only from a status WooCommerce lists for it. A paid payment on an
// order it cannot complete (refunded) is never reported paid: it is noted as not completed, answered as
// a conflict, stored paid, and leaves the abandoned list.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['status'] = 'refunded';
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ATTEMPTS ] = array( array( 'payment_id' => $payment['id'], 'method' => 'pointofsale', 'status' => 'open' ) );
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ABANDONED_PAYMENT_IDS ] = array( $payment['id'] );
$refunded = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'webhook' );
expect( array( 'status' => 'conflict' ) === $refunded, 'a paid payment on a refunded order is a conflict (got ' . json_encode( $refunded ) . ')' );
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && 'refunded' === $GLOBALS['mtfwc_order_rows'][38029]['status'] && '' === $GLOBALS['mtfwc_order_rows'][38029]['payment_method'], 'the refunded order is neither completed nor claimed' );
expect( 1 === race_notes_matching( 'it was not completed' ) && 0 === race_notes_matching( 'completed via' ), 'the order notes the payment as not completed, never as completed (notes: ' . implode( ' | ', $GLOBALS['mtfwc_order_notes'] ) . ')' );
expect( array( 'paid', 'paid' ) === race_stored_status() && ! isset( $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ABANDONED_PAYMENT_IDS ] ), 'the attempt is stored paid and leaves the abandoned list' );
// A cancelled order is one payment_complete() acts on: completed, as before.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['status'] = 'cancelled';
$reopened = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'webhook' );
expect( 'paid' === $reopened['status'] && 1 === $GLOBALS['mtfwc_payment_complete_calls'] && 'processing' === $GLOBALS['mtfwc_order_rows'][38029]['status'], 'a paid payment on a cancelled order completes it once' );

// Scenario 7b: Pro found the order already paid (cash), and an abandoned payment turns out paid. Its
// attempt status and the conflict note are written under Free's order lock, as the old completion claim
// serialized them, so two such payments cannot overwrite each other's attempt history.
reset_race_order();
$GLOBALS['mtfwc_order_rows'][38029]['status'] = 'processing';
$GLOBALS['mtfwc_order_rows'][38029]['transaction_id'] = 'cash';
$GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ATTEMPTS ] = array( array( 'payment_id' => $payment['id'], 'method' => 'pointofsale', 'status' => 'abandoned' ) );
$saved_under_lock = array();
$GLOBALS['mtfwc_on_save'] = function () use ( &$saved_under_lock ) { $saved_under_lock[] = Order_Lock::$held; };
$cash_conflict = $reconciler->reconcile( wc_get_order( 38029 ), $payment, 'webhook' );
$GLOBALS['mtfwc_on_save'] = null;
expect( array( 'status' => 'conflict' ) === $cash_conflict && 0 === $GLOBALS['mtfwc_payment_complete_calls'], 'a paid payment on an order paid in cash is a conflict and completes nothing' );
expect( array() !== $saved_under_lock && ! in_array( false, $saved_under_lock, true ), 'the attempt status and conflict note are saved under the order lock (saves: ' . json_encode( $saved_under_lock ) . ')' );
expect( 'paid' === $GLOBALS['mtfwc_order_rows'][38029]['meta'][ PaymentAttempt::META_ATTEMPTS ][0]['status'], 'the attempt is stored paid' );

// Scenario 8: an order gone from storage. Free's storage read throws Ledger_Persistence_Exception, which
// the reconciler lets through to its entry point (the webhook, AJAX, sweep and cleanup paths all catch
// it); nothing is completed.
reset_race_order();
$copy = wc_get_order( 38029 );
unset( $GLOBALS['mtfwc_order_rows'][38029] );
try {
	$reconciler->reconcile( $copy, $payment, 'poll' );
	expect( false, 'a missing order must throw' );
} catch ( Ledger_Persistence_Exception $e ) {}
expect( 0 === $GLOBALS['mtfwc_payment_complete_calls'] && ! $copy->is_paid() && false === Order_Lock::$held, 'a missing order completes nothing and releases the lock' );
echo "payment-complete-race ok\n";
