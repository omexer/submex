<?php
/**
 * Stripe outcomes that arrive without the customer: an unknown charge is matched to its own
 * attempt only, a payment made on the pay page counts even if they never came back, slow
 * debits wait instead of failing, the store's own errors are not the customer's decline,
 * refunds reach Stripe, and switching Stripe off keeps saved cards renewing.
 *
 * @package Submex
 */

use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Stripe\Stripe_Checkout_Gateway;
use Submex\Gateways\Stripe\Stripe_Client;
use Submex\Gateways\Stripe\Stripe_Gateway;

require __DIR__ . '/bootstrap.php';

$stripe = new class( 'sk_test_harness' ) extends Stripe_Client {
	public array $calls  = array();
	public array $routes = array();

	public function post( string $path, array $params, string $idempotency_key = '' ): array {
		$this->calls[] = array( 'POST ' . $path, $params, $idempotency_key );
		return $this->answer( 'POST ' . $path );
	}

	public function get( string $path ): array {
		$this->calls[] = array( 'GET ' . $path, array(), '' );
		return $this->answer( 'GET ' . $path );
	}

	public function sent( string $request ): array {
		return array_values( array_filter( $this->calls, static fn( $c ) => str_starts_with( $c[0], $request ) ) );
	}

	private function answer( string $request ): array {
		foreach ( $this->routes as $prefix => $response ) {
			if ( str_starts_with( $request, $prefix ) ) {
				return $response;
			}
		}

		return array( 'ok' => false, 'status' => 404, 'body' => array(), 'error' => 'unrouted: ' . $request, 'code' => '' );
	}
};

$ok   = static fn( array $body ): array => array( 'ok' => true, 'status' => 200, 'body' => $body, 'error' => '', 'code' => '' );
$err  = static fn( int $status, string $code ): array => array( 'ok' => false, 'status' => $status, 'body' => array(), 'error' => $code, 'code' => $code );
$made = array();

add_filter( 'submex_gateway_for_subscription', static fn( $gateway, $s ) => Stripe_Gateway::ID === $s->get_payment_method() ? new Stripe_Gateway( $stripe ) : $gateway, 10, 2 );

$subscribe = static function () use ( &$made ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( 'USD' );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Stripe_Gateway::ID );
	$s->set_billing_email( 'sb-unattended@example.test' );
	$s->update_meta_data( '_submex_site_url', get_option( 'siteurl' ) );
	$s->update_meta_data( Stripe_Gateway::META_CUSTOMER, 'cus_saved' );
	$s->update_meta_data( Stripe_Gateway::META_METHOD, 'pm_saved' );

	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Unattended probe', 'product_id' => submex_test_product()->get_id(), 'quantity' => 1, 'subtotal' => '29', 'total' => '29' ) );
	$s->add_item( $item );
	$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
	$s->transition_to( Subscription_Status::Pending );
	$s->calculate_totals( false );
	$s->save();
	$s->transition_to( Subscription_Status::Active );
	$s->save();
	$made[] = $s;

	return $s;
};

$renewal = static function ( Subscription $s ): ?WC_Order {
	$orders = array_values(
		array_filter(
			wc_get_orders( array( 'limit' => -1, 'type' => 'shop_order', 'created_via' => 'submex_renewal' ) ),
			static fn( $o ) => (int) $o->get_meta( '_submex_subscription_id' ) === $s->get_id()
		)
	);

	return $orders[0] ?? null;
};

$process = static function ( Subscription $s ): Subscription {
	\Submex\Plugin::instance()->get( 'processor' )->process( $s->get_id() );

	return wc_get_order( $s->get_id() );
};

$slot = static function ( Subscription $s, int $index = 0 ): ?object {
	return \Submex\Plugin::instance()->get( 'charge_slots' )->find( $s->get_id(), $index );
};

echo "\n1. An unknown outcome is matched to its own attempt\n";
$gateway        = new Stripe_Gateway( $stripe );
$s              = $subscribe();
$stripe->routes = array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array( array( 'id' => 'pi_other_period', 'status' => 'succeeded', 'created' => time() ) ) ) ) );
$stripe->calls  = array();
$gateway->reconcile( $s, 'key-this-attempt' );
$query = urldecode( $stripe->sent( 'GET /v1/payment_intents/search' )[0][0] ?? '' );
$check( 'Stripe is searched by this attempt\'s key, not the subscription', str_contains( $query, 'metadata["submex_key"]:"key-this-attempt"' ), $query );
$stripe->routes = array( 'POST /v1/payment_intents' => $ok( array( 'id' => 'pi_new', 'status' => 'succeeded' ) ) );
$stripe->calls  = array();
$probe          = wc_create_order();
$probe->set_currency( 'USD' );
$probe->set_total( '29' );
$probe->save();
$made[] = $probe;
$gateway->charge_renewal( $s, $probe, 'key-sent' );
$check( 'and every charge carries its key for that search', 'key-sent' === ( $stripe->sent( 'POST /v1/payment_intents' )[0][1]['metadata']['submex_key'] ?? '' ) );

// A charge sent by the previous version, left charging across the upgrade.
$s              = $subscribe();
$stripe->routes = array( 'POST /v1/payment_intents' => $err( 500, 'api_error' ) );
\Submex\Plugin::instance()->get( 'processor' )->process( $s->get_id() );
$open           = \Submex\Plugin::instance()->get( 'charge_slots' )->latest_unsettled( $s->get_id() );
$stripe->routes = array(
	'GET /v1/payment_intents/search?query=' . rawurlencode( 'metadata["submex_key"]' ) => $ok( array( 'data' => array() ) ),
	'GET /v1/payment_intents/search'                                                  => $ok(
		array(
			'data' => array(
				array( 'id' => 'pi_old_other', 'status' => 'succeeded', 'created' => time(), 'metadata' => array( 'submex_subscription' => (string) $s->get_id(), 'submex_order' => '999999' ) ),
				array( 'id' => 'pi_old_this', 'status' => 'succeeded', 'created' => time(), 'metadata' => array( 'submex_subscription' => (string) $s->get_id(), 'submex_order' => (string) $open->renewal_order_id ) ),
			),
		)
	),
);
$verdict = ( new Stripe_Gateway( $stripe ) )->reconcile( $s, 'key-from-before' );
$check( 'an older charge with no key is found by its own renewal order', $verdict && $verdict->is_success() && 'pi_old_this' === $verdict->reference, $verdict ? $verdict->describe() : null );

// Stripe's list is missing from a 200 (a proxy's page, a body cut short): nothing is known, so nothing is sent.
$unreadable = array(
	'the search'          => array( 'GET /v1/payment_intents/search' => $ok( array() ) ),
	'the search for older charges' => array(
		'GET /v1/payment_intents/search?query=' . rawurlencode( 'metadata["submex_key"]' ) => $ok( array( 'data' => array() ) ),
		'GET /v1/payment_intents/search' => $ok( array() ),
	),
);
foreach ( $unreadable as $what => $routes ) {
	$s              = $subscribe();
	$stripe->routes = array( 'POST /v1/payment_intents' => $err( 500, 'api_error' ) );
	$process( $s );
	$stripe->calls  = array();
	$stripe->routes = $routes + array( 'POST /v1/payment_intents' => $ok( array( 'id' => 'pi_second_charge', 'status' => 'succeeded' ) ) );
	$process( $s );
	$check( "an unreadable answer to {$what} is not \"no record\": the charge is not sent again", array() === $stripe->sent( 'POST /v1/payment_intents' ) && 'charging' === ( $slot( $s )->state ?? '' ), array( $stripe->calls, $slot( $s )->state ?? null ) );
	$stripe->routes = array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array() ) ) ) + $stripe->routes;
	$process( $s );
	$check( '… and once Stripe says it has none, it is sent', 1 === count( $stripe->sent( 'POST /v1/payment_intents' ) ) && 'paid' === ( $slot( $s )->state ?? '' ), $stripe->calls );
}

$conflict = static fn( $pre, $args, $url ) => str_starts_with( $url, 'https://api.stripe.com' )
	? array( 'headers' => array(), 'body' => wp_json_encode( array( 'error' => array( 'type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters.' ) ) ), 'response' => array( 'code' => 400, 'message' => 'Bad Request' ), 'cookies' => array(), 'filename' => null )
	: $pre;
add_filter( 'pre_http_request', $conflict, 10, 3 );
$result = ( new Stripe_Gateway( new Stripe_Client( 'sk_test_conflict' ) ) )->charge_renewal( $subscribe(), $probe, 'key-conflict' );
remove_filter( 'pre_http_request', $conflict, 10 );
$check( 'Stripe\'s idempotency conflict, which has no code, is retried and not a decline', $result->is_transient(), $result->describe() );

echo "\n2. Paid on the pay page, never came back\n";
$s              = $subscribe();
$stripe->routes = array( 'POST /v1/payment_intents' => $err( 402, 'authentication_required' ) );
$s              = $process( $s );
$order          = $renewal( $s );
$check( 'the renewal waits for the customer', $order && Subscription_Status::OnHold === $s->get_status_enum(), $s->get_status() );
$order->update_meta_data( '_submex_stripe_session', 'cs_paid_page' );
$order->save();
$stripe->routes = array(
	'GET /v1/checkout/sessions/cs_paid_page' => $ok( array( 'id' => 'cs_paid_page', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_saved', 'payment_intent' => array( 'id' => 'pi_paid_page', 'payment_method' => 'pm_new_card' ) ) ),
	'POST /v1/payment_intents'               => $ok( array( 'id' => 'pi_second_charge', 'status' => 'succeeded' ) ),
);
$stripe->calls = array();
( new Stripe_Checkout_Gateway( $stripe ) )->check_session( $order->get_id() );
$order = wc_get_order( $order->get_id() );
$s     = wc_get_order( $s->get_id() );
$check( 'the scheduled check finds the payment', $order->is_paid() && 'pi_paid_page' === $order->get_transaction_id(), array( $order->get_status(), $order->get_transaction_id() ) );
$check( 'and the subscription is active again', Subscription_Status::Active === $s->get_status_enum(), $s->get_status() );
$check( 'without charging the card a second time', array() === $stripe->sent( 'POST /v1/payment_intents' ), $stripe->calls );

$s              = $subscribe();
$stripe->routes = array( 'POST /v1/payment_intents' => $err( 402, 'card_declined' ) );
$s              = $process( $s );
$order          = $renewal( $s );
$order->update_meta_data( '_submex_stripe_session', 'cs_paid_page' );
$order->save();
$stripe->routes = array(
	'GET /v1/checkout/sessions/cs_paid_page' => $ok( array( 'id' => 'cs_paid_page', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_saved', 'payment_intent' => array( 'id' => 'pi_paid_page', 'payment_method' => 'pm_new_card' ) ) ),
	'POST /v1/payment_intents'               => $ok( array( 'id' => 'pi_second_charge', 'status' => 'succeeded' ) ),
);
$stripe->calls = array();
$result        = ( new Stripe_Gateway( $stripe ) )->charge_renewal( $s, $order, 'key-retry' );
$check( 'a retry of a renewal already paid on its page takes no second payment', $result->is_success() && 'pi_paid_page' === $result->reference && array() === $stripe->sent( 'POST /v1/payment_intents' ), $result->describe() );
$check( 'and renewals follow the card the customer paid with', 'pm_new_card' === wc_get_order( $s->get_id() )->get_meta( Stripe_Gateway::META_METHOD ) );

echo "\n2b. Paid on the pay page by a bank debit that takes days\n";
$session = static fn( string $intent, string $status = 'complete' ): array => array(
	'GET /v1/checkout/sessions/cs_debit' => $ok( array( 'id' => 'cs_debit', 'mode' => 'payment', 'status' => $status, 'payment_status' => 'paid' === $intent ? 'paid' : 'unpaid', 'customer' => 'cus_saved', 'payment_intent' => array( 'id' => 'pi_debit_page', 'status' => 'paid' === $intent ? 'succeeded' : $intent, 'payment_method' => 'pm_debit' ) ) ),
	'GET /v1/payment_intents/search'     => $ok( array( 'data' => array() ) ),
	'POST /v1/payment_intents'           => $ok( array( 'id' => 'pi_second_charge', 'status' => 'succeeded' ) ),
);
$page_pay = static function ( array $first_answer ) use ( $subscribe, $stripe, $process, $renewal ): array {
	$s              = $subscribe();
	$stripe->routes = array( 'POST /v1/payment_intents' => $first_answer );
	$s              = $process( $s );
	$order          = $renewal( $s );
	if ( ! $order ) {
		submex_test_abort( 'no renewal order to pay' );
	}
	$order->update_meta_data( '_submex_stripe_session', 'cs_debit' );
	$order->update_meta_data( '_submex_stripe_session_at', time() );
	$order->save();
	$stripe->calls = array();
	return array( $s, $order->get_id() );
};
$check_session = static fn( int $id ) => ( new Stripe_Checkout_Gateway( $stripe ) )->check_session( $id );
$returned      = static fn( int $id ) => ( new Stripe_Checkout_Gateway( $stripe ) )->complete_from_session( wc_get_order( $id ) );

// The automatic charge got no answer.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'processing' );
$returned( $id );
$process( $s );
$check( 'the order waits and no second charge is sent', 'on-hold' === wc_get_order( $id )->get_status() && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( wc_get_order( $id )->get_status(), $stripe->calls ) );
$stripe->routes = $session( 'requires_payment_method' );
$check_session( $id );
$check( 'when the bank refuses it the order fails', 'failed' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );
$process( $s );
$check( 'and the next run charges the saved card once', 1 === count( $stripe->sent( 'POST /v1/payment_intents' ) ) && 'paid' === ( $slot( $s )->state ?? '' ), array( $stripe->calls, $slot( $s )->state ?? null ) );

[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'processing' );
$check_session( $id );
$check( 'a customer who never came back is seen to have paid too', 'on-hold' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );
$stripe->routes = $session( 'paid' );
$check_session( $id );
$check( 'once it clears, the renewal is paid by it alone', wc_get_order( $id )->is_paid() && 'paid' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( wc_get_order( $id )->get_status(), $slot( $s )->state ?? null ) );

// Nothing has looked at the session yet, and a run gets there first.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'processing' );
$process( $s );
$check( 'a run that gets there first records the debit as pending instead of charging', 'pending' === ( $slot( $s )->state ?? '' ) && 'pi_debit_page' === wc_get_order( $id )->get_transaction_id() && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( $slot( $s )->state ?? null, $stripe->calls ) );

// An automatic charge is pending on the order; an older session expiring must not fail it.
$stripe->routes = $session( '', 'expired' );
$check_session( $id );
$check( 'a session the order is not waiting for does not fail it', 'on-hold' === wc_get_order( $id )->get_status() && 'pending' === ( $slot( $s )->state ?? '' ), wc_get_order( $id )->get_status() );

// The customer was asked to confirm, and paid by debit instead.
[ $s, $id ]     = $page_pay( $err( 402, 'authentication_required' ) );
$stripe->routes = $session( 'processing' );
$returned( $id );
$check( 'the confirmation link comes off, so it cannot be paid twice', ! wc_get_order( $id )->needs_payment() && '' === (string) wc_get_order( $id )->get_meta( '_submex_action_url' ) );
do_action( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, $id );
$check( 'and the confirmation deadline does not fail a payment that is clearing', 'on-hold' === wc_get_order( $id )->get_status() && 'charging' === ( $slot( $s )->state ?? '' ), array( wc_get_order( $id )->get_status(), $slot( $s )->state ?? null ) );
$stripe->routes = $session( 'canceled' );
$check_session( $id );
$check( 'if the bank refuses it, the renewal is declined as if never confirmed, not left waiting', 'failed' === wc_get_order( $id )->get_status() && 'failed' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( wc_get_order( $id )->get_status(), $slot( $s )->state ?? null ) );

// Paid again by debit after the decline: the slot has already failed, so the retries need the order off hold.
$stripe->routes = $session( 'processing' );
$returned( $id );
$held = wc_get_order( $id )->get_status();
$stripe->routes = $session( 'canceled' );
$check_session( $id );
$check( 'a second debit that fails does not leave the order on hold either', 'on-hold' === $held && 'failed' === wc_get_order( $id )->get_status(), array( $held, wc_get_order( $id )->get_status() ) );

// The store says neither was paid, while Stripe still has the debit in hand.
$not_paid = static function ( Subscription $s ) use ( $slot ): bool {
	return \Submex\Plugin::instance()->get( 'processor' )->resolve_unknown( $s->get_id(), (int) $slot( $s )->period_index, false );
};
foreach ( array( 'got no answer' => $err( 500, 'api_error' ), 'needed confirming' => $err( 402, 'authentication_required' ) ) as $what => $first ) {
	[ $s, $id ]     = $page_pay( $first );
	$stripe->routes = $session( 'processing' );
	$returned( $id );
	$check( "marked not paid after the automatic charge {$what}, the order fails", $not_paid( $s ) && 'failed' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );
	$check_session( $id );
	$check( '… and the session check does not put it back on hold', 'failed' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );
	$s = wc_get_order( $s->get_id() );
	if ( Subscription_Status::OnHold === $s->get_status_enum() ) {
		$s->transition_to( Subscription_Status::Active, 'Retrying, as the harness.' );
		$s->save();
	}
	$process( $s );
	$check( '… the next run finds the debit still clearing, so it waits for that instead of charging', 'pending' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( $slot( $s )->state ?? null, $stripe->calls ) );
	as_unschedule_all_actions( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $id, 'intent_id' => 'pi_debit_page' ) );
}

// The customer pays again while the debit marked not paid is still clearing: a second session would hide it.
wc_load_cart();
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'processing' ) + array( 'POST /v1/checkout/sessions' => $ok( array( 'id' => 'cs_second', 'url' => 'https://checkout.stripe.test/second' ) ) );
$returned( $id );
$not_paid( $s );
$pay = static fn( int $id ): array => ( new Stripe_Checkout_Gateway( $stripe ) )->process_payment( $id );
$out = $pay( $id );
$check( 'no second payment is started while a debit is clearing', 'failure' === $out['result'] && array() === $stripe->sent( 'POST /v1/checkout/sessions' ) && 'cs_debit' === wc_get_order( $id )->get_meta( '_submex_stripe_session' ), array( $out, wc_get_order( $id )->get_meta( '_submex_stripe_session' ) ) );
$open           = $stripe->routes;
$stripe->routes = array( 'GET /v1/checkout/sessions/cs_debit' => $err( 500, 'api_error' ) ) + $open;
$out            = $pay( $id );
$check( 'nor while Stripe cannot say', 'failure' === $out['result'] && array() === $stripe->sent( 'POST /v1/checkout/sessions' ), $out );
$stripe->routes = $session( 'paid' ) + $open;
$out            = $pay( $id );
$check( 'one that cleared meanwhile settles the renewal instead', 'success' === $out['result'] && wc_get_order( $id )->is_paid() && 'paid' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/checkout/sessions' ), array( $out, wc_get_order( $id )->get_status() ) );

[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'canceled' ) + $open;
$out            = $pay( $id );
$check( 'once the bank refuses it, the customer can pay again', 'success' === $out['result'] && 'cs_second' === wc_get_order( $id )->get_meta( '_submex_stripe_session' ), $out );
wc_clear_notices();

// Marked not paid, refused by the bank, then charged again: the closed session must not fail the new charge.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'processing' );
$returned( $id );
$not_paid( $s );
$stripe->routes = array( 'POST /v1/payment_intents' => $ok( array( 'id' => 'pi_new_debit', 'status' => 'processing' ) ) ) + $session( 'canceled' );
$process( $s );
$check_session( $id );
$check( 'the refused session does not fail the charge that replaced it', 'on-hold' === wc_get_order( $id )->get_status() && 'pending' === ( $slot( $s )->state ?? '' ), array( wc_get_order( $id )->get_status(), $slot( $s )->state ?? null ) );
as_unschedule_all_actions( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $id, 'intent_id' => 'pi_new_debit' ) );

// Paying early: the current period is paid for, so a refused debit must not hold the subscription.
$s = $subscribe();
$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) );
$s->save();
$stripe->routes = array( 'POST /v1/payment_intents' => $err( 402, 'authentication_required' ) );
\Submex\Plugin::instance()->get( 'processor' )->process( $s->get_id(), true );
$order = $renewal( $s );
$order->update_meta_data( '_submex_stripe_session', 'cs_debit' );
$order->update_meta_data( '_submex_stripe_session_at', time() );
$order->save();
$id             = $order->get_id();
$stripe->routes = $session( 'processing' );
$returned( $id );
$stripe->routes = $session( 'requires_payment_method' );
$check_session( $id );
$check( 'an early payment refused by the bank leaves the subscription active', Subscription_Status::Active === wc_get_order( $s->get_id() )->get_status_enum() && 'failed' === wc_get_order( $id )->get_status(), array( wc_get_order( $s->get_id() )->get_status(), wc_get_order( $id )->get_status() ) );

// The run cannot find out whether the customer paid.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/checkout/sessions/cs_debit' => $err( 500, 'api_error' ) ) + $session( 'processing' );
$process( $s );
$check( 'a session Stripe could not look up is not taken as unpaid', 'charging' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( $slot( $s )->state ?? null, $stripe->calls ) );

// The automatic charge turns out to be pending too, and is seen on every run.
$stripe->routes = array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array( array( 'id' => 'pi_auto', 'status' => 'processing', 'metadata' => array( 'submex_order' => (string) $id ) ) ) ) ) ) + $session( 'processing' );
$returned( $id );
$process( $s );
$process( $s );
$queued = count( as_get_scheduled_actions( array( 'hook' => Stripe_Gateway::ACTION_CHECK_INTENT, 'args' => array( 'order_id' => $id, 'intent_id' => 'pi_auto' ), 'status' => 'pending' ), 'ids' ) );
$check( 'a pending charge is watched by one check, however often it is seen', 1 === $queued, $queued );
as_unschedule_all_actions( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $id, 'intent_id' => 'pi_auto' ) );

// Stripe answers the session look-up with a 200 that is not a session.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/checkout/sessions/cs_debit' => $ok( array() ) ) + $session( 'paid' );
$process( $s );
$check( 'an unreadable session is not taken as unpaid either', 'charging' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( $slot( $s )->state ?? null, $stripe->calls ) );

// Back from Stripe, but Stripe could not be asked.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/checkout/sessions/cs_debit' => $err( 500, 'api_error' ) );
$returned( $id );
$stripe->routes = $session( '', 'expired' );
$check_session( $id );
$check( 'an unreadable session holds the order only until Stripe says it expired', 'failed' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );

global $wpdb;

echo "\n2c. The automatic charge landed, and the customer paid at Stripe as well\n";
$auto = static fn( string $status ): array => array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array( array( 'id' => 'pi_auto_landed', 'status' => $status ) ) ) ) );
// The follow-up look-up, as queued: run with its own arguments, or with an older start time.
$hook    = 'submex_stripe_check_charge';
$queued  = static function ( int $id ) use ( $hook ): ?array {
	foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ) ) as $action ) {
		if ( (int) ( $action->get_args()['order_id'] ?? 0 ) === $id ) {
			return $action->get_args();
		}
	}
	return null;
};
$look_up = static function ( int $id, int $age = 0 ) use ( $hook, $queued, $stripe ): void {
	$args = $queued( $id );
	if ( ! $args ) {
		return;
	}
	as_unschedule_all_actions( $hook, $args );
	$args['since'] -= $age;
	// Through the hook Action Scheduler runs, with the fake client behind it.
	$services = new ReflectionProperty( \Submex\Plugin::instance(), 'services' );
	$real     = $services->getValue( \Submex\Plugin::instance() );
	$services->setValue( \Submex\Plugin::instance(), array_merge( $real, array( 'stripe_client' => $stripe ) ) );
	do_action_ref_array( $hook, array_values( $args ) );
	$services->setValue( \Submex\Plugin::instance(), $real );
};
$notes   = static fn( int $id, string $needle ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => str_contains( $n->content, $needle ) ) );
$twice   = \Submex\Plugin::instance()->get( 'second_payments' );
$listed  = static fn( int $id ): bool => $twice && in_array( $id, array_map( static fn( $o ) => $o->get_id(), $twice->orders() ), true );

// No answer to the automatic charge, then the customer pays; Stripe's search shows the charge only later.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'paid' );
$returned( $id );
$check( 'the customer\'s payment settles the renewal', wc_get_order( $id )->is_paid() && 'pi_debit_page' === wc_get_order( $id )->get_transaction_id() && 'paid' === ( $slot( $s )->state ?? '' ) );
$check( 'and a look-up of the automatic charge is queued', null !== $queued( $id ) );
$look_up( $id );
$check( 'not found yet: nothing is said, and it is asked once more', 0 === $notes( $id, 'paid twice' ) && ! $listed( $id ) && null !== $queued( $id ) );
$stripe->routes = $auto( 'succeeded' ) + $session( 'paid' );
$look_up( $id );
$check( 'found: one order note names both payments', 1 === $notes( $id, 'pi_auto_landed' ) && 1 === $notes( $id, 'pi_debit_page' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
$check( 'the renewal is listed as needing attention', $listed( $id ) );
$check( 'and nothing more is queued', null === $queued( $id ) );
$returned( $id );
$check_session( $id );
$check( 'seen again, it is not noted twice', 1 === $notes( $id, 'pi_auto_landed' ) );
$both = $id;

// It never landed.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $session( 'paid' );
$returned( $id );
$look_up( $id );
$look_up( $id, 2 * HOUR_IN_SECONDS );
$check( 'nothing found after an hour: asked once more the next day', null !== $queued( $id ) );
$look_up( $id, 2 * DAY_IN_SECONDS );
$check( 'a charge Stripe never got is not reported', 0 === $notes( $id, 'paid twice' ) && ! $listed( $id ) && null === $queued( $id ) );

// Asked to confirm, and paid there: the automatic charge is at Stripe, but took nothing.
[ $s, $id ]     = $page_pay( $err( 402, 'authentication_required' ) );
$stripe->routes = $auto( 'requires_payment_method' ) + $session( 'paid' );
$returned( $id );
$look_up( $id );
$check( 'a confirmed renewal is not called paid twice', wc_get_order( $id )->is_paid() && ! $listed( $id ) && null === $queued( $id ) );
[ $s, $id ]     = $page_pay( $err( 402, 'authentication_required' ) );
$stripe->routes = $session( 'paid' );
$returned( $id );
$check( 'nor looked up at all, which a store without Stripe\'s search could never answer', wc_get_order( $id )->is_paid() && null === $queued( $id ) );

// No search on this account (India): the customer's own payments are read instead.
$no_search = static fn( string $key ): array => array(
	'GET /v1/payment_intents/search'              => $err( 400, 'search_unavailable' ),
	'GET /v1/payment_intents?customer=cus_saved'  => $ok( array( 'data' => array( array( 'id' => 'pi_other', 'status' => 'succeeded', 'metadata' => array() ), array( 'id' => 'pi_auto_landed', 'status' => 'succeeded', 'metadata' => array( 'submex_key' => $key ) ) ), 'has_more' => false ) ),
);
foreach ( array( 'ours' => true, 'another charge' => false ) as $whose => $expected ) {
	[ $s, $id ] = $page_pay( $err( 500, 'api_error' ) );
	$stripe->routes = $no_search( $expected ? \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) ) : 'another-key' ) + $session( 'paid' );
	$returned( $id );
	$look_up( $id );
	$check( 'without search, only the charge with this key counts: ' . $whose, $expected === $listed( $id ), $stripe->calls );
}

// Put right at Stripe before Submex looked.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/refunds?payment_intent=pi_auto_landed' => $ok( array( 'data' => array( array( 'amount' => 2900, 'status' => 'succeeded' ) ) ) ) ) + $auto( 'succeeded' ) + $session( 'paid' );
$returned( $id );
$look_up( $id );
$check( 'a second payment already refunded is not reported', ! $listed( $id ) && 0 === $notes( $id, 'pi_auto_landed' ) );
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/refunds?payment_intent=pi_auto_landed' => $ok( array( 'data' => array( array( 'amount' => 500, 'status' => 'succeeded' ) ) ) ) ) + $auto( 'succeeded' ) + $session( 'paid' );
$returned( $id );
$look_up( $id );
$check( 'one refunded in part is', $listed( $id ) );

// Refunded for another reason, then paid again on the page left open.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $auto( 'succeeded' ) + $session( '', 'open' );
$process( $s );
wc_get_order( $id )->update_status( 'refunded' );
$stripe->routes = array( 'GET /v1/refunds?payment_intent=pi_auto_landed' => $ok( array( 'data' => array( array( 'amount' => 2900, 'status' => 'succeeded' ) ) ) ) ) + $auto( 'succeeded' ) + $session( 'paid' );
$check_session( $id );
$check( 'a payment still held for a refunded renewal is reported', $listed( $id ) && 1 === $notes( $id, 'still holds pi_debit_page.' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
$check( 'and the order stays refunded', 'refunded' === wc_get_order( $id )->get_status() );

// Asked to confirm, then sent again under the same key without an answer.
[ $s, $id ]     = $page_pay( $err( 402, 'authentication_required' ) );
$stripe->routes = array( 'POST /v1/payment_intents' => $err( 500, 'api_error' ), 'GET /v1/payment_intents/search' => $ok( array( 'data' => array() ) ), 'GET /v1/checkout/sessions/cs_debit' => $session( '', 'open' )['GET /v1/checkout/sessions/cs_debit'] );
$s->transition_to( Subscription_Status::Active );
$s->save();
$process( $s );
$resent         = count( $stripe->sent( 'POST /v1/payment_intents' ) );
$stripe->routes = $session( 'paid' );
$returned( $id );
$check( 'a charge sent again after the customer was asked to confirm is looked up', 1 === $resent && wc_get_order( $id )->is_paid() && null !== $queued( $id ), $resent );

// The same, and the customer's confirmation deadline passes while the re-sent charge is unaccounted for.
$resent_unanswered = static function () use ( $page_pay, $err, $ok, $session, $stripe, $process ): array {
	[ $s, $id ]     = $page_pay( $err( 402, 'authentication_required' ) );
	$stripe->routes = array( 'POST /v1/payment_intents' => $err( 500, 'api_error' ), 'GET /v1/payment_intents/search' => $ok( array( 'data' => array() ) ), 'GET /v1/checkout/sessions/cs_debit' => $session( '', 'open' )['GET /v1/checkout/sessions/cs_debit'] );
	$s->transition_to( Subscription_Status::Active );
	$s->save();
	$process( $s );
	$stripe->calls = array();
	return array( $s, $id );
};
$lapse = static fn( int $id ) => do_action( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, $id );
[ $s, $id ]     = $resent_unanswered();
$key            = \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) );
$stripe->routes = $auto( 'succeeded' ) + $session( '', 'open' );
$lapse( $id );
$check( 'a re-sent charge that landed pays the renewal when the deadline passes, instead of failing it', 'paid' === ( $slot( $s )->state ?? '' ) && wc_get_order( $id )->is_paid() && 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id(), array( $slot( $s )->state ?? null, wc_get_order( $id )->get_status() ) );
$check( '… looked up under its own key', str_contains( urldecode( (string) wp_json_encode( $stripe->sent( 'GET /v1/payment_intents/search' ) ) ), $key ) );
[ $s, $id ]     = $resent_unanswered();
$stripe->routes = array( 'GET /v1/payment_intents/search' => $err( 500, 'api_error' ) ) + $session( '', 'open' );
$lapse( $id );
$check( 'while Stripe cannot say, the deadline fails nothing and the key is kept', 'charging' === ( $slot( $s )->state ?? '' ) && 0 === (int) $slot( $s )->attempt_group && 'failed' !== wc_get_order( $id )->get_status(), array( $slot( $s )->state ?? null, wc_get_order( $id )->get_status() ) );
$check( '… and the renewal is left for a person under Renewals needing attention', \Submex\Billing\Unresolved_Charges::is_unknown( $slot( $s ) ) );
$stripe->routes = $auto( 'succeeded' ) + $session( '', 'open' );
$process( $s );
$check( '… where the next run settles it once Stripe answers, without calling it a second payment', 'paid' === ( $slot( $s )->state ?? '' ) && 0 === $notes( $id, 'may pay twice' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
[ $s, $id ]     = $resent_unanswered();
$s              = wc_get_order( $s->get_id() );
$s->transition_to( Subscription_Status::PendingCancel );
$s->save();
$stripe->routes = $auto( 'succeeded' ) + $session( '', 'open' );
$lapse( $id );
$check( 'a charge found at the deadline of a cancelling subscription pays the renewal and keeps it cancelling', wc_get_order( $id )->is_paid() && Subscription_Status::PendingCancel === wc_get_order( $s->get_id() )->get_status_enum(), wc_get_order( $s->get_id() )->get_status() );
$order          = wc_get_order( $page_pay( $err( 402, 'authentication_required' ) )[1] );
$order->delete_meta_data( \Submex\Billing\Renewal_Processor::META_ACTION_KEY );
$order->save();
$stripe->calls  = array();
$lapse( $order->get_id() );
$check( 'an order waiting since before keys were recorded is declined at its deadline, as before', 'failed' === wc_get_order( $order->get_id() )->get_status() && array() === $stripe->sent( 'GET /v1/payment_intents/search' ) );
[ $s, $id ]     = $resent_unanswered();
$stripe->routes = array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array() ) ) ) + $session( '', 'open' );
$lapse( $id );
$check( 'one Stripe has no record of is declined as before', 'failed' === ( $slot( $s )->state ?? '' ) && 'failed' === wc_get_order( $id )->get_status(), $slot( $s )->state ?? null );

// Marked paid by hand, then paid at Stripe, where the customer is a new one.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$s->update_meta_data( Stripe_Gateway::META_CUSTOMER, 'cus_changed_since' );
$s->save();
wc_get_order( $id )->payment_complete();
$stripe->routes = array(
	'GET /v1/payment_intents/search'             => $err( 400, 'search_unavailable' ),
	'GET /v1/payment_intents?customer=cus_saved' => $ok( array( 'data' => array( array( 'id' => 'pi_auto_landed', 'status' => 'succeeded', 'metadata' => array( 'submex_key' => \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) ) ) ) ) ) ),
) + $session( 'paid' );
$returned( $id );
$look_up( $id );
$check( 'the charge is looked for under the customer it was sent for', $listed( $id ), $stripe->calls );

// The run asks while Stripe's search is behind, then finds the customer's payment itself.
foreach ( array( 'paid' => 'a run', 'processing' => 'a run that finds a debit clearing' ) as $paid_state => $who ) {
	[ $s, $id ] = $page_pay( $err( 500, 'api_error' ) );
	$wpdb->update( $wpdb->prefix . 'submex_charge_slot', array( 'sent_gmt' => gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ), array( 'id' => $slot( $s )->id ) );
	$stripe->routes = $session( $paid_state );
	$process( $s );
	$check( $who . ' still looks for the earlier charge', 'pi_debit_page' === wc_get_order( $id )->get_transaction_id() && null !== $queued( $id ) );
	$stripe->routes = $auto( 'succeeded' ) + $session( $paid_state );
	$look_up( $id );
	$check( '… and lists the renewal', $listed( $id ) );
}

// An answer that is not Stripe's list proves nothing.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/payment_intents/search' => $ok( array() ) ) + $session( 'paid' );
$returned( $id );
$look_up( $id, 3 * HOUR_IN_SECONDS );
$check( 'an unreadable answer is asked again', null !== $queued( $id ) );

// Declined, so there is nothing to look for.
[ $s, $id ]     = $page_pay( $err( 402, 'card_declined' ) );
$stripe->routes = $session( 'paid' );
$returned( $id );
$check( 'a declined charge is not looked up', wc_get_order( $id )->is_paid() && null === $queued( $id ) );

// Still clearing: waited for, and reported only as money.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $auto( 'processing' ) + $session( 'paid' );
$returned( $id );
$look_up( $id, 3 * HOUR_IN_SECONDS );
$check( 'a charge still clearing is waited for', ! $listed( $id ) && null !== $queued( $id ) );
$stripe->routes = $auto( 'succeeded' ) + $session( 'paid' );
$look_up( $id );
$check( 'and listed once it lands', $listed( $id ) );

// Stripe cannot say.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/payment_intents/search' => $err( 500, 'api_error' ) ) + $session( 'paid' );
$returned( $id );
$look_up( $id );
$check( 'while Stripe cannot be asked, it keeps asking', ! $listed( $id ) && null !== $queued( $id ) );
$look_up( $id, 3 * DAY_IN_SECONDS );
$check( 'after two days the store is asked to look', $listed( $id ) && 1 === $notes( $id, 'could not say' ) && null === $queued( $id ) );

// The other way round: the run finds the automatic charge, and the customer paid without coming back.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = $auto( 'succeeded' ) + $session( '', 'open' );
$process( $s );
$check( 'the automatic charge settles the renewal', wc_get_order( $id )->is_paid() && 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id() );
$check_session( $id );
$check( 'an open session is not a payment', ! $listed( $id ) );
$stripe->routes = $auto( 'succeeded' ) + $session( 'paid' );
$check_session( $id );
$check_session( $id );
$returned( $id );
$check( 'the session check sees the second payment, and notes it once', $listed( $id ) && 1 === $notes( $id, 'pi_debit_page' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
$check( 'the order keeps the payment it was settled by', 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id() );

echo "\n2d. The customer's bank debit fails, and the automatic charge before it had no answer\n";
// A run records the debit as pending while Stripe's search does not show the automatic charge yet.
$debit_pending = static function () use ( $page_pay, $err, $session, $process, $slot, $stripe, $wpdb ): array {
	[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
	$wpdb->update( $wpdb->prefix . 'submex_charge_slot', array( 'sent_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'id' => $slot( $s )->id ) );
	$stripe->routes = $session( 'processing' );
	$process( $s );
	if ( 'pending' !== ( $slot( $s )->state ?? '' ) || 'pi_debit_page' !== wc_get_order( $id )->get_transaction_id() ) {
		submex_test_abort( 'the debit was not recorded as pending' );
	}
	as_unschedule_all_actions( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $id, 'intent_id' => 'pi_debit_page' ) );
	return array( $s, $id );
};
$debit_failed = static fn( array $routes ): array => $routes + array( 'GET /v1/payment_intents/pi_debit_page' => $ok( array( 'id' => 'pi_debit_page', 'status' => 'requires_payment_method', 'created' => time() ) ) ) + $session( 'requires_payment_method' );
$intent_check = static fn( int $id, string $intent = 'pi_debit_page' ) => ( new Stripe_Gateway( $stripe ) )->check_intent( $id, $intent );
$watched      = static fn( int $id, string $intent = 'pi_debit_page' ): bool => (bool) as_next_scheduled_action( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $id, 'intent_id' => $intent ) );
// What a retry does: the subscription comes off hold and a run follows.
$retry        = static function ( Subscription $s ) use ( $process ): void {
	$s = wc_get_order( $s->get_id() );
	if ( Subscription_Status::OnHold === $s->get_status_enum() ) {
		$s->transition_to( Subscription_Status::Active, 'Retrying, as the harness.' );
		$s->save();
	}
	$process( $s );
};
$kept         = $ok( array( 'data' => array() ) );

[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$stripe->calls  = array();
$intent_check( $id );
$retry( $s );
$check( 'the charge that landed settles the renewal, and the card is not charged again', 'paid' === ( $slot( $s )->state ?? '' ) && 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id() && array() === $stripe->sent( 'POST /v1/payment_intents' ), array( $slot( $s )->state ?? null, wc_get_order( $id )->get_transaction_id(), $stripe->sent( 'POST' ) ) );
$check( '… and the subscription was never put on hold', Subscription_Status::Active === wc_get_order( $s->get_id() )->get_status_enum() );
$check( '… found by the key it was sent under', str_contains( urldecode( (string) wp_json_encode( $stripe->sent( 'GET /v1/payment_intents/search' ) ) ), \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) ) ) );
$waiting = null !== $queued( $id );
$look_up( $id );
$check( '… nor is it called paid twice when the charge is looked up after that', $waiting && ! $listed( $id ) && 0 === $notes( $id, 'paid twice' ), array( $waiting, wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) ) );

// Reported while the debit was still clearing.
[ $s, $id ]     = $debit_pending();
$stripe->routes = array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) + $session( 'processing' );
$look_up( $id );
$before         = $listed( $id );
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$intent_check( $id );
$check( 'a renewal listed while the debit cleared comes off the list, and the store is told not to refund', $before && ! $listed( $id ) && wc_get_order( $id )->is_paid() && 1 === $notes( $id, 'do not refund it' ), array( $before, $listed( $id ) ) );

// The debit has failed, but the look-up after the customer's payment comes before the debit's own check.
[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$look_up( $id );
$check( 'with the debit failed and the order unpaid, the only payment is not called a second one', ! $listed( $id ) && 0 === $notes( $id, 'paid twice' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
$intent_check( $id );
$check( '… and the debit\'s own check then settles the renewal with it', 'paid' === ( $slot( $s )->state ?? '' ) && 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id() && ! $listed( $id ) );

// The search missed the first charge, so a second was sent: both were taken.
[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array() );
$intent_check( $id );
$retry( $s );
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$look_up( $id );
$check( 'a first charge found only after the retry is still reported, against the payment that was taken', 'pi_second_charge' === wc_get_order( $id )->get_transaction_id() && $listed( $id ) && 1 === $notes( $id, 'pi_second_charge' ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );

// Without Stripe's search, the customer's payments are read; with no customer, nothing can have been sent.
foreach ( array( true, false ) as $known ) {
	[ $s, $id ]     = $debit_pending();
	$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $no_search( \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) ) ) );
	if ( ! $known ) {
		$order = wc_get_order( $id );
		$order->delete_meta_data( Stripe_Gateway::META_CHARGED );
		$order->save();
		$s = wc_get_order( $s->get_id() );
		$s->delete_meta_data( Stripe_Gateway::META_CUSTOMER );
		$s->save();
	}
	$intent_check( $id );
	$check( $known ? 'without search, the charge is found among the customer\'s payments' : 'with no Stripe customer the refusal counts at once', ( $known ? 'paid' : 'failed' ) === ( $slot( $s )->state ?? '' ), $slot( $s )->state ?? null );
}

// A late check of a payment the renewal no longer waits for.
[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array( 'GET /v1/payment_intents/pi_older' => $ok( array( 'id' => 'pi_older', 'status' => 'canceled' ) ) ) );
$intent_check( $id, 'pi_older' );
$check( 'an older payment\'s failure does not fail the one being waited for', 'pending' === ( $slot( $s )->state ?? '' ), $slot( $s )->state ?? null );

foreach ( array( 'could not be asked' => $err( 500, 'api_error' ), 'gave no readable answer' => $ok( array() ) ) as $what => $answer ) {
	[ $s, $id ]     = $debit_pending();
	$stripe->routes = $debit_failed( array( 'GET /v1/payment_intents/search' => $answer ) );
	$intent_check( $id );
	$intent_check( $id );
	$retry( $s );
	$check( "while Stripe {$what}, the store is told once", 1 === $notes( $id, 'Nothing is charged until it can' ) );
	$check( "while Stripe {$what}, nothing is charged and it is asked again", 'pending' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ) && $watched( $id ), array( $slot( $s )->state ?? null, $stripe->sent( 'POST' ) ) );
}

// The store finds the charge itself and marks the order paid meanwhile.
[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array( 'GET /v1/payment_intents/search' => $err( 500, 'api_error' ) ) );
$intent_check( $id );
wc_get_order( $id )->payment_complete();
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$intent_check( $id );
$look_up( $id );
$check( 'marked paid while Stripe could not say: the store is not told to collect it again, nor to refund it', wc_get_order( $id )->is_paid() && 0 === $notes( $id, 'collect the payment' ) && ! $listed( $id ), wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );

[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $err( 500, 'api_error' ) ) + $auto( 'succeeded' ) );
$intent_check( $id );
$check( 'nor while it cannot say whether the charge was refunded', 'pending' === ( $slot( $s )->state ?? '' ) && $watched( $id ), $slot( $s )->state ?? null );

foreach ( array(
	'never landed'          => array( 'GET /v1/payment_intents/search' => $ok( array( 'data' => array() ) ) ),
	'was declined'          => $auto( 'requires_payment_method' ),
	'was refunded meanwhile' => array( 'GET /v1/refunds' => $ok( array( 'data' => array( array( 'amount' => 2900, 'status' => 'succeeded' ) ) ) ) ) + $auto( 'succeeded' ),
) as $what => $routes ) {
	[ $s, $id ]     = $debit_pending();
	$old            = \Submex\Plugin::instance()->get( 'charge_slots' )->idempotency_key( $slot( $s ) );
	$stripe->routes = $debit_failed( $routes );
	$intent_check( $id );
	$check( "a charge that {$what}: the renewal is declined", 'failed' === ( $slot( $s )->state ?? '' ), $slot( $s )->state ?? null );
	// A search answers by key, and the retry has a new one.
	$stripe->routes = $debit_failed( array() );
	$retry( $s );
	$sent = $stripe->sent( 'POST /v1/payment_intents' );
	$check( '… and the retry charges it once, under a new key', 1 === count( $sent ) && $old !== $sent[0][2] && 'paid' === ( $slot( $s )->state ?? '' ), $sent );
}

// The automatic charge is itself still clearing.
[ $s, $id ]     = $debit_pending();
$stripe->routes = $debit_failed( $auto( 'processing' ) );
$intent_check( $id );
$retry( $s );
$check( 'an automatic charge still clearing is waited for', 'pending' === ( $slot( $s )->state ?? '' ) && array() === $stripe->sent( 'POST /v1/payment_intents' ) && $watched( $id, 'pi_auto_landed' ) && ! $watched( $id ), $slot( $s )->state ?? null );
$stripe->routes = $debit_failed( array( 'GET /v1/refunds' => $kept ) + $auto( 'succeeded' ) );
$look_up( $id );
$check( '… without being called paid twice once it lands', ! $listed( $id ) );
$stripe->routes = $debit_failed( array( 'GET /v1/payment_intents/pi_auto_landed' => $ok( array( 'id' => 'pi_auto_landed', 'status' => 'succeeded' ) ) ) );
$intent_check( $id, 'pi_auto_landed' );
$check( '… and settles the renewal', 'paid' === ( $slot( $s )->state ?? '' ) && 'pi_auto_landed' === wc_get_order( $id )->get_transaction_id() );

// The list, and taking one off it.
$user_before = get_current_user_id();
$admin       = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
wp_set_current_user( $admin );
ob_start();
\Submex\Plugin::instance()->get( 'unresolved_charges' )->render_list();
$list = (string) ob_get_clean();
$check( 'Renewals needing attention shows both payments', str_contains( $list, 'pi_auto_landed' ) && str_contains( $list, 'pi_debit_page' ) && str_contains( $list, '_wpnonce=' ), $list );
$die = static fn() => static function () { throw new RuntimeException( 'died' ); };
add_filter( 'wp_die_handler', $die );
$refused = static function () use ( $twice ): bool {
	try {
		$twice->handle();
	} catch ( RuntimeException $e ) {
		return true;
	}
	return false;
};
$_GET = array( 'order' => $both, '_wpnonce' => 'forged' );
$check( 'a forged request takes nothing off it', $twice && $refused() && $listed( $both ) );
wp_set_current_user( 0 );
$_GET['_wpnonce'] = wp_create_nonce( 'submex_second_payment_' . $both );
$check( 'nor does a user without the capability', $twice && $refused() && $listed( $both ) );
remove_filter( 'wp_die_handler', $die );
$_GET = array();
wp_set_current_user( $admin );
$check( 'a person marks it dealt with', $twice && $twice->resolve( $both ) && ! $listed( $both ) );
$returned( $both );
$check( 'and it stays off the list', ! $listed( $both ) );
wp_set_current_user( $user_before );

echo "\n3. A debit that takes days\n";
$s              = $subscribe();
$stripe->routes = array( 'POST /v1/payment_intents' => $ok( array( 'id' => 'pi_debit', 'status' => 'processing' ) ) );
$s              = $process( $s );
$order          = $renewal( $s );
$check( 'is pending, not declined', 'pending' === ( $slot( $s )->state ?? '' ) && Subscription_Status::Active === $s->get_status_enum(), array( $slot( $s )->state ?? null, $s->get_status() ) );
$check( 'and Stripe is asked again later', (bool) as_next_scheduled_action( Stripe_Gateway::ACTION_CHECK_INTENT, array( 'order_id' => $order->get_id(), 'intent_id' => 'pi_debit' ) ) );
$stripe->routes = array( 'GET /v1/payment_intents/pi_debit' => $ok( array( 'id' => 'pi_debit', 'status' => 'succeeded' ) ) );
( new Stripe_Gateway( $stripe ) )->check_intent( $order->get_id(), 'pi_debit' );
$check( 'which settles it once it clears', 'paid' === ( $slot( $s )->state ?? '' ) && wc_get_order( $order->get_id() )->is_paid(), $slot( $s )->state ?? null );
as_unschedule_all_actions( Stripe_Gateway::ACTION_CHECK_INTENT );

echo "\n4. The store's problems are not the customer's decline\n";
foreach ( array( array( 401, 'api_key_expired' ), array( 429, 'rate_limit' ), array( 409, 'idempotency_key_in_use' ), array( 400, 'idempotency_error' ) ) as [ $status, $code ] ) {
	$stripe->routes = array( 'POST /v1/payment_intents' => $err( $status, $code ) );
	$result         = ( new Stripe_Gateway( $stripe ) )->charge_renewal( $subscribe(), $probe, 'key-' . $code );
	$check( "{$status} {$code} is retried, not a decline", $result->is_transient() && ! $result->is_definitive_decline(), $result->describe() );
}

// A 200 that is not a payment says nothing about whether the card was charged.
foreach ( array( 'no body' => array(), 'no status' => array( 'id' => 'pi_half' ), 'no id' => array( 'status' => 'requires_payment_method' ) ) as $what => $body ) {
	$stripe->routes = array( 'POST /v1/payment_intents' => $ok( $body ) );
	$result         = ( new Stripe_Gateway( $stripe ) )->charge_renewal( $subscribe(), $probe, 'key-unreadable' );
	$check( "an answer to the charge with {$what} is unknown, not a decline", $result->is_transient(), $result->describe() );
}
$s              = $subscribe();
$stripe->routes = array( 'POST /v1/payment_intents' => $ok( array() ) );
$process( $s );
$check( '… so the slot keeps its key and is not failed', 'charging' === ( $slot( $s )->state ?? '' ) && 0 === (int) $slot( $s )->attempt_group, $slot( $s ) );

$stripe->routes = array( 'POST /v1/payment_intents' => $err( 401, 'api_key_expired' ) );
( new Stripe_Gateway( $stripe ) )->charge_renewal( $subscribe(), $probe, 'key-revoked' );
$check( 'a refused key is remembered for the admin warning', (bool) get_option( Stripe_Gateway::OPTION_KEY_REJECTED ) );
$stripe->routes = array( 'POST /v1/payment_intents' => $ok( array( 'id' => 'pi_fixed', 'status' => 'succeeded' ) ) );
( new Stripe_Gateway( $stripe ) )->charge_renewal( $subscribe(), $probe, 'key-fixed' );
$check( 'and forgotten once a charge goes through', ! get_option( Stripe_Gateway::OPTION_KEY_REJECTED ) );

echo "\n5. Refunds reach Stripe\n";
$paid = wc_create_order();
$paid->set_currency( 'USD' );
$paid->set_total( '29' );
$paid->set_payment_method( Stripe_Gateway::ID );
$paid->set_transaction_id( 'pi_refundable' );
$paid->save();
$made[]         = $paid;
$stripe->routes = array( 'POST /v1/refunds' => $ok( array( 'id' => 're_harness' ) ) );
$stripe->calls  = array();
$refunded       = ( new Stripe_Checkout_Gateway( $stripe ) )->process_refund( $paid->get_id(), 10.5 );
$sent           = $stripe->sent( 'POST /v1/refunds' )[0][1] ?? array();
$check( 'a partial refund is sent for that payment and amount', true === $refunded && 'pi_refundable' === ( $sent['payment_intent'] ?? '' ) && 1050 === ( $sent['amount'] ?? null ), array( $refunded, $sent ) );

echo "\n6. Stripe switched off for new sign-ups\n";
$enabled  = get_option( 'submex_stripe_enabled' );
$services = new ReflectionProperty( \Submex\Plugin::class, 'services' );
$booted   = $services->getValue( \Submex\Plugin::instance() );
$services->setValue( \Submex\Plugin::instance(), array( 'stripe_client' => new Stripe_Client( 'sk_test_switched_off' ) ) + $booted );
update_option( 'submex_stripe_enabled', 'no' );
$registry = new \Submex\Gateways\Gateway_Registry();
do_action( 'submex_register_gateways', $registry );
$check( 'saved cards keep renewing through Stripe', null !== $registry->get( Stripe_Gateway::ID ) );
update_option( 'submex_stripe_enabled', $enabled );
$services->setValue( \Submex\Plugin::instance(), $booted );

foreach ( $made as $thing ) {
	if ( $thing instanceof Subscription && ( $r = $renewal( $thing ) ) ) {
		while ( $left = $queued( $r->get_id() ) ) {
			as_unschedule_all_actions( $hook, $left );
		}
		$r->delete( true );
	}
	$thing->delete( true );
}

submex_test_done( $fail );
