<?php

namespace Submex\Admin;

use Submex\Addons\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Add-ons screen: optional features that load only while switched on.
 *
 * The React route (src/addons) draws the cards and toggles. This server-rendered copy is
 * the fallback the shell replaces, read-only: switching needs the confirmation dialog.
 */
class Addons_Page {

	public const SLUG = Menu::SLUG . '-addons';

	public function register(): void {
		// After Integrations (30), before Help (90) and Settings (95).
		add_action( 'admin_menu', array( $this, 'add_page' ), 31 );
	}

	public function add_page(): void {
		add_submenu_page(
			Menu::PARENT,
			__( 'Add-ons', 'submex' ),
			__( 'Add-ons', 'submex' ),
			Menu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'submex' ) );
		}

		App_Host::start( self::SLUG );
		$this->render_screen();
		App_Host::end();
	}

	private function render_screen(): void {
		Page_Shell::open(
			__( 'Add-ons', 'submex' ),
			__( 'Optional features. An add-on that is off loads nothing; turning it off keeps its data.', 'submex' )
		);

		echo '<div class="submex-grid">';

		foreach ( Registry::all() as $addon ) {
			$this->render_card( Registry::describe( $addon ) );
		}

		echo '</div>';

		Page_Shell::close();
	}

	/**
	 * @param array<string, mixed> $addon
	 */
	private function render_card( array $addon ): void {
		$name  = (string) $addon['name'];
		$first = strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 ) );

		echo '<div class="submex-tile"><div class="submex-tile__top">';

		if ( '' !== $addon['icon'] ) {
			printf( '<span class="submex-tile__icon" aria-hidden="true"><img src="%s" alt="" width="40" height="40"></span>', esc_url( (string) $addon['icon'], array( 'http', 'https', 'data' ) ) );
		} else {
			printf( '<span class="submex-tile__icon" aria-hidden="true">%s</span>', esc_html( $first ) );
		}

		printf( '<div><h3 class="submex-tile__title">%s</h3>', esc_html( $name ) );

		if ( '' !== $addon['status'] ) {
			printf( '<p class="submex-tile__meta">%s</p>', esc_html( (string) $addon['status'] ) );
		}

		echo '</div></div>';
		printf( '<p class="submex-tile__body">%s</p>', esc_html( (string) $addon['description'] ) );

		if ( $addon['locked'] ) {
			$badge = array( '', __( 'Requires Submex Pro', 'submex' ) );
		} elseif ( $addon['enabled'] ) {
			$badge = array( 'submex-badge--good', __( 'On', 'submex' ) );
		} else {
			$badge = array( '', __( 'Off', 'submex' ) );
		}

		printf( '<div class="submex-tile__foot"><span class="submex-badge %s">%s</span></div></div>', esc_attr( $badge[0] ), esc_html( $badge[1] ) );
	}
}
