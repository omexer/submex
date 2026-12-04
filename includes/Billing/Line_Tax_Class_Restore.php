<?php

namespace Submex\Billing;

use Submex\Data\Activity_Repository;
use Submex\Data\Subscription_Query;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time upgrade: subscriptions created before lines kept their tax class renew a
 * reduced-rate product at the Standard rate. Each line gets back the class its checkout
 * line was taxed at, read from the parent order.
 *
 * Runs once per store in Action Scheduler batches, never on a page load. Only lines with
 * no class are touched, and only when the parent order has exactly one class for that
 * product, so it is safe to run again and never guesses.
 */
class Line_Tax_Class_Restore {

	public const OPTION = 'submex_line_tax_class_restored';

	public const ACTION = 'submex_restore_line_tax_class';

	public const DONE = 'done';

	public const BATCH = 50;

	private const QUEUED = 'queued:';

	public function __construct( private readonly Activity_Repository $activity, private readonly int $batch = self::BATCH ) {}

	public function register(): void {
		add_action( 'init', array( $this, 'maybe_queue' ), 20 );
		add_action( self::ACTION, array( $this, 'run' ) );
	}

	/**
	 * Statuses that can still renew; ended subscriptions are left as they are.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array(
			Subscription_Status::Pending->value,
			Subscription_Status::Trialling->value,
			Subscription_Status::Active->value,
			Subscription_Status::OnHold->value,
			Subscription_Status::PendingCancel->value,
		);
	}

	public function maybe_queue(): void {
		$state = (string) get_option( self::OPTION, '' );

		if ( self::DONE === $state || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		// Queued less than a day ago: leave it to the queue. Older, and it may have been lost.
		if ( 0 === strpos( $state, self::QUEUED ) && (int) substr( $state, strlen( self::QUEUED ) ) > time() - DAY_IN_SECONDS ) {
			return;
		}

		if ( array() === Subscription_Query::ids(
			array(
				'status' => self::statuses(),
				'limit'  => 1,
			)
		) ) {
			update_option( self::OPTION, self::DONE, true );
			return;
		}

		// Unique: two first page loads at once must not start two chains over the same rows.
		if ( ! as_has_scheduled_action( self::ACTION, null, Renewal_Scheduler::GROUP ) ) {
			as_enqueue_async_action( self::ACTION, array( 0 ), Renewal_Scheduler::GROUP, true );
		}

		// Autoloaded: read on every request until it says done.
		update_option( self::OPTION, self::QUEUED . time(), true );
	}

	/**
	 * The next batch after the last subscription id handled; queues the following one until
	 * none is left. Keyed by id, not by page: a subscription that changes status mid-run would
	 * otherwise shift every later row back one page and one would never be read.
	 *
	 * @param int|string $after_id
	 */
	public function run( $after_id = 0 ): void {
		$ids = $this->ids_after( max( 0, (int) $after_id ), max( 1, $this->batch ) );

		foreach ( $ids as $id ) {
			try {
				$subscription = wc_get_order( $id );

				if ( $subscription instanceof Subscription && in_array( $subscription->get_status(), self::statuses(), true ) ) {
					$this->restore( $subscription );
				}
			} catch ( \Throwable $e ) {
				// One broken subscription must not stop the rest; it keeps its old line.
				$this->activity->log( $id, Activity_Repository::TYPE_NOTE, sprintf( 'Tax class could not be restored: %s', $e->getMessage() ) );
			}
		}

		if ( count( $ids ) < max( 1, $this->batch ) ) {
			update_option( self::OPTION, self::DONE, true );
			return;
		}

		as_enqueue_async_action( self::ACTION, array( (int) end( $ids ) ), Renewal_Scheduler::GROUP, true );
		update_option( self::OPTION, self::QUEUED . time(), true );
	}

	/**
	 * Subscription ids after $after_id, oldest first, whatever their status (filtered by the caller).
	 *
	 * @return int[]
	 */
	private function ids_after( int $after_id, int $limit ): array {
		global $wpdb;

		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		// wc_get_orders() has no "id greater than" for both storages; this is a read of ids only.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $hpos
			? $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wc_orders WHERE type = %s AND id > %d ORDER BY id ASC LIMIT %d", Subscription::TYPE, $after_id, $limit ) )
			: $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d", Subscription::TYPE, $after_id, $limit ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', $ids );
	}

	/**
	 * @return bool Whether any line changed.
	 */
	public function restore( Subscription $subscription ): bool {
		$parent = $subscription->get_parent_order_id() ? wc_get_order( $subscription->get_parent_order_id() ) : null;

		if ( ! $parent instanceof \WC_Order || $parent instanceof Subscription ) {
			return false;
		}

		$changed = array();

		foreach ( $subscription->get_items() as $line ) {
			if ( ! $line instanceof \WC_Order_Item_Product || '' !== $line->get_tax_class() ) {
				continue;
			}

			$classes = array();

			foreach ( $parent->get_items() as $bought ) {
				if ( $bought instanceof \WC_Order_Item_Product
					&& (int) $bought->get_product_id() === (int) $line->get_product_id()
					&& (int) $bought->get_variation_id() === (int) $line->get_variation_id() ) {
					$classes[ $bought->get_tax_class() ] = true;
				}
			}

			// Two checkout lines for the same product at different classes: no way to tell which.
			if ( 1 !== count( $classes ) || '' === (string) array_key_first( $classes ) ) {
				continue;
			}

			$line->set_tax_class( (string) array_key_first( $classes ) );
			$changed[] = $line->get_tax_class();
		}

		if ( array() === $changed ) {
			return false;
		}

		$before = $subscription->get_total();

		// A subscription that already shows tax is recalculated so it shows what it will now charge.
		// One that shows none is left as it is: Renewal_Tax_Repair recognises those by their missing tax.
		if ( $subscription->get_items( 'tax' ) || 0.0 !== (float) $subscription->get_total_tax() ) {
			$subscription->calculate_totals( true );
		} else {
			foreach ( $subscription->get_items() as $line ) {
				$line->save();
			}
		}

		$subscription->save();

		$this->activity->log(
			$subscription->get_id(),
			Activity_Repository::TYPE_NOTE,
			sprintf(
				'Tax class restored from order #%1$s (%2$s): renewals now charge the rate checkout charged. Recurring amount %3$s before, %4$s now.',
				$parent->get_order_number(),
				implode( ', ', array_unique( $changed ) ),
				$before,
				$subscription->get_total()
			)
		);

		return true;
	}
}
