<?php
/**
 * WooPayments hides "its" subscriptions from My Account by endpoint slug, which is also ours:
 * the tab, the list and a subscription's page must survive it, and what it hides of its own must not.
 *
 * @package Submex
 */

use Submex\Frontend\MyAccount\Account_Endpoint;

require __DIR__ . '/bootstrap.php';

// The real class where the plugin is installed (it need not be active), else a stand-in with the same hooks.
$real = WP_PLUGIN_DIR . '/woocommerce-payments/includes/subscriptions/class-wc-payments-subscriptions-disabler.php';

if ( ! class_exists( 'WC_Payments_Subscriptions_Disabler' ) && is_readable( $real ) ) {
	require_once $real;
}

if ( ! class_exists( 'WC_Payments_Subscriptions_Disabler' ) ) {
	// phpcs:ignore
	class WC_Payments_Subscriptions_Disabler {
		public function init_hooks() {
			add_filter( 'woocommerce_account_menu_items', array( $this, 'remove_account_menu_item' ), 99 );
			add_action( 'pre_get_posts', array( $this, 'maybe_redirect_subscription_endpoints' ), 1 );
			add_action( 'template_redirect', array( $this, 'maybe_redirect_account_endpoints' ), 5 );
		}

		public function remove_account_menu_item( $items ) {
			unset( $items[ get_option( 'woocommerce_myaccount_subscriptions_endpoint', 'subscriptions' ) ] );
			return $items;
		}

		public function maybe_redirect_subscription_endpoints( $query ) {
			foreach ( array( 'subscriptions', 'view-subscription' ) as $slug ) {
				if ( $query->is_main_query() && ! empty( $query->get( $slug ) ) ) {
					$this->redirect( 'myaccount' );
				}
			}
		}

		public function maybe_redirect_account_endpoints() {
			foreach ( array( 'subscriptions', 'view-subscription' ) as $slug ) {
				if ( $this->is_endpoint_url( $slug ) ) {
					$this->redirect( 'myaccount' );
				}
			}
		}

		protected function redirect( $target ) {}

		protected function is_endpoint_url( $endpoint ) {
			return is_wc_endpoint_url( $endpoint );
		}
	}
}

// Records the redirect instead of sending it and exiting.
$disabler = new class() extends WC_Payments_Subscriptions_Disabler {
	public int $redirects = 0;

	protected function redirect( $target ) {
		++$this->redirects;
	}
};

$hooks = array(
	'woocommerce_account_menu_items' => array( 'remove_account_menu_item', 99 ),
	'pre_get_posts'                  => array( 'maybe_redirect_subscription_endpoints', 1 ),
	'template_redirect'              => array( 'maybe_redirect_account_endpoints', 5 ),
);

// An active WooPayments would redirect and end the test before ours is asked.
foreach ( $hooks as $hook => [ $method, $priority ] ) {
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? array() as $callback ) {
		if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WC_Payments_Subscriptions_Disabler ) {
			remove_filter( $hook, $callback['function'], $priority );
		}
	}
}

// Not under test, and it ends the request when the URL is not the one it would build.
remove_action( 'template_redirect', 'redirect_canonical' );

$account = wc_get_page_id( 'myaccount' );

/**
 * Runs one My Account request through the main query and template_redirect; returns how often WooPayments redirected it.
 */
$visit = static function ( array $vars ) use ( $disabler, $hooks, $account ): int {
	global $wp, $wp_query, $wp_the_query;

	foreach ( $hooks as $hook => [ $method, $priority ] ) {
		remove_filter( $hook, array( $disabler, $method ), $priority );
	}

	$disabler->init_hooks();
	$disabler->redirects = 0;

	$wp->query_vars = array( 'page_id' => $account ) + $vars;
	$wp_the_query   = new WP_Query();
	$wp_query       = $wp_the_query;
	$wp_query->query( $wp->query_vars );
	do_action( 'template_redirect' );

	return $disabler->redirects;
};

$check( 'the list is not redirected away', 0 === $visit( array( Account_Endpoint::ENDPOINT => '' ) ), $disabler->redirects );
$check( 'nor is a subscription\'s page', 0 === $visit( array( Account_Endpoint::ENDPOINT => '123' ) ), $disabler->redirects );
$check( 'WooPayments still blocks its own subscription page', $visit( array( 'view-subscription' => '123' ) ) > 0, $disabler->redirects );

$items = wc_get_account_menu_items();
$keys  = array_keys( $items );
$check( 'the Subscriptions tab stays in the menu', isset( $items[ Account_Endpoint::ENDPOINT ] ), $keys );
$check( 'directly under Orders', array_search( 'orders', $keys, true ) + 1 === array_search( Account_Endpoint::ENDPOINT, $keys, true ), $keys );

// A store's own choice to hide the tab is not WooPayments' and stays respected.
$hide = static function ( $items ) {
	unset( $items[ Account_Endpoint::ENDPOINT ] );
	return $items;
};
add_filter( 'woocommerce_account_menu_items', $hide, 50 );
$check( 'a store that hides the tab itself still can', ! isset( wc_get_account_menu_items()[ Account_Endpoint::ENDPOINT ] ) );

submex_test_done( $fail );
