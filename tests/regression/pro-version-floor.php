<?php
// The extension calls wcpos_pro_complete_order(), wcpos_pro_save_reader_settings() and Free's public
// Ledger::fresh(), which first ship in WooCommerce POS Pro 2.0.9 (bundling Free 2.0.9). The gate
// refuses every earlier Pro, so none of those calls can run there, and the notice names 2.0.9.
function expect( $condition, $message = 'expectation failed' ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
require_once __DIR__ . '/stubs/wcpos-pro-server.php';
require_once __DIR__ . '/../../includes/Settings.php';
require_once __DIR__ . '/../../includes/Server/Registration.php';
use WCPOS\WooCommercePOS\MollieTerminal\Server\Registration;
define( 'ABSPATH', __DIR__ );
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://shop.example/plugins/mollie/'; }
function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][ $priority ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][ $priority ][] = $callback; }
function wp_doing_ajax() { return false; }
function esc_html( $text ) { return $text; }
// Pro's wcpos_pro_requires() and wcpos_pro_version_satisfies(): the installed release, without any
// prerelease or build suffix, must be at least the minimum.
function wcpos_pro_requires( string $min_version, string $plugin_file = '' ): bool {
	return version_compare( (string) preg_replace( '/[-+].*$/', '', $GLOBALS['pro_version'] ), $min_version, '>=' );
}
function wcpos_pro_register_server_provider( $gateway, $class ) {}
function wcpos_pro_save_reader_settings( string $gateway_id, array $values, bool $overwrite = true ): void {}
require_once __DIR__ . '/../../mollie-terminal-for-woocommerce.php';

expect( '2.0.9' === Registration::REQUIRED_PRO_VERSION, 'the floor is Pro 2.0.9, the first release with the host steps' );
foreach ( array( '2.0.0', '2.0.8', '2.0.8-beta1' ) as $version ) {
	$GLOBALS['pro_version'] = $version;
	expect( false === Registration::pro_supported(), 'Pro ' . $version . ' is refused' );
}
foreach ( array( '2.0.9', '2.0.10', '2.1.0' ) as $version ) {
	$GLOBALS['pro_version'] = $version;
	expect( true === Registration::pro_supported(), 'Pro ' . $version . ' is accepted' );
}

// On a refused Pro, init() registers nothing (no gateway, webhook, sweep or adoption pass) and the
// notice names the floor.
$GLOBALS['pro_version'] = '2.0.8';
$GLOBALS['hooks'] = array();
WCPOS\WooCommercePOS\MollieTerminal\init();
expect( array( 'admin_notices' ) === array_keys( $GLOBALS['hooks'] ), 'Pro 2.0.8: only the notice, nothing else is wired (hooks: ' . implode( ', ', array_keys( $GLOBALS['hooks'] ) ) . ')' );
ob_start();
call_user_func( $GLOBALS['hooks']['admin_notices'][10][0] );
expect( false !== strpos( (string) ob_get_clean(), 'WooCommerce POS Pro 2.0.9 or newer' ), 'the notice names Pro 2.0.9' );

// On Pro 2.0.9, init() wires the gateway, the webhook, the sweep and the adoption pass, with no notice.
$GLOBALS['pro_version'] = '2.0.9';
$GLOBALS['hooks'] = array();
WCPOS\WooCommercePOS\MollieTerminal\init();
expect( isset( $GLOBALS['hooks']['woocommerce_payment_gateways'], $GLOBALS['hooks']['init'], $GLOBALS['hooks']['mtfwc_sweep_stale_payments'] ) && ! isset( $GLOBALS['hooks']['admin_notices'] ), 'Pro 2.0.9: gateway, adoption pass and sweep, no notice' );
echo "PASS: the extension runs on WooCommerce POS Pro 2.0.9 and newer only.\n";
