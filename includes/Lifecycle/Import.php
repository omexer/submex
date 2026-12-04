<?php

namespace Submex\Lifecycle;

use Submex\Data\Activity_Repository;
use Submex\Domain\Subscription;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Announces a subscription that was written by an import (Submex Migration or any other
 * importer) rather than bought at checkout.
 *
 * `submex_configure_subscription` assumes a checkout: a product just bought and its order
 * line. An imported subscription has neither, so extensions that keep their own data per
 * subscription (instalments, delivery, licences) attach it on `submex_subscription_imported`
 * instead. The importer calls this once per subscription, after it is saved.
 */
final class Import {

	public const ACTION = 'submex_subscription_imported';

	/**
	 * @param array<string, mixed> $context `source` (e.g. "woocommerce-subscriptions"), `source_id`
	 *                                      (the subscription's id there) and `batch`, plus anything
	 *                                      else the importer wants listeners to see.
	 */
	public static function announce( Subscription $subscription, array $context ): bool {
		if ( ! $subscription->get_id() ) {
			_doing_it_wrong( __METHOD__, 'Save the subscription before announcing it.', esc_html( SUBMEX_VERSION ) );
			return false;
		}

		$context = array(
			'source'    => sanitize_key( (string) ( $context['source'] ?? '' ) ),
			'source_id' => (string) ( $context['source_id'] ?? '' ),
			'batch'     => sanitize_key( (string) ( $context['batch'] ?? '' ) ),
		) + $context;

		$activity = \Submex\Plugin::instance()->get( 'activity' );

		if ( $activity instanceof Activity_Repository ) {
			$activity->log(
				$subscription->get_id(),
				Activity_Repository::TYPE_NOTE,
				'' !== $context['source_id']
					? sprintf( 'Imported from %s (#%s).', '' !== $context['source'] ? $context['source'] : 'another plugin', $context['source_id'] )
					: sprintf( 'Imported from %s.', '' !== $context['source'] ? $context['source'] : 'another plugin' ),
				array_filter( array( 'batch' => $context['batch'] ) )
			);
		}

		/**
		 * Fires once for a subscription written by an import, after it is saved and before
		 * it bills. Usually runs inside `Plugin::quietly()` with a billing hold on, so a
		 * listener should store its own data only: no emails, webhooks or access grants
		 * (those follow at cutover, see `submex_billing_hold_released`).
		 *
		 * @param Subscription         $subscription
		 * @param array<string, mixed> $context      `source`, `source_id`, `batch` (keys always
		 *                                           present, '' when unknown) and the importer's extras.
		 */
		do_action( self::ACTION, $subscription, $context );

		return true;
	}
}
