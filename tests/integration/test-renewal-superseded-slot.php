<?php
/**
 * A slot claimed from a stale read must never reach the gateway.
 *
 * claim_next() hands a worker the next free index, so a worker that loaded the subscription
 * before another finished the renewal gets period N+1 for the same due date. The Lock
 * normally keeps that worker out; this is the guard for when it does not (an expired
 * lock). A slot is refused when a lower, live slot starts on the same due date; a date
 * moved back by hand is not a duplicate and still charges.
 *
 * @package Submex
 */

use Submex\Data\Charge_Slot_Repository;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Test_Gateway;

require __DIR__ . '/bootstrap.php';

$charges = 0;
\Submex\Plugin::instance()->get( 'gateways' )->add(
	new class( $charges ) implements \Submex\Gateways\Recurring_Gateway {
		public function __construct( public int &$charges ) {}
		public function id(): string { return Test_Gateway::ID; }
		public function title(): string { return 'Harness'; }
		public function model(): \Submex\Gateways\Gateway_Model { return \Submex\Gateways\Gateway_Model::Tokenized; }
		public function supports( string $f ): bool { return true; }
		public function create_mandate( Subscription $s, \WC_Order $o ): \Submex\Gateways\Charge_Result { return \Submex\Gateways\Charge_Result::success( 'm' ); }
		public function charge_renewal( Subscription $s, \WC_Order $r, string $k ): \Submex\Gateways\Charge_Result {
			++$this->charges;
			return \Submex\Gateways\Charge_Result::success( 'c' . $r->get_id() );
		}
		public function reconcile( Subscription $s, string $k ): ?\Submex\Gateways\Charge_Result { return null; }
		public function cancel_mandate( Subscription $s ): bool { return true; }
		public function update_payment_method( Subscription $s, string $t ): bool { return true; }
	}
);

global $wpdb;

$slots     = \Submex\Plugin::instance()->get( 'charge_slots' );
$processor = \Submex\Plugin::instance()->get( 'processor' );
$product   = submex_test_product();
$utc       = new DateTimeZone( 'UTC' );
$made      = array();

$make = function ( string $next_payment ) use ( $product, &$made ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Test_Gateway::ID );
	$s->set_address( array( 'first_name' => 'Stale', 'email' => 'stale@example.test', 'country' => 'US' ), 'billing' );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->set_next_payment( $next_payment );
	$s->transition_to( Subscription_Status::Pending );
	$s->calculate_totals( false );
	$s->save();
	$s->transition_to( Subscription_Status::Active );
	$s->save();
	$made[] = $s->get_id();
	return $s;
};

// A slot in a given state, as earlier runs would have left it.
$slot = function ( int $id, int $index, DateTimeImmutable $from, string $state ) use ( $slots, $wpdb ): object {
	$row = $slots->claim( $id, $index, $from, $from, $from->modify( '+1 month' ) );
	// A slot left charging was sent by that run, so it has a send time; one without is never "no record".
	$data = Charge_Slot_Repository::STATE_CHARGING === $state ? array( 'state' => $state, 'sent_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) : array( 'state' => $state );
	$wpdb->update( $wpdb->prefix . 'submex_charge_slot', $data, array( 'id' => $row->id ) );
	return $slots->find( $id, $index );
};

$attempts = function ( int $id ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_activity WHERE subscription_id = %d AND message LIKE %s", $id, 'Charge attempt%' ) );
};

// Renewal orders by direct meta lookup: wc_get_orders() by meta is not reliable here (HANDOVER §4).
$renewal_orders = function ( int $id ) use ( $wpdb ): array {
	$table = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
		? array( $wpdb->prefix . 'wc_orders_meta', 'order_id' )
		: array( $wpdb->postmeta, 'post_id' );

	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT {$table[1]} FROM {$table[0]} WHERE meta_key = '_submex_subscription_id' AND meta_value = %d", $id ) ) );
};

$logged = function ( int $id, string $needle ) use ( $wpdb ): bool {
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_activity WHERE subscription_id = %d AND message LIKE %s", $id, '%' . $wpdb->esc_like( $needle ) . '%' ) );
};

$due = new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), $utc );

// 1. The race the Lock normally prevents: period 0 is paid for this due date, and a worker
// that read the old date has claimed period 1 for it too.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$stale   = $slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CLAIMED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a stale duplicate slot never reaches the gateway', 0 === $charges, $charges );
$check( 'and no charge attempt is recorded', 0 === $attempts( $s->get_id() ), $attempts( $s->get_id() ) );
$after = $slots->find( $s->get_id(), 1 );
$check( 'the duplicate slot is abandoned', Charge_Slot_Repository::STATE_ABANDONED === $after->state, $after->state );
$order = $after->renewal_order_id ? wc_get_order( (int) $after->renewal_order_id ) : null;
$check( 'its renewal order is cancelled', ! $order || $order->has_status( 'cancelled' ), $order ? $order->get_status() : 'none' );
$check( 'the refusal is logged', $logged( $s->get_id(), 'Renewal refused' ) );

$charges = 0;
$processor->process( $s->get_id() );
$check( 'a second run does not charge it either', 0 === $charges, $charges );

// 2. A date moved back by hand before a charged period is not a duplicate: it charges, as before.
$s = $make( $due->modify( '-1 month' )->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a date moved back by hand is still charged', 1 === $charges, $charges );

// 2b. Paid, but the schedule never moved on (the save after the charge failed): the due
// date is one a paid slot already covers. Nothing is charged, nothing is left behind, and the
// next payment moves on from that paid period, as the charge itself would have done.
$catch_up_before = get_option( 'submex_catch_up_policy', 'rebase' );
update_option( 'submex_catch_up_policy', 'rebase' );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a paid due date is not charged again', 0 === $charges, $charges );
$check( 'without leaving a slot behind', null === $slots->find( $s->get_id(), 1 ) );
$check( 'or a renewal order', array() === $renewal_orders( $s->get_id() ), $renewal_orders( $s->get_id() ) );
$fresh = wc_get_order( $s->get_id() );
$check( 'the next payment moves on to the end of the paid period', $due->modify( '+1 month' )->format( 'Y-m-d H:i:s' ) === (string) $fresh->get_next_payment(), $fresh->get_next_payment() );
$check( 'and the period index to the paid one', 0 === (int) $fresh->get_period_index(), $fresh->get_period_index() );
$check( 'and it says so in the history', $logged( $s->get_id(), 'already paid' ) );

$charges = 0;
$processor->process( $s->get_id() );
$check( 'the next run is not due yet, so it charges nothing', 0 === $charges, $charges );

// 2c. The same, with the paid period long over: the catch-up policy decides the new date,
// just as it does after a late charge.
$long_ago = new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ), $utc );
$s        = $make( $long_ago->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $long_ago, Charge_Slot_Repository::STATE_PAID );
$charges = 0;
$processor->process( $s->get_id() );
$fresh = wc_get_order( $s->get_id() );
$check( 'a long-paid period is not charged again', 0 === $charges, $charges );
$check( 'and the next payment lands in the future', strtotime( (string) $fresh->get_next_payment() . ' UTC' ) > time(), $fresh->get_next_payment() );

// 2d. A date set by hand to the exact start of an OLDER paid period, with newer ones paid:
// moving on from the old one would set the period count back, and Pro's instalment and cap
// rules count payments from it. So it is skipped, not advanced.
$s = $make( $long_ago->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $long_ago, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $long_ago->modify( '+1 month' ), Charge_Slot_Repository::STATE_PAID );
$s->set_period_index( 1 );
$s->save();
$charges = 0;
$processor->process( $s->get_id() );
$fresh = wc_get_order( $s->get_id() );
$check( 'an older paid period is not charged again', 0 === $charges, $charges );
$check( 'and the period count does not go backwards', 1 === (int) $fresh->get_period_index(), $fresh->get_period_index() );
$check( 'and it is logged', $logged( $s->get_id(), 'not the latest' ) );

update_option( 'submex_catch_up_policy', $catch_up_before );

// 3. A failed slot that is a stale duplicate is not retried.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_FAILED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a stale failed slot is not retried', 0 === $charges, $charges );
$check( 'it is abandoned', Charge_Slot_Repository::STATE_ABANDONED === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );

// 3b. A duplicate left charging by the old race: once the gateway has no record of it,
// it is not sent again, since the period it would bill is already paid.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a stale duplicate left charging is not re-sent', 0 === $charges, $charges );
$check( 'it is abandoned once the gateway has no record', Charge_Slot_Repository::STATE_ABANDONED === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );

// 3c. A charging slot that is the real current period is still retried with its key.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a current period left charging is retried', 1 === $charges, $charges );

// Negative controls: legitimate charges still go through.

// 4. The next period after a paid one.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'the next period is charged', 1 === $charges, $charges );
$check( 'and paid', Charge_Slot_Repository::STATE_PAID === $slots->find( $s->get_id(), 1 )->state );

// 5. A declined early payment left an abandoned slot for this date; the on-date renewal still runs.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_ABANDONED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'an abandoned early attempt does not block the on-date renewal', 1 === $charges, $charges );

// 6. A failed slot that is the real current period is retried.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_FAILED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a failed current period is retried', 1 === $charges, $charges );

// 7. The first renewal, with no earlier slot at all.
$s       = $make( $due->format( 'Y-m-d H:i:s' ) );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'the first renewal is charged', 1 === $charges, $charges );

foreach ( $made as $id ) {
	foreach ( $renewal_orders( $id ) as $order_id ) {
		$o = wc_get_order( $order_id );
		if ( $o && $o->get_id() !== $id ) {
			$o->delete( true );
		}
	}
	$wpdb->delete( $wpdb->prefix . 'submex_charge_slot', array( 'subscription_id' => $id ) );
	$wpdb->delete( $wpdb->prefix . 'submex_activity', array( 'subscription_id' => $id ) );
	$sub = wc_get_order( $id );
	if ( $sub ) {
		$sub->delete( true );
	}
}

submex_test_done( $fail );
