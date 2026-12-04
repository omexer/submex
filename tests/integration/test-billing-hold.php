<?php
/**
 * A held subscription keeps its status but can't be billed, scheduled, swept, renewed early
 * or seen by the customer, and releasing it fires one action and lets billing go on normally.
 *
 * @package Submex
 */

use Submex\Billing\Billing_Hold;
use Submex\Billing\Renewal_Scheduler;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Test_Gateway;
use Submex\Lifecycle\Early_Renewal;

require __DIR__ . '/bootstrap.php';

global $wpdb;

$charges = 0;
$answer  = 'success';
\Submex\Plugin::instance()->get( 'gateways' )->add(
	new class( $charges, $answer ) implements \Submex\Gateways\Recurring_Gateway {
		public function __construct( public int &$charges, public string &$answer ) {}
		public function id(): string { return Test_Gateway::ID; }
		public function title(): string { return 'Harness'; }
		public function model(): \Submex\Gateways\Gateway_Model { return \Submex\Gateways\Gateway_Model::Tokenized; }
		public function supports( string $f ): bool { return true; }
		public function create_mandate( Subscription $s, \WC_Order $o ): \Submex\Gateways\Charge_Result { return \Submex\Gateways\Charge_Result::success( 'm' ); }
		public function charge_renewal( Subscription $s, \WC_Order $r, string $k ): \Submex\Gateways\Charge_Result {
			++$this->charges;
			return 'action' === $this->answer
				? \Submex\Gateways\Charge_Result::requires_action( $r->get_checkout_payment_url(), 'a' . $r->get_id() )
				: \Submex\Gateways\Charge_Result::success( 'c' . $r->get_id() );
		}
		public function reconcile( Subscription $s, string $k ): ?\Submex\Gateways\Charge_Result { return null; }
		public function cancel_mandate( Subscription $s ): bool { return true; }
		public function update_payment_method( Subscription $s, string $t ): bool { return true; }
	}
);

$early_before = get_option( Early_Renewal::OPTION, null );
update_option( Early_Renewal::OPTION, 'yes' );

$product = submex_test_product();
$created = array();

$make = function ( Subscription_Status $status, int $due_in ) use ( $product, &$created ) {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Test_Gateway::ID );
	$s->set_address( array( 'first_name' => 'Held', 'email' => 'held@example.test', 'country' => 'US' ), 'billing' );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() + $due_in ) );
	$s->transition_to( Subscription_Status::Pending );
	$s->calculate_totals( false );
	$s->save();
	$s->update_meta_data( '_submex_activated', 'yes' );
	if ( Subscription_Status::PendingCancel === $status ) {
		$s->transition_to( Subscription_Status::Active );
		$s->save();
	}
	$s->transition_to( $status );
	$s->save();
	$created[] = $s->get_id();
	return $s;
};

$slots = static fn( int $id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_charge_slot WHERE subscription_id = %d", $id ) );
$args  = static fn( int $id ): array => array( 'subscription_id' => $id );
$queued = static fn( string $hook, int $id ) => as_next_scheduled_action( $hook, $args( $id ), Renewal_Scheduler::GROUP );

$scheduler = \Submex\Plugin::instance()->get( 'scheduler' );
$processor = \Submex\Plugin::instance()->get( 'processor' );
$due_ids   = new ReflectionMethod( $scheduler, 'due_ids' );
$due_ids->setAccessible( true );
$sweep_ids = static fn(): array => $due_ids->invoke( $scheduler, gmdate( 'Y-m-d H:i:s' ), 500, 0 );

$endpoint = \Submex\Plugin::instance()->get( 'account' );
if ( ! $endpoint instanceof \Submex\Frontend\MyAccount\Account_Endpoint ) {
	submex_test_abort( 'My Account endpoint service not found' );
}
$list  = new ReflectionMethod( $endpoint, 'for_current_customer' );
$owned = new ReflectionMethod( $endpoint, 'owned_subscription' );
$list->setAccessible( true );
$owned->setAccessible( true );
$listed = static fn( int $id ): bool => in_array( $id, array_map( static fn( $s ) => $s->get_id(), $list->invoke( $endpoint ) ), true );

echo "\n1. Holding a future subscription removes what was queued\n";
$future = $make( Subscription_Status::Active, 20 * DAY_IN_SECONDS );
$scheduler->schedule_next( $future );
$check( 'a renewal is queued before the hold', (bool) $queued( Renewal_Scheduler::ACTION_RENEWAL, $future->get_id() ) );
Billing_Hold::hold( $future, 'Migration' );
$future = wc_get_order( $future->get_id() );
$check( 'the hold is stored with its reason', Billing_Hold::is_held( $future ) && 'migration' === Billing_Hold::reason( $future ), Billing_Hold::reason( $future ) );
$check( 'is_held works from an id too', Billing_Hold::is_held( $future->get_id() ) );
$check( 'the status is unchanged', Subscription_Status::Active === $future->get_status_enum() );
$check( 'the queued renewal is gone', ! $queued( Renewal_Scheduler::ACTION_RENEWAL, $future->get_id() ) );
$check( 'the queued reminder is gone', ! $queued( Renewal_Scheduler::ACTION_REMINDER, $future->get_id() ) );

echo "\n2. Nothing schedules a held subscription\n";
$scheduler->schedule_next( $future );
$check( 'schedule_next queues nothing', ! $queued( Renewal_Scheduler::ACTION_RENEWAL, $future->get_id() ) && ! $queued( Renewal_Scheduler::ACTION_REMINDER, $future->get_id() ) );
$scheduler->schedule_at( $future->get_id(), time() + HOUR_IN_SECONDS );
$check( 'schedule_at queues nothing', ! $queued( Renewal_Scheduler::ACTION_RENEWAL, $future->get_id() ) );
$fired = 0;
$count = static function () use ( &$fired ): void { ++$fired; };
add_action( 'submex_renewal_due_soon', $count );
$scheduler->remind( $future->get_id() );
remove_action( 'submex_renewal_due_soon', $count );
$check( 'a stray reminder sends nothing', 0 === $fired );

echo "\n3. An overdue held subscription is neither swept nor charged\n";
$overdue = $make( Subscription_Status::Active, - HOUR_IN_SECONDS );
Billing_Hold::hold( $overdue, 'migration' );
$check( 'left out of the sweep query', ! in_array( $overdue->get_id(), $sweep_ids(), true ) );
$scheduler->sweep();
$check( 'the sweep queued nothing for it', ! $queued( Renewal_Scheduler::ACTION_RENEWAL, $overdue->get_id() ) );
$processor->process( $overdue->get_id() );
$processor->process( $overdue->get_id(), true );
$check( 'processing claims no charge slot', 0 === $slots( $overdue->get_id() ), $slots( $overdue->get_id() ) );
$check( 'the gateway was never called', 0 === $charges, $charges );
$renewals = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key='_submex_subscription_id' AND meta_value=%d", $overdue->get_id() ) );
$check( 'no renewal order was raised', empty( $renewals ), $renewals );

echo "\n4. A held cancelling subscription is not ended\n";
$ending = $make( Subscription_Status::PendingCancel, - HOUR_IN_SECONDS );
Billing_Hold::hold( $ending, 'migration' );
$check( 'left out of the sweep query', ! in_array( $ending->get_id(), $sweep_ids(), true ) );
$processor->process( $ending->get_id() );
$check( 'still pending cancellation', Subscription_Status::PendingCancel === wc_get_order( $ending->get_id() )->get_status_enum(), wc_get_order( $ending->get_id() )->get_status() );

echo "\n5. Early and admin renewals are refused\n";
$check( 'early renewal is not offered', ! Early_Renewal::is_available_for( $future ) );
$early = Early_Renewal::charge( $future );
$check( 'an early renewal request is refused', ! $early['ok'], $early );
$request = new WP_REST_Request( 'POST', '/submex/v1/subscriptions/' . $future->get_id() . '/actions' );
$request->set_param( 'action', 'renew_now' );
$response = rest_do_request( $request );
$data     = $response->get_data();
$check( 'REST renew_now answers 409 submex_billing_held', 409 === $response->get_status() && 'submex_billing_held' === ( $data['code'] ?? '' ), array( $response->get_status(), $data ) );
$check( 'still no charge slot and no gateway call', 0 === $slots( $future->get_id() ) && 0 === $charges );

echo "\n6. The customer does not see a held subscription\n";
$check( 'missing from the My Account list', ! $listed( $future->get_id() ) );
$check( 'its page is not found', null === $owned->invoke( $endpoint, $future->get_id() ) );

echo "\n7. Release fires one action and billing carries on\n";
$released = array();
$listen   = static function ( $s, $reason ) use ( &$released ): void { $released[] = array( $s->get_id(), $reason ); };
add_action( 'submex_billing_hold_released', $listen, 10, 2 );
$first  = Billing_Hold::release( $overdue );
$second = Billing_Hold::release( wc_get_order( $overdue->get_id() ) );
remove_action( 'submex_billing_hold_released', $listen, 10 );
$check( 'the first release reports true, the second false', true === $first && false === $second );
$check( 'the action fired once with the sub and its reason', array( array( $overdue->get_id(), 'migration' ) ) === $released, $released );
$overdue = wc_get_order( $overdue->get_id() );
$check( 'no longer held', ! Billing_Hold::is_held( $overdue ) );
$check( 'release queues nothing by itself', ! $queued( Renewal_Scheduler::ACTION_RENEWAL, $overdue->get_id() ) );
$check( 'back in the sweep query', in_array( $overdue->get_id(), $sweep_ids(), true ) );
$check( 'back in the My Account list', $listed( $overdue->get_id() ) );
$scheduler->schedule_next( $overdue );
$check( 'schedule_next queues it again', (bool) $queued( Renewal_Scheduler::ACTION_RENEWAL, $overdue->get_id() ) );
$processor->process( $overdue->get_id() );
$processor->process( $overdue->get_id() );
$check( 'exactly one charge for the overdue period', 1 === $charges && 1 === $slots( $overdue->get_id() ), array( $charges, $slots( $overdue->get_id() ) ) );

echo "\n8. PayPal webhooks are not mirrored onto a held subscription\n";
$webhooks = \Submex\Plugin::instance()->get( 'paypal_webhooks' );
$paypal   = $make( Subscription_Status::Active, 10 * DAY_IN_SECONDS );
$paypal->set_payment_method( 'submex_paypal' );
$paypal->update_meta_data( \Submex\Gateways\PayPal\PayPal_Gateway::META_SUBSCRIPTION_ID, 'I-HELD' . $paypal->get_id() );
$paypal->save();
Billing_Hold::hold( $paypal, 'migration' );
$next_before = wc_get_order( $paypal->get_id() )->get_next_payment();
foreach ( array( 'PAYMENT.SALE.COMPLETED', 'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.CANCELLED' ) as $type ) {
	$event_id = 'WH-HOLD-' . wp_generate_password( 8, false );
	set_transient( 'submex_pp_evt_body_' . md5( $event_id ), array( 'id' => $event_id, 'event_type' => $type, 'resource' => array( 'id' => 'SALE-' . $event_id, 'billing_agreement_id' => 'I-HELD' . $paypal->get_id(), 'create_time' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 11 * DAY_IN_SECONDS ) ) ), HOUR_IN_SECONDS );
	$webhooks->process( $event_id );
}
$paypal = wc_get_order( $paypal->get_id() );
$check( 'status unchanged after payment, suspend and cancel events', Subscription_Status::Active === $paypal->get_status_enum(), $paypal->get_status() );
$check( 'no charge slot claimed and next payment unchanged', 0 === $slots( $paypal->get_id() ) && $next_before === $paypal->get_next_payment(), array( $slots( $paypal->get_id() ), $next_before, $paypal->get_next_payment() ) );
$check( 'the ignored events are counted', array( 'PayPal webhook' => 3 ) === Billing_Hold::ignored_counts( $paypal->get_id() ), Billing_Hold::ignored_counts( $paypal->get_id() ) );
$check( 'an ignored event can be resent later (replay guard cleared)', false === get_transient( 'submex_pp_evt_' . md5( $event_id ) ) );
$messages = static fn( int $id ): array => array_map(
	static fn( $row ): string => (string) ( is_array( $row ) ? ( $row['message'] ?? '' ) : ( $row->message ?? '' ) ),
	\Submex\Plugin::instance()->get( 'activity' )->for_subscription( $id )
);
$count_lines = static fn( int $id ): array => array_values( array_filter( $messages( $id ), static fn( string $m ): bool => str_contains( $m, 'ignored during the hold' ) ) );
Billing_Hold::release( $paypal );
$check( 'release logs one line with the count', 1 === count( $count_lines( $paypal->get_id() ) ) && str_starts_with( $count_lines( $paypal->get_id() )[0], '3 PayPal webhook events were ignored' ), $count_lines( $paypal->get_id() ) );
$check( 'the count is cleared on release', array() === Billing_Hold::ignored_counts( $paypal->get_id() ) );
Billing_Hold::hold( $paypal, 'migration' );
Billing_Hold::release( $paypal );
$check( 'a hold with nothing ignored adds no count line', 1 === count( $count_lines( $paypal->get_id() ) ), $count_lines( $paypal->get_id() ) );

echo "\n8b. Two processes releasing the same hold fire the action once\n";
Billing_Hold::hold( $paypal, 'migration' );
$copy_a  = wc_get_order( $paypal->get_id() );
$copy_b  = wc_get_order( $paypal->get_id() );
$copy_b->read_meta_data( true );
$fired_2 = 0;
$count_2 = static function () use ( &$fired_2 ) {
	++$fired_2;
};
add_action( 'submex_billing_hold_released', $count_2 );
$first_r  = Billing_Hold::release( $copy_a );
$second_r = Billing_Hold::release( $copy_b );
remove_action( 'submex_billing_hold_released', $count_2 );
$check( 'the stale second copy is refused', true === $first_r && false === $second_r && 1 === $fired_2, array( $first_r, $second_r, $fired_2 ) );
$check( 'and its object no longer reads as held', ! Billing_Hold::is_held( $copy_b ) );

echo "\n8d. The caller's unsaved meta is kept, and no hold row is left in either meta table\n";
$keep = $make( Subscription_Status::Active, 20 * DAY_IN_SECONDS );
$keep->update_meta_data( '_sb_hold_unsaved_a', 'kept' );
Billing_Hold::hold( $keep, 'migration' );
$check( 'meta set before hold() is saved with it', 'kept' === wc_get_order( $keep->get_id() )->get_meta( '_sb_hold_unsaved_a' ) );
$keep->update_meta_data( '_sb_hold_unsaved_b', 'kept' );
Billing_Hold::release( $keep );
$keep->save();
$keep = wc_get_order( $keep->get_id() );
$check( 'meta set before release() survives the caller\'s save', 'kept' === $keep->get_meta( '_sb_hold_unsaved_b' ) && ! Billing_Hold::is_held( $keep ) );
$hold_rows = static function ( int $id ) use ( $wpdb ): int {
	$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( %s, %s )", $id, Billing_Hold::META, Billing_Hold::META_IGNORED ) );
	return $n + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key IN ( %s, %s )", $id, Billing_Hold::META, Billing_Hold::META_IGNORED ) );
};
$check( 'no hold or count row left in posts or HPOS meta', 0 === $hold_rows( $keep->get_id() ) && 0 === $hold_rows( $paypal->get_id() ), array( $hold_rows( $keep->get_id() ), $hold_rows( $paypal->get_id() ) ) );

echo "\n8c. A customer who never confirms is not failed while held\n";
$answer = 'action';
$lapsed = $make( Subscription_Status::Active, - HOUR_IN_SECONDS );
$processor->process( $lapsed->get_id() );
$answer = 'success';
$action_order = null;
foreach ( wc_get_orders( array( 'limit' => 5, 'meta_key' => '_submex_subscription_id', 'meta_value' => $lapsed->get_id(), 'type' => 'shop_order' ) ) as $candidate ) { // phpcs:ignore WordPress.DB.SlowDBQuery
	if ( '' !== (string) $candidate->get_meta( '_submex_action_url' ) ) {
		$action_order = $candidate;
	}
}
if ( ! $action_order ) {
	submex_test_abort( 'no renewal order awaiting the customer was raised' );
}
Billing_Hold::hold( wc_get_order( $lapsed->get_id() ), 'migration' );
$status_before = wc_get_order( $lapsed->get_id() )->get_status();
$order_before  = wc_get_order( $action_order->get_id() )->get_status();
$failed_n = 0;
$count_f  = static function () use ( &$failed_n ) {
	++$failed_n;
};
add_action( 'submex_renewal_failed', $count_f );
as_unschedule_all_actions( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, array( 'order_id' => $action_order->get_id() ) );
$processor->lapse_customer_action( $action_order->get_id() );
remove_action( 'submex_renewal_failed', $count_f );
$check( 'no failure fired, status and order unchanged', 0 === $failed_n && $status_before === wc_get_order( $lapsed->get_id() )->get_status() && $order_before === wc_get_order( $action_order->get_id() )->get_status() && ! wc_get_order( $action_order->get_id() )->has_status( 'failed' ), array( $failed_n, wc_get_order( $lapsed->get_id() )->get_status(), wc_get_order( $action_order->get_id() )->get_status() ) );
$check( 'the lapse is looked at again later', (bool) as_next_scheduled_action( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, array( 'order_id' => $action_order->get_id() ) ) );
as_unschedule_all_actions( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, array( 'order_id' => $action_order->get_id() ) );
Billing_Hold::release( wc_get_order( $lapsed->get_id() ) );

echo "\n9. Subscriptions never held are unaffected\n";
$plain = $make( Subscription_Status::Active, - HOUR_IN_SECONDS );
$check( 'not held', ! Billing_Hold::is_held( $plain ) );
$check( 'in the sweep query', in_array( $plain->get_id(), $sweep_ids(), true ) );
$check( 'in the My Account list', $listed( $plain->get_id() ) );
$check( 'release of a sub that is not held is a no-op', false === Billing_Hold::release( $plain ) );

foreach ( $created as $id ) {
	$scheduler->unschedule( $id );
}
submex_test_remove_renewals( $created );
foreach ( $created as $id ) {
	wc_get_order( $id ) && wc_get_order( $id )->delete( true );
}
null === $early_before ? delete_option( Early_Renewal::OPTION ) : update_option( Early_Renewal::OPTION, $early_before );
delete_transient( Early_Renewal::guard_key( $future->get_id() ) );

submex_test_done( $fail );
