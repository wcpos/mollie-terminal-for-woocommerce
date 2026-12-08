<?php
function expect( $condition, $message = 'expectation failed' ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
class WC_Payment_Gateway {
	public $id, $method_title, $method_description, $supports, $title, $description, $form_fields;
	public function init_settings() {}
	public function get_option( $key, $default = '' ) { return $default; }
	public function admin_options() {}
}
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][$hook][$priority][] = $callback; }
function wcpos_pro_register_server_provider( $gateway, $adapter ) {}
function admin_url( $path ) { return 'https://shop.example/admin/' . $path; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html__( $text, $domain ) { return esc_html( $text ); }
function esc_url( $url ) { return $url; }
require_once __DIR__ . '/stubs/wcpos-pro-server.php';
require_once __DIR__ . '/../../includes/Settings.php';
expect( file_exists( __DIR__ . '/../../includes/Server/Pos_Reader_Settings.php' ), 'reader settings bridge is missing' );
require_once __DIR__ . '/../../includes/Server/Pos_Reader_Settings.php';
use WCPOS\WooCommercePOS\MollieTerminal\Server\Pos_Reader_Settings as Readers;
use WCPOS\WooCommercePOS\MollieTerminal\Settings;
define( 'MTFWC_VERSION', 'test-version' );
// Pro's reader-settings writer (Reader_Curation::save(), Pro 2.0.9): it merges into Free's gateway
// settings through the Section, which sanitizes (drops empty and non-string reader ids) and keeps the
// other gateways' settings. Each call is recorded here.
function wcpos_pro_save_reader_settings( string $gateway_id, array $values, bool $overwrite = true ): void { $GLOBALS['reader_saves'][] = array( $gateway_id, $values, $overwrite ); }
function last_reader_save(): array { return end( $GLOBALS['reader_saves'] ); }
$gateway = Settings::GATEWAY_ID;
$legacy = array( 'default_terminal_id' => 'term_A', 'enabled_terminals' => array( 'term_B' ), 'lock_terminal' => 'yes' );
$options[ 'woocommerce_' . $gateway . '_settings' ] = $legacy;
Readers::migrate_once();
expect( array( array( $gateway, array( 'default_reader' => 'term_A', 'allowed_readers' => array( 'term_B' ), 'lock_to_default' => true ), false ) ) === $reader_saves, 'the one-time seed sends the raw values, without the default appended, and fills only missing keys' );
expect( MTFWC_VERSION === get_option( Readers::MIGRATED_OPTION ), 'migration marker' );
$options[ 'woocommerce_' . $gateway . '_settings' ] = array();
Readers::migrate_once();
expect( 1 === count( $reader_saves ), 'second migration is a no-op' );
Readers::mirror( new Settings( array( 'default_terminal_id' => 'term_C', 'enabled_terminals' => array( 'term_D' ), 'lock_terminal' => 'no' ) ) );
expect( array( $gateway, array( 'default_reader' => 'term_C', 'allowed_readers' => array( 'term_D' ), 'lock_to_default' => false ), true ) === last_reader_save(), 'a save overwrites the reader fields' );
Readers::mirror( new Settings( array( 'default_terminal_id' => '', 'enabled_terminals' => '', 'lock_terminal' => 'yes' ) ) );
expect( array( '' ) === last_reader_save()[1]['allowed_readers'] && false === last_reader_save()[1]['lock_to_default'], 'an empty raw multiselect goes as a list (Free drops the empty id); a lock needs a default' );
require_once __DIR__ . '/../../includes/Server/Registration.php';
require_once __DIR__ . '/../../includes/Server/Mollie_Server_Provider.php';
require_once __DIR__ . '/../../includes/Gateway.php';
// The gateway exists only behind the Pro gate, so its copy and its mirror never ask about Pro.
$ui = new \WCPOS\WooCommercePOS\MollieTerminal\Gateway();
expect( ! isset( $ui->form_fields['enabled'] ), 'the web-checkout switch is gone' );
$hook = 'woocommerce_update_options_payment_gateways_' . $gateway;
expect( array( $ui, 'mirror_pos_reader_settings' ) === ( $hooks[$hook][20][0] ?? null ), 'mirror after gateway save' );
expect( ! isset( $ui->form_fields['enabled_terminals'] ), 'unavailable terminal list omits multiselect' );
foreach ( array( 'default_terminal_id', 'lock_terminal' ) as $field ) {
	expect( false !== strpos( $ui->form_fields[$field]['description'], 'checkout terminal tile' ), 'tile settings copy' );
}
$options[ 'woocommerce_' . $gateway . '_settings' ] = $legacy;
$ui->mirror_pos_reader_settings();
expect( array( 'term_B' ) === last_reader_save()[1]['allowed_readers'], 'mirror reads saved allowlist even when field omitted' );
ob_start(); $ui->admin_options(); $html = ob_get_clean();
expect( false !== strpos( $html, 'wcpos/v2/payments/webhook?provider=mollie' ), 'Pro diagnostics URL' );
expect( false === strpos( $html, 'legacy checkout only' ), 'no Pro-less guidance: the gateway does not exist without Pro' );
$options[ 'woocommerce_' . $gateway . '_settings' ] = array();
$ui->mirror_pos_reader_settings();
expect( array() === last_reader_save()[1]['allowed_readers'] && '' === last_reader_save()[1]['default_reader'], 'every save mirrors' );
echo "server-reader-settings ok\n";
