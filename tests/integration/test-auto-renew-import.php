<?php
/**
 * What an importer must know about renewal modes (Submex Migration, T-8):
 * `_submex_auto_renew` is yes/no with missing meaning on, and `no` ENDS the subscription
 * at its next due date, so an import never writes `no`. A "manual renewal" subscription is
 * imported with the manual payment method instead, which raises a renewal order the
 * customer pays through its link, and paying it renews the subscription.
 *
 * @package Submex
 */

use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Manual_Gateway;
use Submex\Gateways\Test_Gateway;
use Submex\Lifecycle\Auto_Renewal;

require __DIR__ . '/bootstrap.php';

global $wpdb;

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

$snapshot = submex_test_site_snapshot();
update_option( 'woocommerce_calc_taxes', 'no' );

$product   = submex_test_product();
$created   = array();
$processor = \Submex\Plugin::instance()->get( 'processor' );

$make = static function ( string $method, ?string $auto_renew ) use ( $product, &$created ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( $method );
	$s->set_address( array( 'first_name' => 'Import', 'email' => 'import@example.test', 'country' => 'US' ), 'billing' );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
	$s->transition_to( Subscription_Status::Pending );
	$s->calculate_totals( false );
	$s->save();
	$s->update_meta_data( '_submex_activated', 'yes' );
	if ( null !== $auto_renew ) {
		$s->update_meta_data( Auto_Renewal::META, $auto_renew );
	}
	$s->transition_to( Subscription_Status::Active );
	$s->save();
	$created[] = $s->get_id();
	return $s;
};

$fresh   = static fn( Subscription $s ): Subscription => wc_get_order( $s->get_id() );
$slots   = static fn( int $id, string $state = '' ): int => (int) $wpdb->get_var(
	'' === $state
		? $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_charge_slot WHERE subscription_id = %d", $id )
		: $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}submex_charge_slot WHERE subscription_id = %d AND state = %s", $id, $state )
);
// Renewal orders by their subscription, read from the authoritative meta table: wc_get_orders()
// meta queries are not relied on across order storages (Pro HANDOVER §4 rule 9).
$renewals = static function ( Subscription $s ) use ( $wpdb ): array {
	$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	$ids  = $hpos
		? $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_submex_subscription_id' AND meta_value = %s", (string) $s->get_id() ) )
		: $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_submex_subscription_id' AND meta_value = %s", (string) $s->get_id() ) );
	return array_values( array_filter( array_map( 'wc_get_order', array_map( 'intval', $ids ) ), static fn( $o ): bool => $o instanceof WC_Order && ! $o instanceof Subscription ) );
};
$renewal  = static fn( Subscription $s ): ?WC_Order => $renewals( $s )[0] ?? null;

echo "\n1. The values\n";
$missing = $make( Test_Gateway::ID, null );
$check( 'missing meta means on', Auto_Renewal::is_on( $missing ) && '' === $missing->get_meta( Auto_Renewal::META ) );
$check( '"yes" is on', Auto_Renewal::is_on( $make( Test_Gateway::ID, 'yes' ) ) );
$check( '"no" is off', ! Auto_Renewal::is_on( $make( Test_Gateway::ID, 'no' ) ) );
$service = new Auto_Renewal( \Submex\Plugin::instance()->get( 'activity' ) );
$setter  = $make( Test_Gateway::ID, null );
$service->set( $setter, false, 'test' );
$off_value = $fresh( $setter )->get_meta( Auto_Renewal::META );
$service->set( $setter, true, 'test' );
$check( 'set() writes exactly "no" and "yes"', 'no' === $off_value && 'yes' === $fresh( $setter )->get_meta( Auto_Renewal::META ), array( $off_value, $fresh( $setter )->get_meta( Auto_Renewal::META ) ) );

echo "\n2. \"no\" ends the subscription at its due date instead of renewing it\n";
$finished = array();
$on_end   = static function ( $s, $reason ) use ( &$finished ): void {
	$finished[] = array( $s->get_id(), $reason );
};
add_action( 'submex_subscription_finished', $on_end, 10, 2 );
foreach ( array( 'tokenized' => Test_Gateway::ID, 'manual' => Manual_Gateway::ID ) as $label => $method ) {
	$finished = array();
	$before   = $charges;
	$off      = $make( $method, 'no' );
	$processor->process( $off->get_id() );
	$check(
		"$label: expired, finished once with the auto-renew reason, nothing charged or raised",
		Subscription_Status::Expired === $fresh( $off )->get_status_enum()
			&& 1 === count( $finished ) && __( 'Automatic renewal was turned off.', 'submex' ) === $finished[0][1]
			&& $before === $charges && 0 === $slots( $off->get_id() ) && null === $renewal( $off ),
		array( $fresh( $off )->get_status(), $finished, $charges - $before, $slots( $off->get_id() ) )
	);
}

echo "\n3. Missing meta renews as usual (control)\n";
$before = $charges;
$processor->process( $missing->get_id() );
$check( 'charged once and still active', $before + 1 === $charges && Subscription_Status::Active === $fresh( $missing )->get_status_enum(), array( $charges - $before, $fresh( $missing )->get_status() ) );
remove_action( 'submex_subscription_finished', $on_end, 10 );

echo "\n4. A manual-renewal subscription renews when the customer pays the link\n";
$manual = $make( Manual_Gateway::ID, null );
$due    = $manual->get_next_payment();
$before = $charges;
$processor->process( $manual->get_id() );
$order = $renewal( $manual );
$check( 'a renewal order is raised, unpaid, with a pay link', $order && $order->needs_payment() && '' !== (string) $order->get_meta( '_submex_action_url' ) && str_contains( (string) $order->get_meta( '_submex_action_url' ), 'order-pay' ), $order ? array( $order->get_status(), $order->get_meta( '_submex_action_url' ) ) : null );
$check( 'nothing is charged automatically', $before === $charges );
$check( 'the subscription waits on hold for the customer', Subscription_Status::OnHold === $fresh( $manual )->get_status_enum(), $fresh( $manual )->get_status() );
$check( 'with no deadline that would fail it', ! as_next_scheduled_action( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, array( 'order_id' => $order ? $order->get_id() : 0 ) ) );
$processor->process( $manual->get_id() );
$check( 'running the renewal again raises no second order', 1 === count( $renewals( $manual ) ), count( $renewals( $manual ) ) );
$order->payment_complete( 'paid-by-customer' );
$manual = $fresh( $manual );
$check( 'paying it settles the period', 1 === $slots( $manual->get_id(), 'paid' ), $slots( $manual->get_id(), 'paid' ) );
$check( 'reactivates the subscription', Subscription_Status::Active === $manual->get_status_enum(), $manual->get_status() );
$check( 'and moves the next payment on by a month', strtotime( $manual->get_next_payment() . ' UTC' ) > strtotime( $due . ' UTC' ) + 27 * DAY_IN_SECONDS, array( $due, $manual->get_next_payment() ) );

as_unschedule_all_actions( \Submex\Billing\Renewal_Processor::ACTION_LAPSE );
$scheduler = \Submex\Plugin::instance()->get( 'scheduler' );
foreach ( $created as $id ) {
	$scheduler->unschedule( $id );
}
submex_test_remove_renewals( $created );
foreach ( $created as $id ) {
	wc_get_order( $id ) && wc_get_order( $id )->delete( true );
}
submex_test_site_restore( $snapshot );

submex_test_done( $fail );
