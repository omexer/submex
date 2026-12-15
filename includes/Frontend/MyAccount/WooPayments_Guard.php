<?php

namespace Submex\Frontend\MyAccount;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps My Account → Subscriptions reachable while WooPayments is active.
 *
 * WooPayments retired its built-in subscriptions and, unless WooCommerce Subscriptions is active,
 * removes the "subscriptions" tab and redirects that endpoint to the dashboard. It goes by slug
 * alone, so it hides ours too. Its callbacks are taken off only where they would act on our
 * endpoint; whatever else it blocks stays blocked.
 */
class WooPayments_Guard {

	private const DISABLER = 'WC_Payments_Subscriptions_Disabler';

	public function register(): void {
		// Each just before WooPayments' own callback: 99, 1 and 5.
		add_filter( 'woocommerce_account_menu_items', array( $this, 'keep_menu_item' ), 98 );
		add_action( 'pre_get_posts', array( $this, 'keep_query' ), 0 );
		add_action( 'template_redirect', array( $this, 'keep_page' ), 4 );
	}

	/**
	 * @param array<string, string> $items
	 * @return array<string, string>
	 */
	public function keep_menu_item( $items ) {
		$this->unhook( 'woocommerce_account_menu_items', 'remove_account_menu_item', 99 );

		return $items;
	}

	/**
	 * @param \WP_Query $query
	 */
	public function keep_query( $query ): void {
		if ( $query->is_main_query() && '' !== (string) $query->get( Account_Endpoint::ENDPOINT ) ) {
			$this->unhook( 'pre_get_posts', 'maybe_redirect_subscription_endpoints', 1 );
		}
	}

	public function keep_page(): void {
		if ( is_wc_endpoint_url( Account_Endpoint::ENDPOINT ) ) {
			$this->unhook( 'template_redirect', 'maybe_redirect_account_endpoints', 5 );
		}
	}

	/**
	 * WooPayments keeps no reference to the object it hooks, so it has to be found among the callbacks.
	 */
	private function unhook( string $hook, string $method, int $priority ): void {
		global $wp_filter;

		if ( ! class_exists( self::DISABLER, false ) || ! isset( $wp_filter[ $hook ] ) ) {
			return;
		}

		foreach ( $wp_filter[ $hook ]->callbacks[ $priority ] ?? array() as $callback ) {
			$function = $callback['function'];

			if ( is_array( $function ) && is_a( $function[0], self::DISABLER ) && $method === $function[1] ) {
				remove_filter( $hook, $function, $priority );
			}
		}
	}
}
