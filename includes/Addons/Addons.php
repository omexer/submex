<?php

namespace Submex\Addons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which add-ons are switched on. Public API: Pro reads is_enabled() while it boots to
 * decide whether to load an add-on at all.
 *
 * One autoloaded option holds the list of enabled ids; everything is off by default.
 * Turning an add-on off never deletes its data — that is a separate, explicit action.
 */
final class Addons {

	public const OPTION = 'submex_enabled_addons';

	/**
	 * @return string[]
	 */
	public static function enabled_ids(): array {
		$ids = get_option( self::OPTION, array() );

		return is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'strval', $ids ), array( self::class, 'is_valid_id' ) ) ) ) : array();
	}

	public static function is_enabled( string $id ): bool {
		return in_array( $id, self::enabled_ids(), true );
	}

	/**
	 * Whether Submex Pro has booted. Add-ons that need it can't be switched on without it.
	 */
	public static function pro_active(): bool {
		return did_action( 'submex_pro_loaded' ) > 0;
	}

	/**
	 * Switches an add-on on or off and fires submex_addon_enabled / submex_addon_disabled
	 * after the option is saved. No-op when it is already in that state.
	 *
	 * @return true|\WP_Error
	 */
	public static function set_enabled( string $id, bool $enabled ) {
		$addon = Registry::get( $id );

		if ( null === $addon ) {
			return new \WP_Error( 'submex_addon_unknown', __( 'Unknown add-on.', 'submex' ), array( 'status' => 404 ) );
		}

		if ( $enabled && $addon['requires_pro'] && ! self::pro_active() ) {
			return new \WP_Error( 'submex_addon_requires_pro', __( 'This add-on requires Submex Pro.', 'submex' ), array( 'status' => 409 ) );
		}

		$ids = self::enabled_ids();

		if ( in_array( $id, $ids, true ) === $enabled ) {
			return true;
		}

		$ids = $enabled ? array_merge( $ids, array( $id ) ) : array_values( array_diff( $ids, array( $id ) ) );
		update_option( self::OPTION, $ids, true );

		if ( $enabled ) {
			/**
			 * An add-on was switched on. Runs in the request that switched it, after the
			 * option is saved: the place for an add-on to install or upgrade its tables.
			 *
			 * @param string $id
			 */
			do_action( 'submex_addon_enabled', $id );
		} else {
			/**
			 * An add-on was switched off. Its data stays; undo schedules here, not data.
			 *
			 * @param string $id
			 */
			do_action( 'submex_addon_disabled', $id );
		}

		return true;
	}

	public static function is_valid_id( string $id ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $id );
	}
}
