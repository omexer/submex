<?php

namespace Submex\Billing;

use Submex\Data\Activity_Repository;
use Submex\Domain\Subscription;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps a subscription in its real status while nothing may bill it: no renewal, no early
 * or admin renewal, no sweep, no reminder, and the customer does not see it in My Account.
 *
 * Built for imports (a subscription written before the store switches billing over to
 * Submex), and usable by extensions for anything else that must freeze billing, such as a
 * dispute. The hold is a plain meta value so the overdue sweep can exclude it in SQL.
 *
 * Releasing a hold does not queue the next renewal: the caller decides the date first and
 * then calls `Renewal_Scheduler::schedule_next()`.
 */
final class Billing_Hold {

	public const META = '_submex_billing_hold';

	/** Counts of gateway events ignored while held, by label. Cleared on release. */
	public const META_IGNORED = '_submex_billing_hold_ignored';

	/**
	 * @param Subscription|int $subscription
	 */
	public static function is_held( $subscription ): bool {
		if ( ! $subscription instanceof Subscription ) {
			$subscription = wc_get_order( (int) $subscription );
		}

		return $subscription instanceof Subscription && '' !== (string) $subscription->get_meta( self::META );
	}

	/**
	 * Why the subscription is held, or '' when it is not.
	 */
	public static function reason( Subscription $subscription ): string {
		return (string) $subscription->get_meta( self::META );
	}

	/**
	 * @param string $reason Short machine-readable source of the hold, e.g. "migration". Stored as the meta value.
	 */
	public static function hold( Subscription $subscription, string $reason ): void {
		$reason = sanitize_key( $reason );

		if ( '' === $reason ) {
			$reason = 'hold';
		}

		// Counts left behind by a webhook that raced an earlier release belong to no hold.
		// Only these keys are dropped from the object: the caller may have meta it has not saved yet.
		if ( '' === ( $subscription->get_id() ? self::stored_reason( $subscription->get_id() ) : '' ) ) {
			if ( $subscription->get_id() ) {
				self::delete_rows( $subscription->get_id(), self::META_IGNORED );
			}
			$subscription->delete_meta_data( self::META_IGNORED );
		}

		$subscription->update_meta_data( self::META, $reason );
		$subscription->save();

		// An object loaded before another process released the hold still carries that row's id,
		// and its save then updates nothing. The database has to hold the hold.
		if ( '' === self::stored_reason( $subscription->get_id() ) ) {
			self::insert_rows( $subscription->get_id(), self::META, $reason );
		}

		// A renewal or reminder already queued would otherwise still run once.
		$scheduler = \Submex\Plugin::instance()->get( 'scheduler' );

		if ( $scheduler instanceof Renewal_Scheduler ) {
			$scheduler->unschedule( $subscription->get_id() );
		}

		self::log( $subscription->get_id(), sprintf( 'Billing put on hold (%s).', $reason ) );

		// Its reconciliation waits for the release, which can outlive the gateway's idempotency window.
		$slots = \Submex\Plugin::instance()->get( 'charge_slots' );
		$open  = $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->latest_unsettled( $subscription->get_id() ) : null;

		if ( $open ) {
			self::log( $subscription->get_id(), sprintf( 'Warning: held with an unsettled renewal (period %d, %s). It is reconciled only after the hold is released.', (int) $open->period_index, (string) $open->state ) );
		}

		/**
		 * Fires after billing is put on hold for a subscription.
		 *
		 * @param Subscription $subscription
		 * @param string       $reason
		 */
		do_action( 'submex_billing_hold_placed', $subscription, $reason );
	}

	/**
	 * Lift the hold. Returns false when there was none. The hold row is deleted in one
	 * statement and only the process that deleted it goes on, so two releases running at
	 * once (a cutover batch and an admin click) fire the action once between them.
	 */
	public static function release( Subscription $subscription ): bool {
		$id     = $subscription->get_id();
		$reason = $id ? self::stored_reason( $id ) : '';

		// The database decides; the object only drops these keys so it agrees, keeping any
		// meta the caller has not saved yet.
		if ( '' === $reason || 0 === self::delete_rows( $id, self::META ) ) {
			$subscription->delete_meta_data( self::META );
			return false;
		}

		// Counted after the claim: note_ignored() adds nothing once the hold row is gone.
		$ignored = self::ignored_counts( $id );
		self::delete_rows( $id, self::META_IGNORED );
		$subscription->delete_meta_data( self::META );
		$subscription->delete_meta_data( self::META_IGNORED );

		self::log( $id, sprintf( 'Billing hold released (%s).', $reason ) );

		foreach ( $ignored as $label => $count ) {
			self::log( $id, sprintf( '%d %s %s ignored during the hold. Their event ids are in the activity log; resend them from the provider if they still matter.', $count, $label, 1 === $count ? 'event was' : 'events were' ) );
		}

		/**
		 * Fires after a billing hold is lifted, before anything is scheduled. Listeners that
		 * grant access (roles, memberships, licences) can use it to catch up on a
		 * subscription that was written while held.
		 *
		 * @param Subscription $subscription
		 * @param string       $reason The reason the hold was placed with.
		 */
		do_action( 'submex_billing_hold_released', $subscription, $reason );

		return true;
	}

	/**
	 * Count a gateway event that was dropped because the subscription is held, so the
	 * release can say how many there were. One row per event, inserted directly: a webhook
	 * worker must not save its copy of the subscription over a concurrent change.
	 *
	 * @param string $label What was ignored, e.g. "PayPal webhook".
	 */
	public static function note_ignored( Subscription $subscription, string $label ): void {
		$id = $subscription->get_id();

		if ( '' === self::stored_reason( $id ) ) {
			return;
		}

		self::insert_rows( $id, self::META_IGNORED, $label );
	}

	/**
	 * Ignored events per label for a subscription, read from the database.
	 *
	 * @return array<string, int>
	 */
	public static function ignored_counts( int $subscription_id ): array {
		global $wpdb;

		$table  = array_key_first( self::tables() );
		$column = self::tables()[ $table ];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see rows other processes just wrote.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT meta_value AS label, COUNT(*) AS n FROM %i WHERE %i = %d AND meta_key = %s GROUP BY meta_value', $table, $column, $subscription_id, self::META_IGNORED ) );
		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (string) $row->label ] = (int) $row->n;
		}

		return $counts;
	}

	private static function stored_reason( int $subscription_id ): string {
		global $wpdb;

		$table  = array_key_first( self::tables() );
		$column = self::tables()[ $table ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a cached copy is what lets two releases both see the hold.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM %i WHERE %i = %d AND meta_key = %s AND meta_value <> '' LIMIT 1", $table, $column, $subscription_id, self::META ) );
	}

	private static function insert_rows( int $subscription_id, string $key, string $value ): void {
		global $wpdb;

		foreach ( self::tables() as $table => $column ) {
			// An INSERT cannot lose a concurrent count the way a read-modify-write of one meta value can.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery -- one row write by subscription id, not a meta search.
			$wpdb->insert(
				$table,
				array(
					$column      => $subscription_id,
					'meta_key'   => $key,
					'meta_value' => $value,
				)
			);
			// phpcs:enable
		}

		self::forget( $subscription_id );
	}

	/**
	 * Rows deleted from the authoritative meta table.
	 */
	private static function delete_rows( int $subscription_id, string $key ): int {
		global $wpdb;

		$deleted = 0;
		$first   = true;

		foreach ( self::tables() as $table => $column ) {
			// The affected-row count is the claim; the meta API does not return it.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery -- one subscription's rows by id; caches are cleared in forget().
			$rows = (int) $wpdb->delete(
				$table,
				array(
					$column    => $subscription_id,
					'meta_key' => $key,
				)
			);
			// phpcs:enable

			if ( $first ) {
				$deleted = $rows;
				$first   = false;
			}
		}

		self::forget( $subscription_id );

		return $deleted;
	}

	/**
	 * Meta tables to write, authoritative first, with their id column. Under HPOS with
	 * compatibility sync on, the posts copy is kept in step too.
	 *
	 * @return array<string, string>
	 */
	private static function tables(): array {
		global $wpdb;

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		$orders = array( $wpdb->prefix . 'wc_orders_meta' => 'order_id' );
		$posts  = array( $wpdb->postmeta => 'post_id' );
		$tables = $hpos ? $orders : $posts;

		// With compatibility sync on, WooCommerce keeps the other side in step on save(); a direct
		// write must do the same, or a later storage switch would bring back a released hold.
		// The option is what WooCommerce's internal DataSynchronizer::data_sync_is_enabled() reads.
		if ( 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
			$tables += $hpos ? $posts : $orders;
		}

		return $tables;
	}

	private static function forget( int $subscription_id ): void {
		wp_cache_delete( $subscription_id, 'post_meta' );
		// WC_Data::read_meta_data() caches meta under this group on both storages.
		\WC_Cache_Helper::invalidate_cache_group( 'object_' . $subscription_id );
		wp_cache_delete( $subscription_id, 'orders' );

		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $subscription_id );
		}
	}

	private static function log( int $subscription_id, string $message ): void {
		$activity = \Submex\Plugin::instance()->get( 'activity' );

		if ( $activity instanceof Activity_Repository ) {
			$activity->log( $subscription_id, Activity_Repository::TYPE_SCHEDULE_CHANGE, $message );
		}
	}
}
