<?php
function expect( $condition, $message = 'expectation failed' ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
require_once __DIR__ . '/stubs/wcpos-pro-server.php';
require_once __DIR__ . '/../../includes/Settings.php';
require_once __DIR__ . '/../../includes/Utils/Money.php';
require_once __DIR__ . '/../../includes/Services/MollieApiClient.php';
require_once __DIR__ . '/../../includes/Services/MollieUnansweredException.php';
require_once __DIR__ . '/../../includes/Services/MollieNotFoundException.php';
require_once __DIR__ . '/../../includes/Services/TerminalService.php';
require_once __DIR__ . '/../../includes/PaymentAttempt.php';
require_once __DIR__ . '/../../includes/Legacy_Adoption.php';
expect( file_exists( __DIR__ . '/../../includes/Server/Mollie_Server_Provider.php' ), 'server adapter is missing' );
require_once __DIR__ . '/../../includes/Server/Mollie_Server_Provider.php';
use WCPOS\WooCommercePOS\MollieTerminal\Server\Mollie_Server_Provider as Provider;
use WCPOS\WooCommercePOS\MollieTerminal\Services\MollieApiClient;
use WCPOS\WooCommercePOS\MollieTerminal\Settings;
class PayloadOrder {
	public function get_id() { return 123; }
	public function get_total() { return '99.99'; }
	public function get_order_number() { return 'SHOP123'; }
	public function get_checkout_order_received_url() { return 'https://shop.example/order/123'; }
	public function get_meta() { return null; }
}
class PayloadClient extends MollieApiClient {
	public $calls = array();
	public $error;
	public function __construct() {}
	public function create_payment( array $payload, array $include = array(), string $idempotency_key = '' ): array {
		$this->calls[] = array( $payload, $include, $idempotency_key );
		if ( $this->error ) { throw $this->error; }
		return array( 'id' => 'tr_x', 'expiresAt' => '2026-09-08T12:00:00Z' );
	}
}
$orders[123] = new PayloadOrder();
$client = new PayloadClient();
$provider = new Provider( new Settings( array( 'mode' => 'live' ) ), $client );
$row = array( 'id' => '12345678-1234-1234-abcd-123456789abc', 'order_id' => 123, 'amount' => '12.34', 'currency' => 'EUR' );
$result = $provider->create_reader_action( $row, 'term_A' );
list( $payload, $include, $key ) = $client->calls[0];
expect( array( 'currency' => 'EUR', 'value' => '12.34' ) === $payload['amount'], 'charge leg amount, not order total' );
expect( 'pointofsale' === $payload['method'] && 'term_A' === $payload['terminalId'], 'terminal dispatch' );
expect( array( 'wcpos_payment_id' => $row['id'], 'order_id' => '123', 'terminal_id' => 'term_A' ) === $payload['metadata'], 'ledger metadata' );
expect( $row['id'] === $key, 'idempotency uses row UUID' );
expect( 'Order #SHOP123' === $payload['description'] && 'https://shop.example/order/123' === $payload['redirectUrl'], 'order description and redirect' );
expect( false !== strpos( $payload['webhookUrl'], 'wcpos/v2/payments/webhook' ) && false !== strpos( $payload['webhookUrl'], 'provider=mollie' ), 'Pro webhook route' );
expect( array( 'ref' => 'tr_x', 'expires_at' => '2026-09-08T12:00:00Z' ) === $result, 'action response' );
$row['currency'] = 'GBP';
$result = $provider->create_reader_action( $row, 'term_A' );
expect( is_wp_error( $result ) && 400 === $result->get_error_data()['status'] && 'currency_unsupported' === $result->get_error_data()['detail']['code'] && 1 === count( $client->calls ), 'unsupported currency never calls Mollie' );
$row['currency'] = 'EUR';
$client->error = new InvalidArgumentException( 'bad request' );
$result = $provider->create_reader_action( $row, 'term_A' );
expect( is_wp_error( $result ) && 502 === $result->get_error_data()['status'] && empty( $result->get_error_data()['indeterminate'] ), 'client exceptions become provider errors' );
foreach ( array( 400, 401, 403, 404, 405, 410, 415, 422 ) as $code ) {
	$client->error = 404 === $code ? new WCPOS\WooCommercePOS\MollieTerminal\Services\MollieNotFoundException( 'Mollie says no.', 404 ) : new RuntimeException( 'Mollie says no.', $code );
	$result = $provider->create_reader_action( $row, 'term_A' );
	expect( is_wp_error( $result ) && 'wcpos_provider_error' === $result->get_error_code() && 'Mollie says no.' === $result->get_error_message()
		&& 400 === $result->get_error_data()['status'] && ! array_key_exists( 'indeterminate', $result->get_error_data() )
		&& array( 'code' => 'mollie_api_error', 'message' => 'Mollie says no.' ) === $result->get_error_data()['detail'], 'a documented Mollie refusal of the create ends the leg with a 400: ' . $code );
}
foreach ( array( 423, 0, 302 ) as $code ) {
	$client->error = new RuntimeException( 'odd', $code );
	$result = $provider->create_reader_action( $row, 'term_A' );
	expect( is_wp_error( $result ) && 502 === $result->get_error_data()['status'] && ! array_key_exists( 'indeterminate', $result->get_error_data() ), 'an undocumented or statusless create error keeps the 502: ' . $code );
}
$client->error = null;
$invalid_row = $row;
$invalid_row['amount'] = '0.00';
$calls_before = count( $client->calls );
$result = $provider->create_reader_action( $invalid_row, 'term_A' );
expect( is_wp_error( $result ) && 400 === $result->get_error_data()['status'] && 'amount_invalid' === $result->get_error_data()['detail']['code'] && $calls_before === count( $client->calls ), 'an amount refused before Mollie is asked ends the leg with a 400' );
$client->error = new WCPOS\WooCommercePOS\MollieTerminal\Services\MollieUnansweredException( 'Response lost' );
$result = $provider->create_reader_action( $row, 'term_A' );
expect( is_wp_error( $result ) && true === $result->get_error_data()['indeterminate'] && 'mollie_unanswered' === $result->get_error_code(), 'an unanswered create is indeterminate: Free keeps the row and the replay reuses the Idempotency-Key' );
unset( $orders[123] );
expect( 'wcpos_order_not_found' === $provider->create_reader_action( $row, 'term_A' )->get_error_code(), 'missing order' );
expect( 'mollie' === $provider->provider(), 'provider family' );
expect( array( 'capabilities' => array( 'tips' => 'on_reader', 'refunds' => array( 'via' => 'provider', 'partial' => true ), 'void' => true ), 'provider_data' => array( 'mode' => 'live' ) ) === $provider->describe( new WC_Payment_Gateway() ), 'descriptor enables on-reader tips' );
expect( 501 === $provider->capture( 'tr_x' )->get_error_data()['status'], 'manual capture stays unsupported' );

// Exercise the real HTTP client too: passing the UUID to an override alone does not prove the header.
function wp_json_encode( $value ) { return json_encode( $value ); }
class PayloadLogger { public function log( $level, $message, $context = array() ) {} }
function wc_get_logger() { return new PayloadLogger(); }
function wp_remote_request( $url, $args ) { $GLOBALS['http'][] = array( $url, $args ); return $GLOBALS['http_answer'] ?? array(); }
function wp_remote_retrieve_response_code( $response ) { return $response['code'] ?? 201; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? '{"id":"tr_x"}'; }
require_once __DIR__ . '/../../includes/Logger.php';
$real = new MollieApiClient( 'test_fixture' );
$real->create_payment( $payload, array(), $row['id'] );
$real->create_payment( $payload );
expect( $row['id'] === $http[0][1]['headers']['Idempotency-Key'], 'HTTP idempotency header' );
expect( ! isset( $http[1][1]['headers']['Idempotency-Key'] ), 'legacy requests omit idempotency header' );
expect( 'Bearer test_fixture' === $http[0][1]['headers']['Authorization'], 'auth header preserved' );
// A transport loss, a 5xx, a 429 or a 409 (an idempotent replay Mollie is still processing) did not
// decide anything; any other 4xx is Mollie's answer, a 404 by name.
foreach ( array( array( new WP_Error( 'http_request_failed', 'timeout' ), true ), array( array( 'code' => 503, 'body' => '{"detail":"down"}' ), true ), array( array( 'code' => 429, 'body' => '{"detail":"slow down"}' ), true ), array( array( 'code' => 423, 'body' => '{"detail":"locked"}' ), false ), array( array( 'code' => 409, 'body' => '{"detail":"The idempotency key is in use by a request still being processed"}' ), true ), array( array( 'code' => 422, 'body' => '{"detail":"invalid"}' ), false ), array( array( 'code' => 404, 'body' => '{"detail":"gone"}' ), false ) ) as $case ) {
	list( $GLOBALS['http_answer'], $unanswered ) = $case;
	try { $real->create_payment( $payload, array(), $row['id'] ); expect( false, 'an error answer must throw' ); } catch ( Exception $e ) {
		expect( $unanswered === ( $e instanceof WCPOS\WooCommercePOS\MollieTerminal\Services\MollieUnansweredException ), 'unanswered vs refused: ' . json_encode( $GLOBALS['http_answer'] instanceof WP_Error ? 'transport' : $GLOBALS['http_answer']['code'] ) );
		expect( $unanswered || $GLOBALS['http_answer']['code'] === $e->getCode(), 'a refusal carries Mollie\'s status: ' . json_encode( $GLOBALS['http_answer'] instanceof WP_Error ? 'transport' : $GLOBALS['http_answer']['code'] ) );
	}
}
$GLOBALS['http_answer'] = array( 'code' => 404, 'body' => '{"detail":"No payment exists with token tr_nope."}' );
try { $real->get_payment( 'tr_nope' ); expect( false, 'a 404 must throw' ); } catch ( Exception $e ) { expect( $e instanceof WCPOS\WooCommercePOS\MollieTerminal\Services\MollieNotFoundException, 'a 404 is named' ); }
$orders[123] = new PayloadOrder();
$wired = new Provider( new Settings( array( 'mode' => 'live' ) ), $real );
foreach ( array( array( 422, 400 ), array( 404, 400 ), array( 423, 502 ) ) as list( $code, $status ) ) {
	$GLOBALS['http_answer'] = array( 'code' => $code, 'body' => '{"detail":"Mollie says no."}' );
	$result = $wired->create_reader_action( $row, 'term_A' );
	expect( is_wp_error( $result ) && $status === $result->get_error_data()['status'] && ! array_key_exists( 'indeterminate', $result->get_error_data() ) && 'Mollie says no.' === $result->get_error_message(), 'wired: ' . $code . ' create answer maps to ' . $status );
}
foreach ( array( 503, 409 ) as $code ) {
	$GLOBALS['http_answer'] = array( 'code' => $code, 'body' => '{"detail":"Try again."}' );
	$result = $wired->create_reader_action( $row, 'term_A' );
	expect( is_wp_error( $result ) && 'mollie_unanswered' === $result->get_error_code() && true === $result->get_error_data()['indeterminate'] && 502 === $result->get_error_data()['status'], 'wired: an unanswered create stays indeterminate: ' . $code );
}
$GLOBALS['http_answer'] = array( 'code' => 422, 'body' => '{"detail":"Mollie says no."}' );
$result = $wired->fetch( 'tr_x' );
expect( is_wp_error( $result ) && 502 === $result->get_error_data()['status'] && ! array_key_exists( 'indeterminate', $result->get_error_data() ), 'wired: a refused fetch keeps the 502 because the leg may be live' );
echo "server-create-action-payload ok\n";
