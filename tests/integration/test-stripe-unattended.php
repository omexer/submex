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

// Back from Stripe, but Stripe could not be asked.
[ $s, $id ]     = $page_pay( $err( 500, 'api_error' ) );
$stripe->routes = array( 'GET /v1/checkout/sessions/cs_debit' => $err( 500, 'api_error' ) );
$returned( $id );
$stripe->routes = $session( '', 'expired' );
$check_session( $id );
$check( 'an unreadable session holds the order only until Stripe says it expired', 'failed' === wc_get_order( $id )->get_status(), wc_get_order( $id )->get_status() );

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
		$r->delete( true );
	}
	$thing->delete( true );
}

submex_test_done( $fail );
