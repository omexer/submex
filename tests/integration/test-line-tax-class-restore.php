<?php
/**
 * One-time upgrade: subscription lines created before they kept their tax class get the
 * class back from their parent order line, so reduced-rate products renew at their rate.
 *
 * Run: tools/test.sh line-tax-class
 *
 * @package Submex
 */

use Submex\Billing\Line_Tax_Class_Restore;
use Submex\Billing\Renewal_Scheduler;
use Submex\Data\Activity_Repository;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;

require __DIR__ . '/bootstrap.php';

$plugin  = \Submex\Plugin::instance();
$restore = $plugin->get( 'tax_class_restore' );

if ( ! $restore instanceof Line_Tax_Class_Restore ) {
	submex_test_abort( 'the tax class restore service is not registered' );
}

if ( WC_Tax::find_rates( array( 'country' => 'GB' ) ) ) {
	submex_test_abort( 'this site already has GB tax rates; the expected totals would be wrong' );
}

update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'no' );
update_option( 'woocommerce_tax_based_on', 'billing' );
update_option( 'woocommerce_default_country', 'GB' );

WC_Tax::create_tax_class( 'SK Restore Reduced', 'sk-restore-reduced' );
$rates = array(
	WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'GB', 'tax_rate' => '20.0000', 'tax_rate_name' => 'VAT', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => '' ) ),
	WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'GB', 'tax_rate' => '5.0000', 'tax_rate_name' => 'Reduced', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_order' => 0, 'tax_rate_class' => 'sk-restore-reduced' ) ),
);
WC_Cache_Helper::invalidate_cache_group( 'taxes' );

$state_before = get_option( Line_Tax_Class_Restore::OPTION, null );
$orders       = array();
$product      = submex_test_product();
$activity     = $plugin->get( 'activity' );

$parent = static function ( array $classes ) use ( &$orders, $product ): WC_Order {
	$o = wc_create_order();
	$o->set_address( array( 'country' => 'GB', 'email' => 'restore@example.test' ), 'billing' );

	foreach ( $classes as $class ) {
		$item = new WC_Order_Item_Product();
		$item->set_props( array( 'product_id' => $product->get_id(), 'quantity' => 1, 'tax_class' => $class, 'subtotal' => '10.00', 'total' => '10.00' ) );
		$o->add_item( $item );
	}

	$o->calculate_totals( true );
	$o->set_status( 'completed' );
	$o->save();
	$orders[] = $o->get_id();

	return $o;
};

// A subscription as the old factory wrote it: line without a class.
$sub = static function ( WC_Order $from, string $line_class = '', bool $show_tax = true, Subscription_Status $status = Subscription_Status::Active ) use ( &$orders, $product ): Subscription {
	$s = new Subscription();
	$s->set_parent_order_id( $from->get_id() );
	$s->set_currency( 'USD' );
	$s->set_address( array( 'country' => 'GB', 'email' => 'restore@example.test' ), 'billing' );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) );

	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'product_id' => $product->get_id(), 'quantity' => 1, 'tax_class' => $line_class, 'subtotal' => '10.00', 'total' => '10.00' ) );
	$s->add_item( $item );
	$s->transition_to( $status );
	$s->update_meta_data( '_submex_activated', 'yes' );

	if ( $show_tax ) {
		$s->calculate_totals( true );
	} else {
		$s->calculate_totals( false );
	}

	$s->save();
	$orders[] = $s->get_id();

	return wc_get_order( $s->get_id() );
};

$line_class = static function ( int $id ): string {
	$items = array_values( wc_get_order( $id )->get_items() );
	return $items ? $items[0]->get_tax_class() : 'none';
};

$notes = static function ( int $id ) use ( $activity ): int {
	return count( array_filter( $activity->for_subscription( $id ), static fn( $row ) => false !== strpos( (string) $row->message, 'Tax class restored' ) ) );
};

$renewal_total = static function ( Subscription $s ) use ( $plugin, &$orders ): string {
	$order    = $plugin->get( 'order_factory' )->create( wc_get_order( $s->get_id() ), (object) array( 'id' => 0, 'period_index' => 1, 'covers_from_gmt' => '', 'covers_to_gmt' => '' ) );
	$orders[] = $order->get_id();
	return wc_format_decimal( $order->get_total(), 2 );
};

try {
	echo "== public flag\n";
	$check( 'SUBMEX_RENEWAL_KEEPS_TAX_CLASS is defined and true', defined( 'SUBMEX_RENEWAL_KEEPS_TAX_CLASS' ) && true === SUBMEX_RENEWAL_KEEPS_TAX_CLASS );

	echo "\n== restore one subscription\n";
	$a = $sub( $parent( array( 'sk-restore-reduced' ) ) );
	$check( 'before: old line has no class and shows Standard tax (12.00)', '' === $line_class( $a->get_id() ) && '12.00' === wc_format_decimal( $a->get_total(), 2 ) );
	$check( 'before: a renewal charges Standard (12.00)', '12.00' === $renewal_total( $a ) );

	$check( 'restore reports a change', true === $restore->restore( wc_get_order( $a->get_id() ) ) );
	$a = wc_get_order( $a->get_id() );
	$check( 'line gets the parent line\'s class', 'sk-restore-reduced' === $line_class( $a->get_id() ) );
	$check( 'subscription now shows the reduced rate (10.50)', '10.50' === wc_format_decimal( $a->get_total(), 2 ), $a->get_total() );
	$check( 'a renewal now charges the reduced rate (10.50)', '10.50' === $renewal_total( $a ) );
	$check( 'one activity note', 1 === $notes( $a->get_id() ) );
	$check( 'second run changes nothing and adds no note', false === $restore->restore( wc_get_order( $a->get_id() ) ) && 1 === $notes( $a->get_id() ) );

	echo "\n== left alone\n";
	$b = $sub( $parent( array( 'sk-restore-reduced', '' ) ) );
	$check( 'parent has the product at two classes: untouched', false === $restore->restore( $b ) && '' === $line_class( $b->get_id() ) );

	$c = $sub( $parent( array( '' ) ) );
	$check( 'parent line is Standard: untouched', false === $restore->restore( $c ) && 0 === $notes( $c->get_id() ) );

	$d = $sub( $parent( array( 'zero-rate' ) ), 'sk-restore-reduced' );
	$check( 'line that already has a class: untouched', false === $restore->restore( $d ) && 'sk-restore-reduced' === $line_class( $d->get_id() ) );

	$e = $sub( $parent( array( 'sk-restore-reduced' ) ), '', false );
	$before_total = wc_format_decimal( $e->get_total(), 2 );
	$check( 'subscription showing no tax: class restored, totals not recalculated (tax repair still sees it)', true === $restore->restore( $e ) && 'sk-restore-reduced' === $line_class( $e->get_id() ) && $before_total === wc_format_decimal( wc_get_order( $e->get_id() )->get_total(), 2 ) && 0.0 === (float) wc_get_order( $e->get_id() )->get_total_tax() );

	$f = $sub( $parent( array( 'sk-restore-reduced' ) ), '', true, Subscription_Status::Expired );

	echo "\n== the batch run\n";
	$g = $sub( $parent( array( 'sk-restore-reduced' ) ) );

	delete_option( Line_Tax_Class_Restore::OPTION );
	as_unschedule_all_actions( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP );
	$restore->maybe_queue();
	$check( 'maybe_queue queues one action and records it', as_has_scheduled_action( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP ) && 0 === strpos( (string) get_option( Line_Tax_Class_Restore::OPTION ), 'queued:' ) );
	$check( 'the chain starts from id 0', as_has_scheduled_action( Line_Tax_Class_Restore::ACTION, array( 0 ), Renewal_Scheduler::GROUP ) );
	delete_option( Line_Tax_Class_Restore::OPTION );
	$restore->maybe_queue();
	$check( 'a second page load (even with the option lost) queues nothing more', 1 === count( as_get_scheduled_actions( array( 'hook' => Line_Tax_Class_Restore::ACTION, 'status' => 'pending', 'group' => Renewal_Scheduler::GROUP ), 'ids' ) ) );
	as_unschedule_all_actions( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP );


	// Follow the chain the way the queue would, from just below this test's own subscriptions,
	// so nothing else on the site is touched. Returns how many follow-ups were queued.
	$follow = static function ( Line_Tax_Class_Restore $runner, int $cursor, ?callable $between = null ): int {
		$queued = 0;
		for ( $guard = 0; $guard < 1000; $guard++ ) {
			$runner->run( $cursor );
			if ( Line_Tax_Class_Restore::DONE === get_option( Line_Tax_Class_Restore::OPTION ) ) {
				break;
			}
			$next = as_get_scheduled_actions( array( 'hook' => Line_Tax_Class_Restore::ACTION, 'status' => 'pending', 'group' => Renewal_Scheduler::GROUP ) );
			as_unschedule_all_actions( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP );
			if ( 1 !== count( $next ) ) {
				return -1;
			}
			++$queued;
			$cursor = (int) ( array_values( $next )[0]->get_args()[0] ?? 0 );
			if ( $between ) {
				$between();
			}
		}
		return $queued;
	};
	$first_id = $a->get_id() - 1;

	$follow( $restore, $first_id );
	$check( 'the run ends done', Line_Tax_Class_Restore::DONE === get_option( Line_Tax_Class_Restore::OPTION ) );
	$check( 'the run restored an active subscription', 'sk-restore-reduced' === $line_class( $g->get_id() ) && 1 === $notes( $g->get_id() ) );
	$check( 'an ended subscription is not touched', '' === $line_class( $f->get_id() ) );
	$check( 'already restored ones got no second note', 1 === $notes( $a->get_id() ) );

	echo "\n== batches of 2, keyed by id\n";
	$small = new Line_Tax_Class_Restore( $activity, 2 );
	$h     = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$h[] = $sub( $parent( array( 'sk-restore-reduced' ) ) );
	}
	$first_h = $h[0]->get_id() - 1;

	// The reviewer's case: a subscription already handled leaves the status list between batches.
	$cancelled = false;
	$queued    = $follow(
		$small,
		$first_h,
		static function () use ( &$cancelled, $h ) {
			if ( ! $cancelled ) {
				$cancelled = true;
				$first     = wc_get_order( $h[0]->get_id() );
				$first->transition_to( Subscription_Status::Cancelled );
				$first->save();
			}
		}
	);
	$check( 'each full batch queued exactly one follow-up', $queued >= 2, $queued );
	$check( 'a status change mid-run skips nobody: all later ones restored', array( 'sk-restore-reduced', 'sk-restore-reduced', 'sk-restore-reduced', 'sk-restore-reduced' ) === array_map( static fn( $s ) => $line_class( $s->get_id() ), array_slice( $h, 1 ) ) );

		$restore->maybe_queue();
	$check( 'once done, nothing is queued again', ! as_has_scheduled_action( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP ) );
} finally {
	as_unschedule_all_actions( Line_Tax_Class_Restore::ACTION, null, Renewal_Scheduler::GROUP );
	null === $state_before ? delete_option( Line_Tax_Class_Restore::OPTION ) : update_option( Line_Tax_Class_Restore::OPTION, $state_before, true );

	foreach ( array_unique( $orders ) as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
	}

	foreach ( $rates as $rate ) {
		WC_Tax::_delete_tax_rate( $rate );
	}
	WC_Tax::delete_tax_class_by( 'slug', 'sk-restore-reduced' );
	WC_Cache_Helper::invalidate_cache_group( 'taxes' );
}

submex_test_done( $fail );
