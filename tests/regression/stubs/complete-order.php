<?php
// Test double for Pro's wcpos_pro_complete_order() (Pro 2.0.9, Order_Completion::complete()), in its
// order: Free's order lock (an id in Order_Lock::$refuse answers 'busy'; Order_Lock::$held is true while
// the step runs), the storage read (Ledger::fresh(), which throws for a missing order), the paid check,
// prepare (a WP_Error saves the order and stops), the claim, payment_complete(). Each call is recorded
// in $GLOBALS['host_calls'].
namespace {
	require_once __DIR__ . '/ledger.php';
	require_once __DIR__ . '/order-lock.php';

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) { return $value; }
	}
	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;
			public function __construct( $code = '', $message = '' ) { $this->code = $code; }
			public function get_error_code() { return $this->code; }
		}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
	}

	function wcpos_pro_complete_order( int $order_id, string $gateway_id, string $title, string $transaction_id, ?callable $prepare = null ) {
		$GLOBALS['host_calls'][] = array( $order_id, $gateway_id, $title, $transaction_id );
		$lock = \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::class;
		if ( in_array( $order_id, $lock::$refuse, true ) ) {
			return 'busy';
		}
		$lock::$locked[] = $order_id;
		$held = $lock::$held;
		$lock::$held = true;
		try {
			$order = \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance()->fresh( $order_id );
			if ( $order->is_paid() ) {
				return 'already_paid';
			}
			if ( null !== $prepare ) {
				$prepared = $prepare( $order );
				if ( is_wp_error( $prepared ) ) {
					$order->save();
					return $prepared;
				}
			}
			if ( $gateway_id !== $order->get_payment_method() || '' === $order->get_payment_method_title() ) {
				$order->set_payment_method( $gateway_id );
				$order->set_payment_method_title( $title );
			}
			$order->payment_complete( $transaction_id );
			return 'completed';
		} finally {
			$lock::$held = $held;
		}
	}
}
