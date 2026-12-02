<?php
namespace WCPOS\WooCommercePOS\MollieTerminal\Services;

use RuntimeException;
use WCPOS\WooCommercePOS\MollieTerminal\Logger;

require_once __DIR__ . '/MollieUnansweredException.php'; // The client's own exceptions, loaded with it.
require_once __DIR__ . '/MollieNotFoundException.php';
require_once __DIR__ . '/MollieRefundPostUnansweredException.php';
require_once __DIR__ . '/MollieRefundRefusedException.php';

class MollieApiClient {
	private const BASE_URL = 'https://api.mollie.com/v2';
	private $api_key;
	private $default_timeout;

	public function __construct( string $api_key, int $default_timeout = 0 ) {
		$this->api_key         = $api_key;
		$this->default_timeout = $default_timeout;
	}
	public function has_api_key(): bool { return '' !== trim( $this->api_key ); }

	public function get_profile( string $profile_id = 'me' ): array { return $this->request( 'GET', '/profiles/' . rawurlencode( $profile_id ) ); }
	public function list_terminals( string $profile_id = '', int $timeout = 0 ): array { return $this->request( 'GET', '/terminals?limit=250' . ( '' !== $profile_id ? '&profileId=' . rawurlencode( $profile_id ) : '' ), null, $timeout ); }
	public function get_terminal( string $terminal_id ): array { return $this->request( 'GET', '/terminals/' . rawurlencode( $terminal_id ) ); }
	public function create_terminal_pairing_code( string $profile_id, string $name ): array { return $this->request( 'POST', '/terminals', array( 'profileId' => $profile_id, 'description' => $name ) ); }
	public function create_payment( array $payload, array $include = array(), string $idempotency_key = '' ): array {
		$headers = '' === $idempotency_key ? array() : array( 'Idempotency-Key' => $idempotency_key );
		return $this->request( 'POST', '/payments' . $this->include_query( $include ), $payload, 0, $headers );
	}
	public function get_payment( string $payment_id, array $include = array() ): array { return $this->request( 'GET', '/payments/' . rawurlencode( $payment_id ) . $this->include_query( $include ) ); }
	public function cancel_payment( string $payment_id ): array { return $this->request( 'DELETE', '/payments/' . rawurlencode( $payment_id ) ); }
	public function get_refund( string $payment_id, string $refund_id ): array { return $this->request( 'GET', '/payments/' . rawurlencode( $payment_id ) . '/refunds/' . rawurlencode( $refund_id ) ); }
	/** The largest page Mollie serves; a payment's refunds are matched by metadata, so none may be left off it. */
	public function list_refunds( string $payment_id ): array { return $this->request( 'GET', '/payments/' . rawurlencode( $payment_id ) . '/refunds?limit=250' ); }
	public function create_refund( string $payment_id, array $payload, string $idempotency_key = '' ): array {
		$headers = '' === $idempotency_key ? array() : array( 'Idempotency-Key' => $idempotency_key );
		return $this->request( 'POST', '/payments/' . rawurlencode( $payment_id ) . '/refunds', $payload, 0, $headers );
	}

	private function include_query( array $include ): string { return $include ? '?include=' . implode( ',', array_map( 'rawurlencode', $include ) ) : ''; }

	private function request( string $method, string $path, ?array $body = null, int $timeout = 0, array $headers = array() ): array {
		if ( ! $this->has_api_key() ) {
			Logger::log_api_error( 'Mollie API key is missing.', array( 'method' => $method, 'path' => $path ) );
			throw new RuntimeException( 'Mollie API key is missing.' );
		}
		if ( $timeout <= 0 ) { $timeout = $this->default_timeout; }
		$args = array(
			'method' => $method,
			'timeout' => $timeout > 0 ? $timeout : 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $this->api_key, 'Content-Type' => 'application/json' ) + $headers,
		);
		if ( null !== $body ) { $args['body'] = wp_json_encode( $body ); }
		$response = wp_remote_request( self::BASE_URL . $path, $args );
		if ( is_wp_error( $response ) ) {
			Logger::log_api_error( 'Mollie API transport error: ' . $response->get_error_message(), array( 'method' => $method, 'path' => $path ) );
			// The request may have reached Mollie: an unanswered request is not a refusal.
			throw new MollieUnansweredException( 'Mollie API request failed.' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw = (string) wp_remote_retrieve_body( $response );
		$data = '' === $raw ? array( 'success' => true ) : json_decode( $raw, true );
		if ( ! is_array( $data ) ) { $data = array( 'raw' => $raw ); }
		if ( $code < 200 || $code >= 300 ) {
			$message = $data['detail'] ?? $data['title'] ?? 'Mollie API error.';
			Logger::log_api_error( sprintf( 'Mollie API error (%s %s, HTTP %d): %s', $method, $path, $code, $message ), array( 'method' => $method, 'path' => $path, 'status' => $code, 'body' => $data ) );
			// A 5xx or a rate limit did not decide anything, nor did a 409: Mollie answers it to a
			// request replayed under an Idempotency-Key whose first request it is still processing,
			// so the payment may be on its way. A 404 names a payment this key cannot see. Any other
			// 4xx is Mollie's answer.
			if ( $code >= 500 || 429 === $code || 409 === $code ) {
				throw new MollieUnansweredException( $message );
			}
			if ( 404 === $code ) {
				throw new MollieNotFoundException( $message, $code );
			}
			throw new RuntimeException( $message, $code );
		}
		Logger::log( sprintf( 'Mollie API request succeeded (%s %s).', $method, $path ), array( 'method' => $method, 'path' => $path, 'status' => $code ), 'debug' );
		return $data;
	}
}
