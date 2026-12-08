<?php
namespace WCPOS\WooCommercePOS\MollieTerminal\Server;

use WCPOS\WooCommercePOS\MollieTerminal\Settings;

final class Pos_Reader_Settings {
	// Seed once without replacing reader choices already made in POS.
	public const MIGRATED_OPTION = 'mtfwc_pos_reader_settings_migrated';

	public static function migrate_once(): void {
		if ( get_option( self::MIGRATED_OPTION ) ) { return; }
		self::mirror( new Settings(), false );
		update_option( self::MIGRATED_OPTION, MTFWC_VERSION, false );
	}

	// Through Pro's writer, which merges into Free's gateway settings (sanitized: empty and non-string
	// reader ids are dropped) without touching other gateways or keys.
	public static function mirror( Settings $settings, bool $overwrite = true ): void {
		wcpos_pro_save_reader_settings(
			Settings::GATEWAY_ID,
			array(
				'default_reader'  => $settings->default_terminal_id(),
				'allowed_readers' => (array) $settings->get( 'enabled_terminals', array() ),
				// Effective lock only: a lock with no default would leave the till with no reader.
				'lock_to_default' => $settings->lock_terminal(),
			),
			$overwrite
		);
	}
}
