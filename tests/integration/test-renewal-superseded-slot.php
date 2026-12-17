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
		public function model(): \Submex\Gateways\Gateway_Model { return empty( $GLOBALS['submex_test_gateway_managed'] ) ? \Submex\Gateways\Gateway_Model::Tokenized : \Submex\Gateways\Gateway_Model::GatewayManaged; }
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

$stalled_before = get_option( \Submex\Billing\Renewal_Stall_Notice::OPTION, null );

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
$check( 'a paid latest period is not flagged as stalled', ! in_array( $s->get_id(), (array) get_option( \Submex\Billing\Renewal_Stall_Notice::OPTION, array() ), true ) );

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

// 2e. That skip repeats every run until the date is fixed, so the merchant gets an admin notice,
// and the history a single line rather than one per run.
$stalls     = \Submex\Plugin::instance()->get( 'renewal_stalls' );
$log_count  = function ( int $id, string $needle ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_activity WHERE subscription_id = %d AND message LIKE %s", $id, '%' . $wpdb->esc_like( $needle ) . '%' ) );
};
$check( 'the stalled subscription is flagged for the merchant', in_array( $s->get_id(), $stalls->stalled_ids(), true ), $stalls->stalled_ids() );
$processor->process( $s->get_id() );
$processor->process( $s->get_id() );
$check( 'and later runs log nothing more', 1 === $log_count( $s->get_id(), 'not the latest' ), $log_count( $s->get_id(), 'not the latest' ) );
$check( 'or charge', 0 === $charges, $charges );

$processor->process( $s->get_id(), true );
$check( 'but a renewal asked for by hand is answered in the history', 2 === $log_count( $s->get_id(), 'not the latest' ), $log_count( $s->get_id(), 'not the latest' ) );
$check( 'and still charges nothing', 0 === $charges, $charges );

// Where something else decides the billing, changing the date would not help, so no notice.
$held = wc_get_order( $s->get_id() );
\Submex\Billing\Billing_Hold::hold( $held, 'harness' );
$check( 'a held subscription is not called stalled', ! $stalls->is_stalled( $s->get_id() ) );
\Submex\Billing\Billing_Hold::release( wc_get_order( $s->get_id() ) );
$check( 'but is again once released', $stalls->is_stalled( $s->get_id() ) );
$open = $slot( $s->get_id(), 2, $long_ago->modify( '+2 months' ), Charge_Slot_Repository::STATE_FAILED );
$check( 'nor is one with an unsettled charge', ! $stalls->is_stalled( $s->get_id() ) );
$wpdb->delete( $wpdb->prefix . 'submex_charge_slot', array( 'id' => $open->id ) );
$GLOBALS['submex_test_gateway_managed'] = true;
$check( 'nor one its gateway bills', ! $stalls->is_stalled( $s->get_id() ) );
unset( $GLOBALS['submex_test_gateway_managed'] );
$clone  = wc_get_order( $s->get_id() );
$origin = $clone->get_meta( '_submex_site_url' );
$clone->update_meta_data( '_submex_site_url', 'https://elsewhere.example.test' );
$clone->save();
$check( 'nor one from another site', ! $stalls->is_stalled( $s->get_id() ) );
$clone->update_meta_data( '_submex_site_url', $origin );
$clone->save();

$user_before = get_current_user_id();
wp_set_current_user( (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 ) );
$screen_before    = $GLOBALS['current_screen'] ?? null;
$dismissed_before = get_user_meta( get_current_user_id(), 'submex_dismissed_notices', true );
delete_user_meta( get_current_user_id(), 'submex_dismissed_notices' );
set_current_screen( 'woocommerce_page_wc-settings' );
ob_start();
$stalls->notice();
$notice = (string) ob_get_clean();
$check( 'an admin notice says renewals have stopped', str_contains( $notice, 'renewals have stopped' ), $notice );
$check( 'and links to the subscription', str_contains( $notice, 'subscription=' . $s->get_id() ), $notice );

$check( 'and says when its latest paid period ends', str_contains( $notice, 'paid until ' . $long_ago->modify( '+2 months' )->format( 'Y-m-d H:i' ) . ' UTC' ), $notice );

$paid_through = $long_ago->modify( '+2 months' )->format( 'Y-m-d H:i:s' );
$fixed        = wc_get_order( $s->get_id() );
$fixed->set_next_payment( $paid_through );
$fixed->save();
$check( 'once the date is set after the latest paid period, it is no longer flagged', ! in_array( $s->get_id(), $stalls->stalled_ids(), true ), $stalls->stalled_ids() );
ob_start();
$stalls->notice();
$after_fix = (string) ob_get_clean();
$check( 'and the notice no longer names it', ! str_contains( $after_fix, 'subscription=' . $s->get_id() ), $after_fix );
// Flagged again by hand: the checks above already dropped it, and the renewal itself must clear it.
$stalls->flag( $s->get_id() );
$charges = 0;
$processor->process( $s->get_id(), true );
$check( 'and it renews again (billed now, since the new date is ahead)', 1 === $charges, $charges );
$check( 'and the flag is cleared, so a later stall is logged again', ! in_array( $s->get_id(), (array) get_option( \Submex\Billing\Renewal_Stall_Notice::OPTION, array() ), true ) );
$GLOBALS['current_screen'] = $screen_before;
if ( $dismissed_before ) {
	update_user_meta( get_current_user_id(), 'submex_dismissed_notices', $dismissed_before );
}
wp_set_current_user( $user_before );

// 2f. The last paid period was paid after it had ended, so its charge had moved the next payment on
// to the first date after that payment. The notice names that date, not the end of the period.
$older = new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ), $utc );
$s     = $make( $older->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $older, Charge_Slot_Repository::STATE_PAID );
$late  = $slot( $s->get_id(), 1, $older->modify( '+1 month' ), Charge_Slot_Repository::STATE_PAID );
$ended = new DateTimeImmutable( $late->covers_to_gmt, $utc );
$order = wc_create_order();
$order->set_date_paid( $ended->modify( '+5 days' )->getTimestamp() );
$order->update_meta_data( '_submex_subscription_id', $s->get_id() );
$order->save();
$slots->attach_order( (int) $late->id, $order->get_id() );
$s->set_period_index( 1 );
$s->save();
$until = new ReflectionMethod( $stalls, 'paid_until' );
$want  = \Submex\Domain\Billing_Schedule::from_subscription( $s )->next_date_from( $ended )->format( 'Y-m-d H:i' ) . ' UTC';
$check( 'a period paid late is shown as paid until the date that payment moved it to', $want === $until->invoke( $stalls, $s->get_id() ), array( $want, $until->invoke( $stalls, $s->get_id() ) ) );
// A newer index covering older dates, as a date set back by hand under "charge all" leaves.
$slot( $s->get_id(), 2, $older->modify( '-2 months' ), Charge_Slot_Repository::STATE_PAID );
$check( 'and a newer charge for older dates does not pull it back', $want === $until->invoke( $stalls, $s->get_id() ), array( $want, $until->invoke( $stalls, $s->get_id() ) ) );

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

// 3d. Two stale-race slots, both still claimed: the higher one is refused, and the lower
// one, the real period, is then charged once.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CLAIMED );
$slot( $s->get_id(), 2, $due, Charge_Slot_Repository::STATE_CLAIMED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'with a lower claimed slot on the same date, the higher one is not charged', 0 === $charges, $charges );
$check( 'and is abandoned', Charge_Slot_Repository::STATE_ABANDONED === $slots->find( $s->get_id(), 2 )->state, $slots->find( $s->get_id(), 2 )->state );
$processor->process( $s->get_id() );
$processor->process( $s->get_id() );
$check( 'the lower one is then charged exactly once', 1 === $charges, $charges );
$check( 'and paid', Charge_Slot_Repository::STATE_PAID === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );

// 3e. A lower slot waiting on the bank (pending) for the same date: the duplicate is refused
// and the pending one is left alone.
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PENDING );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CLAIMED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a duplicate of a pending period is not charged', 0 === $charges, $charges );
$check( 'and is abandoned', Charge_Slot_Repository::STATE_ABANDONED === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );
$check( 'the pending slot is left pending', Charge_Slot_Repository::STATE_PENDING === $slots->find( $s->get_id(), 0 )->state, $slots->find( $s->get_id(), 0 )->state );

// 3f. Two workers holding one claimed slot: only one moves it to charging.
$s     = $make( $due->format( 'Y-m-d H:i:s' ) );
$one   = $slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_CLAIMED );
$first = $slots->start_charging( (int) $one->id );
$again = $slots->start_charging( (int) $one->id );
$check( 'the first worker moves the slot to charging', true === $first );
$check( 'the second worker does not', false === $again );
$check( 'a charging slot cannot be abandoned as unsent', false === $slots->abandon_unsent( (int) $one->id ) );
$wpdb->update( $wpdb->prefix . 'submex_charge_slot', array( 'state' => Charge_Slot_Repository::STATE_PAID ), array( 'id' => $one->id ) );

// 3g. A crash left the current period claimed with no order: the next run picks it up and
// charges it once, rather than skipping it as "already claimed".
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CLAIMED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a crash-left claimed slot is charged on the next run', 1 === $charges, $charges );
$check( 'and paid', Charge_Slot_Repository::STATE_PAID === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );
$check( 'with a renewal order', 0 < (int) $slots->find( $s->get_id(), 1 )->renewal_order_id );

// 3h. Gateway-managed: a stale duplicate is refused too, so it never waits for a webhook
// that would mark a second period paid; a real period still waits.
$GLOBALS['submex_test_gateway_managed'] = true;
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CLAIMED );
$charges = 0;
$processor->process( $s->get_id() );
$check( 'a gateway-managed duplicate is abandoned', Charge_Slot_Repository::STATE_ABANDONED === $slots->find( $s->get_id(), 1 )->state, $slots->find( $s->get_id(), 1 )->state );
$check( 'and nothing is charged', 0 === $charges, $charges );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$processor->process( $s->get_id() );
$check( 'a gateway-managed real period waits for its webhook', Charge_Slot_Repository::STATE_CLAIMED === $slots->find( $s->get_id(), 1 )?->state, $slots->find( $s->get_id(), 1 )?->state );
$check( 'and is not charged by us', 0 === $charges, $charges );
unset( $GLOBALS['submex_test_gateway_managed'] );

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

if ( null === $stalled_before ) {
	delete_option( \Submex\Billing\Renewal_Stall_Notice::OPTION );
} else {
	update_option( \Submex\Billing\Renewal_Stall_Notice::OPTION, $stalled_before, false );
}

submex_test_done( $fail );
