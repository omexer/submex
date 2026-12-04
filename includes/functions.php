<?php
/**
 * Global functions that are part of the public API, for extensions that should not
 * depend on Submex class names.
 *
 * @package Submex
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'submex_is_quiet' ) ) {
	/**
	 * Whether the current code runs inside `Submex\Plugin::quietly()`. Listeners on Submex
	 * lifecycle hooks that email, notify, tag or grant access return early when it is true.
	 */
	function submex_is_quiet(): bool {
		return \Submex\Plugin::is_quiet();
	}
}
