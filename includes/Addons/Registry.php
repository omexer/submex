<?php

namespace Submex\Addons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The add-ons the Add-ons screen lists, from the `submex_addons` filter. A new add-on
 * registers itself there; the screen and the REST API need no change.
 *
 * Entry fields (keyed by id):
 * - name, description: plain text.
 * - icon: image URL (a data: SVG is fine); the card shows the name's initial without one.
 * - requires_pro: bool. Shown with a "Requires Submex Pro" badge and a disabled toggle
 *   while Pro is not active.
 * - status: string, or callable(): string — a short line such as "12 active licences".
 * - settings_url: where the add-on is configured, shown while it is on.
 * - disable_warning: string or callable(): string. When set, switching off asks first.
 * - actions: id => { label, description, confirm (phrase the admin must type),
 *   available (bool or callable(): bool), callback (callable(): array{message: string}|\WP_Error) }.
 *
 * Core lists the add-ons Pro provides, so they show (locked) without Pro; Pro replaces
 * the entry with its own, same id, when it loads.
 */
final class Registry {

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function defaults(): array {
		return array(
			'software-licensing' => array(
				'name'         => __( 'Software Licensing', 'submex' ),
				'description'  => __( 'Sell plugins, themes and apps with licence keys, site activations and automatic updates.', 'submex' ),
				'requires_pro' => true,
			),
		);
	}

	/**
	 * @return array<string, array{id: string, name: string, description: string, icon: string, requires_pro: bool, status: mixed, settings_url: string, disable_warning: mixed, actions: array<string, array<string, mixed>>}>
	 */
	public static function all(): array {
		/**
		 * Filter the add-ons shown on the Add-ons screen.
		 *
		 * @param array<string, array<string, mixed>> $addons Keyed by id.
		 */
		$addons = (array) apply_filters( 'submex_addons', self::defaults() );
		$out    = array();

		foreach ( $addons as $id => $addon ) {
			$id = (string) $id;

			if ( ! Addons::is_valid_id( $id ) || ! is_array( $addon ) || '' === trim( (string) ( $addon['name'] ?? '' ) ) ) {
				continue;
			}

			$actions = array();
			foreach ( (array) ( $addon['actions'] ?? array() ) as $action_id => $action ) {
				if ( Addons::is_valid_id( (string) $action_id ) && is_array( $action ) && isset( $action['callback'] ) && is_callable( $action['callback'] ) ) {
					$actions[ (string) $action_id ] = $action;
				}
			}

			$out[ $id ] = array(
				'id'              => $id,
				'name'            => (string) $addon['name'],
				'description'     => (string) ( $addon['description'] ?? '' ),
				'icon'            => (string) ( $addon['icon'] ?? '' ),
				'requires_pro'    => ! empty( $addon['requires_pro'] ),
				'status'          => $addon['status'] ?? '',
				'settings_url'    => (string) ( $addon['settings_url'] ?? '' ),
				'disable_warning' => $addon['disable_warning'] ?? '',
				'actions'         => $actions,
			);
		}

		uasort( $out, static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		return $out;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * What the screen draws: callables resolved, callbacks left out.
	 *
	 * @param array<string, mixed> $addon
	 * @return array<string, mixed>
	 */
	public static function describe( array $addon ): array {
		$enabled = Addons::is_enabled( $addon['id'] );
		$locked  = $addon['requires_pro'] && ! Addons::pro_active();
		$resolve = static fn( $value ): string => is_callable( $value ) ? (string) $value() : (string) $value;

		$actions = array();
		foreach ( $addon['actions'] as $action_id => $action ) {
			$available = $action['available'] ?? true;
			$actions[] = array(
				'id'          => $action_id,
				'label'       => (string) ( $action['label'] ?? $action_id ),
				'description' => (string) ( $action['description'] ?? '' ),
				'confirm'     => (string) ( $action['confirm'] ?? '' ),
				'available'   => ! $locked && (bool) ( is_callable( $available ) ? $available() : $available ),
			);
		}

		return array(
			'id'              => $addon['id'],
			'name'            => $addon['name'],
			'description'     => $addon['description'],
			'icon'            => self::icon_url( $addon['icon'] ),
			'requires_pro'    => $addon['requires_pro'],
			'locked'          => $locked,
			'enabled'         => $enabled && ! $locked,
			// Only an add-on that actually loaded reports a status; a locked one has none.
			'status'          => $locked ? '' : $resolve( $addon['status'] ),
			'settings_url'    => $enabled && ! $locked ? $addon['settings_url'] : '',
			'disable_warning' => $locked ? '' : $resolve( $addon['disable_warning'] ),
			'actions'         => $actions,
		);
	}

	/**
	 * An http(s) URL or an image data: URI; anything else is dropped. Drawn in <img>, where an SVG's scripts never run.
	 */
	public static function icon_url( string $icon ): string {
		if ( str_starts_with( $icon, 'data:image/' ) ) {
			return 1 === preg_match( '#^data:image/(svg\+xml|png|jpeg|gif|webp)(;base64)?,#', $icon ) ? $icon : '';
		}

		return esc_url_raw( $icon, array( 'http', 'https' ) );
	}

	/**
	 * Runs an add-on action after its confirmation phrase was typed.
	 *
	 * @return array{message: string}|\WP_Error
	 */
	public static function run_action( string $id, string $action_id, string $confirm ) {
		$addon = self::get( $id );
		if ( null === $addon ) {
			return new \WP_Error( 'submex_addon_unknown', __( 'Unknown add-on.', 'submex' ), array( 'status' => 404 ) );
		}

		$action = $addon['actions'][ $action_id ] ?? null;
		if ( null === $action ) {
			return new \WP_Error( 'submex_addon_action_unknown', __( 'Unknown action.', 'submex' ), array( 'status' => 404 ) );
		}

		$described = array_values( array_filter( self::describe( $addon )['actions'], static fn( array $a ): bool => $a['id'] === $action_id ) )[0];
		if ( ! $described['available'] ) {
			return new \WP_Error( 'submex_addon_action_unavailable', __( 'This action is not available right now.', 'submex' ), array( 'status' => 409 ) );
		}

		if ( '' !== $described['confirm'] && ! hash_equals( $described['confirm'], trim( $confirm ) ) ) {
			return new \WP_Error(
				'submex_addon_action_unconfirmed',
				/* translators: %s: phrase to type */
				sprintf( __( 'Type %s to confirm.', 'submex' ), $described['confirm'] ),
				array( 'status' => 400 )
			);
		}

		$result = call_user_func( $action['callback'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array( 'message' => (string) ( is_array( $result ) ? ( $result['message'] ?? '' ) : '' ) );
	}
}
