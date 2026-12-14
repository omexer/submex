<?php
/**
 * Charges whose outcome Submex does not know.
 *
 * - A gateway may say re-sending under the same idempotency key is safe (Charge_Result::resend_safe()):
 *   only the live slot is re-sent; a superseded slot or a subscription ending holds.
 * - A charging slot with no recorded send time may have reached the gateway, so "no record" from
 *   reconcile does not licence a re-send or an abandon.
 * - Slots stuck charging are listed for the merchant, who settles them by hand: "It was paid"
 *   records the payment, "It wasn't paid" releases the attempt for the same key.
 *
 * @package Submex
 */

use Submex\Billing\Unresolved_Charges;
use Submex\Data\Charge_Slot_Repository;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Charge_Result;
use Submex\Gateways\Test_Gateway;

require __DIR__ . '/bootstrap.php';

$GLOBALS['rc_sent']    = array();
$GLOBALS['rc_charge']  = static fn() => Charge_Result::success( 'ch_ok' );
$GLOBALS['rc_verdict'] = static fn() => null;

\Submex\Plugin::instance()->get( 'gateways' )->add(
	new class() implements \Submex\Gateways\Recurring_Gateway {
		public function id(): string { return Test_Gateway::ID; }
		public function title(): string { return 'Harness'; }
		public function model(): \Submex\Gateways\Gateway_Model { return \Submex\Gateways\Gateway_Model::Tokenized; }
		public function supports( string $f ): bool { return true; }
		public function create_mandate( Subscription $s, \WC_Order $o ): Charge_Result { return Charge_Result::success( 'm' ); }
		public function charge_renewal( Subscription $s, \WC_Order $r, string $k ): Charge_Result {
			$GLOBALS['rc_sent'][] = $k;
			return ( $GLOBALS['rc_charge'] )();
		}
		public function reconcile( Subscription $s, string $k ): ?Charge_Result { return ( $GLOBALS['rc_verdict'] )(); }
		public function cancel_mandate( Subscription $s ): bool { return true; }
		public function update_payment_method( Subscription $s, string $t ): bool { return true; }
	}
);

global $wpdb;

$slots     = \Submex\Plugin::instance()->get( 'charge_slots' );
$processor = \Submex\Plugin::instance()->get( 'processor' );
$product   = submex_test_product();
$utc       = new DateTimeZone( 'UTC' );
$due       = new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), $utc );
$made      = array();
$table     = $wpdb->prefix . 'submex_charge_slot';

$make = function ( string $next_payment, ?Subscription_Status $status = null ) use ( $product, &$made ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Test_Gateway::ID );
	$s->set_address( array( 'first_name' => 'Unknown', 'email' => 'unknown@example.test', 'country' => 'US' ), 'billing' );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->set_next_payment( $next_payment );
	$s->transition_to( Subscription_Status::Pending );
	$s->calculate_totals( false );
	$s->save();
	$s->transition_to( Subscription_Status::Active );
	$s->save();
	if ( $status ) {
		$s->transition_to( $status );
		$s->save();
	}
	$made[] = $s->get_id();
	return $s;
};

// A slot as an earlier run left it. $sent: seconds ago it was sent, or null for no recorded send time.
$slot = function ( int $id, int $index, DateTimeImmutable $from, string $state, ?int $sent = 60 ) use ( $slots, $wpdb, $table ): object {
	$row  = $slots->claim( $id, $index, $from, $from, $from->modify( '+1 month' ) );
	$data = array( 'state' => $state );
	if ( null !== $sent ) {
		$data['sent_gmt'] = gmdate( 'Y-m-d H:i:s', time() - $sent );
	}
	$wpdb->update( $table, $data, array( 'id' => $row->id ) );
	return $slots->find( $id, $index );
};

$state  = fn( int $id, int $index ): string => (string) ( $slots->find( $id, $index )->state ?? '' );
$logged = function ( int $id, string $needle ) use ( $wpdb ): bool {
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_activity WHERE subscription_id = %d AND message LIKE %s", $id, '%' . $wpdb->esc_like( $needle ) . '%' ) );
};
$reset = function ( ?Closure $verdict = null, ?Closure $charge = null ): void {
	$GLOBALS['rc_sent']    = array();
	$GLOBALS['rc_verdict'] = $verdict ?? static fn() => null;
	$GLOBALS['rc_charge']  = $charge ?? static fn() => Charge_Result::success( 'ch_ok' );
};

echo "\n1. The result type\n";
$safe = Charge_Result::resend_safe( 'No answer stored yet.' );
$check( 'resend_safe is an unknown outcome to every existing check', $safe->is_transient() && ! $safe->is_success() && ! $safe->is_definitive_decline() );
$check( 'and says so', $safe->is_resend_safe() );
$check( 'a plain error is not resend-safe', ! Charge_Result::error( 'x' )->is_resend_safe() );

echo "\n2. Resend-safe: only the live slot is sent again\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$live = $slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING );
$reset( static fn() => Charge_Result::resend_safe( 'Ask again.' ) );
$processor->process( $s->get_id() );
$check( 'the live slot is sent once more', 1 === count( $GLOBALS['rc_sent'] ), $GLOBALS['rc_sent'] );
$check( 'under the same idempotency key', ( $GLOBALS['rc_sent'][0] ?? '' ) === $slots->idempotency_key( $live ) );
$check( 'and the answer settles it', Charge_Slot_Repository::STATE_PAID === $state( $s->get_id(), 1 ), $state( $s->get_id(), 1 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING );
$reset( static fn() => Charge_Result::resend_safe( 'Ask again.' ) );
$processor->process( $s->get_id() );
$check( 'a superseded slot is not sent again', array() === $GLOBALS['rc_sent'], $GLOBALS['rc_sent'] );
$check( 'and stays charging', Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 1 ), $state( $s->get_id(), 1 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ), Subscription_Status::PendingCancel );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_CHARGING );
$reset( static fn() => Charge_Result::resend_safe( 'Ask again.' ) );
$processor->process( $s->get_id() );
$check( 'a subscription ending is not sent again', array() === $GLOBALS['rc_sent'], $GLOBALS['rc_sent'] );
$check( 'and does not end while it is unknown', Subscription_Status::PendingCancel === wc_get_order( $s->get_id() )->get_status_enum() && Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 0 ) );

echo "\n3. A charging slot with no recorded send time is unknown, never \"no record\"\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, null );
$reset();
$processor->process( $s->get_id() );
$check( 'no record from the gateway does not re-send it', array() === $GLOBALS['rc_sent'], $GLOBALS['rc_sent'] );
$check( 'it stays charging', Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 1 ) );
$check( 'and the history says why', $logged( $s->get_id(), 'no recorded send time' ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, null );
$reset();
$processor->process( $s->get_id() );
$check( 'a superseded one is not abandoned on "no record"', Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 1 ), $state( $s->get_id(), 1 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ), Subscription_Status::PendingCancel );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_CHARGING, null );
$reset();
$processor->process( $s->get_id() );
$check( 'an ending subscription with one does not end', Subscription_Status::PendingCancel === wc_get_order( $s->get_id() )->get_status_enum() && Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 0 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING );
$reset();
$processor->process( $s->get_id() );
$check( 'with a recorded send time, "no record" still retries the same slot', 1 === count( $GLOBALS['rc_sent'] ) && Charge_Slot_Repository::STATE_PAID === $state( $s->get_id(), 1 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$reset( null, static fn() => Charge_Result::error( 'timeout' ) );
$before = time();
$processor->process( $s->get_id() );
$open = $slots->latest_unsettled( $s->get_id() );
$check( 'a charge records when it was sent', $open && ! empty( $open->sent_gmt ) && strtotime( $open->sent_gmt . ' UTC' ) >= $before - 1, $open->sent_gmt ?? null );

echo "\n4. Renewals needing attention\n";
$charges = \Submex\Plugin::instance()->get( 'unresolved_charges' );
$check( 'the service is registered', $charges instanceof Unresolved_Charges );
$hours = Unresolved_Charges::hours();
$old   = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $old->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$old_slot = $slot( $old->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$new      = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $new->get_id(), 0, $due, Charge_Slot_Repository::STATE_CHARGING, 60 );
$listed = array_map( 'intval', wp_list_pluck( $charges->slots(), 'subscription_id' ) );
$check( 'a slot charging longer than the threshold is listed', in_array( $old->get_id(), $listed, true ), $listed );
$check( 'a recent one is not', ! in_array( $new->get_id(), $listed, true ) );
$retried = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $retried->get_id(), 0, $due, Charge_Slot_Repository::STATE_CHARGING, 60 );
$wpdb->update( $table, array( 'created_gmt' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ), array( 'subscription_id' => $retried->get_id() ) );
$check( 'the age is counted from the last send, not the claim', ! in_array( $retried->get_id(), array_map( 'intval', wp_list_pluck( $charges->slots(), 'subscription_id' ) ), true ) );

$unresolved = current( array_filter( \Submex\Admin\Settings::status_checks(), static fn( $c ) => 'Unresolved charges' === $c['label'] ) );
$check( 'the status check lists it with a link to the subscription', $unresolved && ! $unresolved['ok'] && str_contains( implode( ' ', $unresolved['items'] ?? array() ), 'subscription=' . $old->get_id() ), $unresolved );

$user_before = get_current_user_id();
$admin       = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
wp_set_current_user( $admin );
$dismissed_before = get_user_meta( $admin, 'submex_dismissed_notices', true );
delete_user_meta( $admin, 'submex_dismissed_notices' );
set_current_screen( 'woocommerce_page_wc-settings' );
ob_start();
$charges->notice();
$notice = (string) ob_get_clean();
$check( 'an admin notice says renewals need attention', str_contains( $notice, 'need' ) && str_contains( $notice, Unresolved_Charges::NOTICE ), $notice );
ob_start();
$charges->render_list();
$list = (string) ob_get_clean();
$check( 'the list offers both actions with a confirmation', str_contains( $list, 'It was paid' ) && str_contains( $list, 'It wasn&#039;t paid' ) && 2 <= substr_count( $list, 'confirm(' ), $list );
$check( 'each action carries a nonce', str_contains( $list, '_wpnonce=' ) );
wp_set_current_user( 0 );
ob_start();
$charges->notice();
$check( 'no notice without the capability', '' === trim( (string) ob_get_clean() ) );

// The handler refuses a forged or unauthorised request before doing anything.
$die = static fn() => static function () { throw new RuntimeException( 'died' ); };
add_filter( 'wp_die_handler', $die );
wp_set_current_user( $admin );
$_GET = array( 'subscription' => $old->get_id(), 'period' => 1, 'paid' => 1, '_wpnonce' => 'forged' );
try {
	$charges->handle();
	$died = false;
} catch ( RuntimeException $e ) {
	$died = true;
}
$check( 'a forged nonce is refused', $died && Charge_Slot_Repository::STATE_CHARGING === $state( $old->get_id(), 1 ) );
wp_set_current_user( 0 );
$_GET['_wpnonce'] = wp_create_nonce( Unresolved_Charges::ACTION . '_' . $old->get_id() . '_1_1' );
try {
	$charges->handle();
	$died = false;
} catch ( RuntimeException $e ) {
	$died = true;
}
$check( 'a user without the capability is refused', $died && Charge_Slot_Repository::STATE_CHARGING === $state( $old->get_id(), 1 ) );
remove_filter( 'wp_die_handler', $die );
$_GET = array();
wp_set_current_user( $admin );

echo "\n5. It was paid\n";
$reset();
$check( 'it records the payment', $processor->resolve_unknown( $old->get_id(), 1, true ) );
$fresh = wc_get_order( $old->get_id() );
$order = wc_get_order( (int) $slots->find( $old->get_id(), 1 )->renewal_order_id );
$check( 'the slot is paid', Charge_Slot_Repository::STATE_PAID === $state( $old->get_id(), 1 ) );
$check( 'its renewal order is paid', $order && $order->is_paid(), $order ? $order->get_status() : null );
$check( 'the subscription moves on a period', 1 === (int) $fresh->get_period_index() && $due->modify( '+1 month' ) <= new DateTimeImmutable( (string) $fresh->get_next_payment(), $utc ), $fresh->get_next_payment() );
$check( 'the gateway is not contacted', array() === $GLOBALS['rc_sent'] );
$check( 'the history names who confirmed it', $logged( $old->get_id(), 'marked paid by' ) );
$check( 'a slot no longer charging cannot be settled again', ! $processor->resolve_unknown( $old->get_id(), 1, true ) && ! $processor->resolve_unknown( $old->get_id(), 1, false ) );
$listed = array_map( 'intval', wp_list_pluck( $charges->slots(), 'subscription_id' ) );
$check( 'and it leaves the list', ! in_array( $old->get_id(), $listed, true ) );

$ending = $make( $due->format( 'Y-m-d H:i:s' ), Subscription_Status::PendingCancel );
$slot( $ending->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$reset();
$check( 'a cancelling subscription can be marked paid', $processor->resolve_unknown( $ending->get_id(), 0, true ) );
$fresh = wc_get_order( $ending->get_id() );
$check( 'it keeps cancelling, now at the end of the period just paid', Subscription_Status::PendingCancel === $fresh->get_status_enum() && $due->format( 'Y-m-d H:i:s' ) === (string) $fresh->get_next_payment(), array( $fresh->get_status(), $fresh->get_next_payment() ) );

echo "\n6. It wasn't paid\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$stuck = $slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$key   = $slots->idempotency_key( $stuck );
$reset();
$check( 'it releases the attempt', $processor->resolve_unknown( $s->get_id(), 1, false ) );
$check( 'the slot is no longer charging', Charge_Slot_Repository::STATE_FAILED === $state( $s->get_id(), 1 ), $state( $s->get_id(), 1 ) );
$check( 'with the same idempotency key', $key === $slots->idempotency_key( $slots->find( $s->get_id(), 1 ) ) );
$check( 'the gateway is not contacted by the action itself', array() === $GLOBALS['rc_sent'] );
$check( 'a renewal run is queued', (bool) as_next_scheduled_action( 'submex_scheduled_renewal', array( 'subscription_id' => $s->get_id() ), 'submex' ) );
$check( 'the history names who confirmed it', $logged( $s->get_id(), 'marked not paid by' ) );
$processor->process( $s->get_id() );
$check( 'the next run charges it once, under the same key', array( $key ) === $GLOBALS['rc_sent'], $GLOBALS['rc_sent'] );
$check( 'and it is paid', Charge_Slot_Repository::STATE_PAID === $state( $s->get_id(), 1 ) );
$check( 'no decline was recorded, so no dunning email', ! $logged( $s->get_id(), 'declined' ) );

echo "\n7. Resend-safe never re-sends a slot with no recorded send time\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, null );
$reset( static fn() => Charge_Result::resend_safe( 'Ask again.' ) );
$processor->process( $s->get_id() );
$check( 'it is not sent: the key may be gone at the provider', array() === $GLOBALS['rc_sent'], $GLOBALS['rc_sent'] );
$check( 'and it stays charging', Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 1 ) );

echo "\n8. The age is counted from the first send of the key\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$first = $slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 2 ) * HOUR_IN_SECONDS );
$reset( null, static fn() => Charge_Result::error( 'timeout again' ) );
$processor->process( $s->get_id() );
$check( 'a re-send went out', 1 === count( $GLOBALS['rc_sent'] ) );
$check( 'but it keeps the first send time', $first->sent_gmt === $slots->find( $s->get_id(), 1 )->sent_gmt, array( $first->sent_gmt, $slots->find( $s->get_id(), 1 )->sent_gmt ) );
$check( 'so a slot re-sent every hour is still listed', in_array( $s->get_id(), array_map( 'intval', wp_list_pluck( $charges->slots(), 'subscription_id' ) ), true ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$reset( null, static fn() => Charge_Result::soft_decline( 'insufficient_funds' ) );
$processor->process( $s->get_id() );
$declined = $slots->latest_unsettled( $s->get_id() );
$check( 'a decline starts the next key afresh', $declined && Charge_Slot_Repository::STATE_FAILED === $declined->state && empty( $declined->sent_gmt ), $declined );

$pend = $make( $due->format( 'Y-m-d H:i:s' ) );
$pslot = $slot( $pend->get_id(), 0, $due, Charge_Slot_Repository::STATE_PENDING, 60 );
$slots->leave_pending( (int) $pslot->id, Charge_Slot_Repository::STATE_FAILED );
$check( 'a pending charge that fails also starts the next key afresh', empty( $slots->find( $pend->get_id(), 0 )->sent_gmt ) );

echo "\n9. After \"It wasn't paid\", the next run asks the gateway once more first\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$reset();
$processor->resolve_unknown( $s->get_id(), 1, false );
$reset( static fn() => Charge_Result::success( 'ch_found_late' ) );
$processor->process( $s->get_id() );
$check( 'a payment the gateway now finds is recorded, not charged again', array() === $GLOBALS['rc_sent'] && Charge_Slot_Repository::STATE_PAID === $state( $s->get_id(), 1 ), $GLOBALS['rc_sent'] );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_PAID );
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$reset();
$processor->resolve_unknown( $s->get_id(), 1, false );
$reset( static fn() => Charge_Result::error( 'search failed' ) );
$processor->process( $s->get_id() );
$processor->process( $s->get_id() );
$check( 'a lookup that cannot answer is asked again, not sent', array() === $GLOBALS['rc_sent'] && Charge_Slot_Repository::STATE_FAILED === $state( $s->get_id(), 1 ), $GLOBALS['rc_sent'] );
$processor->process( $s->get_id() );
$check( 'after three tries the person\'s answer stands and it is sent once', 1 === count( $GLOBALS['rc_sent'] ) && Charge_Slot_Repository::STATE_PAID === $state( $s->get_id(), 1 ), $GLOBALS['rc_sent'] );
$processor->process( $s->get_id() );
$check( 'and nothing more is sent', 1 === count( $GLOBALS['rc_sent'] ) );

echo "\n10. A subscription that is not renewing\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ), Subscription_Status::PendingCancel );
$slot( $s->get_id(), 0, $due->modify( '-1 month' ), Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$reset();
$check( '"It wasn\'t paid" is accepted', $processor->resolve_unknown( $s->get_id(), 0, false ) );
$check( 'the attempt is abandoned rather than sent again', Charge_Slot_Repository::STATE_ABANDONED === $state( $s->get_id(), 0 ), $state( $s->get_id(), 0 ) );
$abandoned_order = wc_get_order( (int) $slots->find( $s->get_id(), 0 )->renewal_order_id );
$check( 'and its renewal order cannot be paid any more', ! $abandoned_order || $abandoned_order->has_status( 'cancelled' ), $abandoned_order ? $abandoned_order->get_status() : null );
$processor->process( $s->get_id() );
$check( 'the subscription then ends without a charge', array() === $GLOBALS['rc_sent'] && Subscription_Status::Cancelled === wc_get_order( $s->get_id() )->get_status_enum(), wc_get_order( $s->get_id() )->get_status() );

echo "\n11. A superseded slot found paid\n";
$s = $make( $due->modify( '+1 month' )->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_PAID );
$s->set_period_index( 0 );
$s->save();
$slot( $s->get_id(), 1, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$check( 'it can be recorded as paid', $processor->resolve_unknown( $s->get_id(), 1, true ) );
$fresh = wc_get_order( $s->get_id() );
$check( 'without moving the schedule', 0 === (int) $fresh->get_period_index() && $due->modify( '+1 month' )->format( 'Y-m-d H:i:s' ) === (string) $fresh->get_next_payment(), array( $fresh->get_period_index(), $fresh->get_next_payment() ) );
$check( 'and the history warns of a likely double charge', $logged( $s->get_id(), 'refund' ) );

echo "\n12. Refusals\n";
$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
$sca = wc_create_order( array( 'customer_id' => 1 ) );
$sca->update_meta_data( '_submex_action_url', 'https://example.test/3ds' );
$sca->set_status( 'on-hold' );
$sca->save();
$slots->attach_order( (int) $slots->find( $s->get_id(), 0 )->id, $sca->get_id() );
$check( 'a renewal waiting for its customer to confirm is not listed', ! in_array( $s->get_id(), array_map( 'intval', wp_list_pluck( $charges->slots(), 'subscription_id' ) ), true ) );
$check( 'and cannot be settled by hand', ! $processor->resolve_unknown( $s->get_id(), 0, false ) && ! $processor->resolve_unknown( $s->get_id(), 0, true ) && Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 0 ) );

$s = $make( $due->format( 'Y-m-d H:i:s' ) );
$slot( $s->get_id(), 0, $due, Charge_Slot_Repository::STATE_CHARGING, ( $hours + 1 ) * HOUR_IN_SECONDS );
\Submex\Plugin::instance()->get( 'lock' )->acquire( $s->get_id() );
$check( 'nothing changes while a renewal run holds the lock', ! $processor->resolve_unknown( $s->get_id(), 0, true ) && Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 0 ) );
\Submex\Plugin::instance()->get( 'lock' )->release( $s->get_id() );
add_filter( 'wp_die_handler', $die );
$_GET = array( 'subscription' => $s->get_id(), 'period' => 0, 'paid' => 1, '_wpnonce' => wp_create_nonce( Unresolved_Charges::ACTION . '_' . $s->get_id() . '_0_0' ) );
try {
	$charges->handle();
	$died = false;
} catch ( RuntimeException $e ) {
	$died = true;
}
$check( 'a "not paid" nonce cannot be replayed as "paid"', $died && Charge_Slot_Repository::STATE_CHARGING === $state( $s->get_id(), 0 ) );
remove_filter( 'wp_die_handler', $die );
$_GET = array();

wp_set_current_user( $user_before );
'' === $dismissed_before || false === $dismissed_before ? delete_user_meta( $admin, 'submex_dismissed_notices' ) : update_user_meta( $admin, 'submex_dismissed_notices', $dismissed_before );

foreach ( $made as $id ) {
	as_unschedule_all_actions( 'submex_scheduled_renewal', array( 'subscription_id' => $id ), 'submex' );
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT renewal_order_id FROM {$table} WHERE subscription_id = %d AND renewal_order_id IS NOT NULL", $id ) ) as $order_id ) {
		$o = wc_get_order( (int) $order_id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	$wpdb->delete( $table, array( 'subscription_id' => $id ) );
	$wpdb->delete( $wpdb->prefix . 'submex_activity', array( 'subscription_id' => $id ) );
	$sub = wc_get_order( $id );
	if ( $sub ) {
		$sub->delete( true );
	}
}

submex_test_done( $fail );
