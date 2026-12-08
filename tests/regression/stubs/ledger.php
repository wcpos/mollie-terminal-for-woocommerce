<?php
// Test double for Free's payment ledger: rows per order id in $GLOBALS['ledger_rows']. fresh() is Free's
// storage read (public from Free 2.0.9): the order as this script's wc_get_order() serves it, and Free's
// Ledger_Persistence_Exception for an order that cannot be read.
namespace WCPOS\WooCommercePOS\Payments\Contract;

if ( ! class_exists( Ledger_Persistence_Exception::class ) ) {
	final class Ledger_Persistence_Exception extends \RuntimeException {}
}

if ( ! class_exists( Ledger::class ) ) {
	class Ledger {
		public const LIVE_STATUSES = array( 'pending', 'authorized', 'captured' );
		public const COUNTING_STATUSES = array( 'authorized', 'captured' );
		public static function instance() { return new self(); }
		public function read( $order ) { return $GLOBALS['ledger_rows'][ $order->get_id() ] ?? array(); }
		public function find( $order, $id ) { foreach ( $this->read( $order ) as $row ) { if ( ( $row['id'] ?? null ) === $id ) { return $row; } } return null; }
		public function fresh( int $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				throw new Ledger_Persistence_Exception( 'WCPOS order could not be read.' );
			}
			return $order;
		}
	}
}
