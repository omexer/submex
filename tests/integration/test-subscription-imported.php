<?php
/**
 * Import::announce() fires submex_subscription_imported once with a normalised context,
 * logs where the subscription came from, still fires inside the quiet scope, and refuses
 * a subscription that is not saved yet.
 *
 * @package Submex
 */

use Submex\Domain\Subscription;
use Submex\Gateways\Test_Gateway;
use Submex\Lifecycle\Import;
use Submex\Plugin;

require __DIR__ . '/bootstrap.php';

$product = submex_test_product();
$created = array();

$make = static function () use ( $product, &$created ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( 1 );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Test_Gateway::ID );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->calculate_totals( false );
	$s->save();
	$created[] = $s->get_id();
	return $s;
};

$heard  = array();
$listen = static function ( $sub, $context ) use ( &$heard ): void {
	$heard[] = array( $sub instanceof Subscription ? $sub->get_id() : 0, $context, submex_is_quiet() );
};
add_action( Import::ACTION, $listen, 10, 2 );

$messages = static fn( int $id ): array => array_map(
	static fn( $row ): string => (string) ( is_array( $row ) ? ( $row['message'] ?? '' ) : ( $row->message ?? '' ) ),
	Plugin::instance()->get( 'activity' )->for_subscription( $id )
);

echo "\n1. Announcing an imported subscription\n";
$sub = $make();
$ok  = Import::announce( $sub, array( 'source' => 'WooCommerce-Subscriptions', 'source_id' => 4512, 'batch' => 'B-7', 'plan' => 'gold' ) );
$check( 'reports true', true === $ok );
$check( 'the action fired once with the subscription', 1 === count( $heard ) && $sub->get_id() === $heard[0][0], $heard );
$check(
	'the context is normalised and keeps the importer\'s extras',
	array( 'source' => 'woocommerce-subscriptions', 'source_id' => '4512', 'batch' => 'b-7', 'plan' => 'gold' ) === ( $heard[0][1] ?? null ),
	$heard[0][1] ?? null
);
$check( 'the activity log says where it came from', in_array( 'Imported from woocommerce-subscriptions (#4512).', $messages( $sub->get_id() ), true ), $messages( $sub->get_id() ) );

echo "\n2. Keys are always present\n";
$heard = array();
$bare  = $make();
Import::announce( $bare, array() );
$check( 'source, source_id and batch default to empty strings', array( 'source' => '', 'source_id' => '', 'batch' => '' ) === ( $heard[0][1] ?? null ), $heard[0][1] ?? null );
$check( 'and the log line still reads', in_array( 'Imported from another plugin.', $messages( $bare->get_id() ), true ), $messages( $bare->get_id() ) );

echo "\n3. It still fires inside the quiet scope\n";
$heard = array();
Plugin::quietly( static fn() => Import::announce( $make(), array( 'source' => 'sfw', 'source_id' => '9' ) ) );
$check( 'listeners run, and can see they are quiet', 1 === count( $heard ) && true === $heard[0][2], $heard );

echo "\n4. An unsaved subscription is refused\n";
$heard = array();
$wrong = 0;
$count = static function () use ( &$wrong ) {
	++$wrong;
};
add_action( 'doing_it_wrong_run', $count );
add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
$unsaved = Import::announce( new Subscription(), array( 'source' => 'x' ) );
remove_filter( 'doing_it_wrong_trigger_error', '__return_false' );
remove_action( 'doing_it_wrong_run', $count );
$check( 'returns false, fires nothing, and flags the mistake', false === $unsaved && array() === $heard && 1 === $wrong, array( $unsaved, $heard, $wrong ) );

remove_action( Import::ACTION, $listen, 10 );
foreach ( $created as $id ) {
	wc_get_order( $id ) && wc_get_order( $id )->delete( true );
}

submex_test_done( $fail );
