<?php

namespace Submex\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * For a checkout gateway whose settings all live in Submex's panel on its WooCommerce page
 * (Admin\Gateway_Panel). Once the panel takes the Enable switch there, WooCommerce's own form
 * has nothing left to show or save: it keeps its header and description, but not an empty
 * table or a "Save changes" that would save nothing beside the panel's own.
 */
trait Settings_In_Panel {

	/**
	 * @return void
	 */
	public function admin_options() {
		if ( $this->get_form_fields() ) {
			parent::admin_options();
			return;
		}

		// Read by WooCommerce's settings view after this runs, as its own React sections do.
		$GLOBALS['hide_save_button'] = true;

		ob_start();
		parent::admin_options();

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's own escaped header markup, with only its empty table taken out.
		echo str_replace( '<table class="form-table"></table>', '', (string) ob_get_clean() );
	}
}
