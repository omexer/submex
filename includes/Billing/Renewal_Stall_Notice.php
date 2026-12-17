<?php

namespace Submex\Billing;

use Submex\Admin\Menu;
use Submex\Admin\Notice_Dismissals;
use Submex\Admin\Notices;
use Submex\Data\Charge_Slot_Repository;
use Submex\Domain\Billing_Schedule;
use Submex\Domain\Subscription;
use Submex\Gateways\Gateway_Model;
use Submex\Gateways\Gateway_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renewals the processor will not bill until the merchant fixes a date: the next payment was set
 * back to the start of an older paid period. Each run only skips, so without this nobody notices.
 */
class Renewal_Stall_Notice {

	public const OPTION = 'submex_renewal_stalled';

	public const NOTICE = 'submex-renewal-stalled';

	private const SHOWN = 5;

	public function __construct(
		private readonly Charge_Slot_Repository $slots,
		private readonly Gateway_Registry $gateways
	) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Note a subscription as stalled. False when it already was, so the caller logs it once.
	 */
	public function flag( int $subscription_id ): bool {
		$ids = $this->flagged();

		if ( in_array( $subscription_id, $ids, true ) ) {
			return false;
		}

		$ids[] = $subscription_id;
		update_option( self::OPTION, $ids, false );

		return true;
	}

	/**
	 * Billing got past the old date, so a later stall is a new one and is logged again.
	 */
	public function clear( int $subscription_id ): void {
		$ids = $this->flagged();

		if ( in_array( $subscription_id, $ids, true ) ) {
			update_option( self::OPTION, array_values( array_diff( $ids, array( $subscription_id ) ) ), false );
		}
	}

	/**
	 * Stalled subscriptions that still are: a date fixed by hand, or a subscription that ended
	 * or was deleted, drops out without waiting for its next run.
	 *
	 * @return int[]
	 */
	public function stalled_ids(): array {
		$ids   = $this->flagged();
		$still = array_values( array_filter( $ids, array( $this, 'is_stalled' ) ) );

		if ( $still !== $ids ) {
			update_option( self::OPTION, $still, false );
		}

		return $still;
	}

	/**
	 * The same test the processor makes before it skips: the due date is the start of a paid
	 * period older than the one the subscription has reached. Not when something else decides its
	 * billing first (a hold, another site, an unsettled charge, the gateway), where changing the
	 * date would not help.
	 */
	public function is_stalled( int $subscription_id ): bool {
		$subscription = wc_get_order( $subscription_id );
		$status       = $subscription instanceof Subscription ? $subscription->get_status_enum() : null;
		$next_payment = $subscription instanceof Subscription ? (string) $subscription->get_next_payment() : '';

		if ( ! $status || ! $status->is_billable() || '' === $next_payment ) {
			return false;
		}

		if ( Billing_Hold::is_held( $subscription )
			|| ! Renewal_Processor::is_billing_site( $subscription )
			|| Gateway_Model::GatewayManaged === $this->gateways->for_subscription( $subscription )->model()
			|| $this->slots->latest_unsettled( $subscription_id ) ) {
			return false;
		}

		$slot = $this->slots->claimed_slot( $subscription_id, $next_payment );

		return $slot
			&& Charge_Slot_Repository::STATE_PAID === $slot->state
			&& (int) $slot->period_index < (int) $subscription->get_period_index();
	}

	public function notice(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Notices::in_context( true ) ) {
			return;
		}

		$ids     = $this->stalled_ids();
		$problem = Notice_Dismissals::problem_key( array_map( 'strval', $ids ) );

		if ( ! Notice_Dismissals::shows_problem( self::NOTICE, $problem ) ) {
			return;
		}

		$links = array();

		foreach ( array_slice( $ids, 0, self::SHOWN ) as $id ) {
			$link  = sprintf(
				'<a href="%s">#%d</a>',
				esc_url( admin_url( 'admin.php?page=' . Menu::LIST_SLUG . '&subscription=' . $id ) ),
				$id
			);
			$until = $this->paid_until( $id );

			$links[] = '' === $until
				? $link
				/* translators: 1: subscription number, 2: date and time */
				: sprintf( esc_html__( '%1$s (paid until %2$s)', 'submex' ), $link, esc_html( $until ) );
		}

		$more = count( $ids ) - count( $links );

		if ( $more > 0 ) {
			/* translators: %d: number of further subscriptions not listed */
			$links[] = esc_html( sprintf( _n( 'and %d more', 'and %d more', $more, 'submex' ), $more ) );
		}

		printf(
			'<div class="%s"><p>%s</p><p>%s</p><p><a class="button" href="%s">%s</a></p></div>',
			esc_attr( Notices::important( 'warning' ) ),
			esc_html(
				sprintf(
					/* translators: %d: number of subscriptions */
					_n(
						'Submex: renewals have stopped for %d subscription. Its next payment date was set back to the start of a period that is already paid, so Submex will not charge it. To resume billing, set the next payment to the date shown, or to the soonest date you can if that has passed. If the subscription was paused, or you agreed a later date, use that date instead. An earlier date can charge the customer for time already paid.',
						'Submex: renewals have stopped for %d subscriptions. Their next payment dates were set back to the start of periods that are already paid, so Submex will not charge them. To resume billing, set each next payment to the date shown, or to the soonest date you can if that has passed. If a subscription was paused, or you agreed a later date, use that date instead. An earlier date can charge the customer for time already paid.',
						count( $ids ),
						'submex'
					),
					count( $ids )
				)
			),
			wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) ),
			esc_url( Notice_Dismissals::problem_url( self::NOTICE, $problem ) ),
			esc_html__( 'Dismiss', 'submex' )
		);
	}

	/**
	 * When the next payment would have been due after the last paid period, in UTC to the minute as
	 * the date editor takes it, or ''. A period paid late runs on from its end to the first date
	 * after that payment, as Renewal_Processor::advance() set it. Never rolled past today: that
	 * would give away a period that only passed because billing had stopped.
	 */
	private function paid_until( int $subscription_id ): string {
		$subscription = wc_get_order( $subscription_id );
		$slot         = $this->slots->last_paid( $subscription_id );

		if ( ! $slot || ! $subscription instanceof Subscription ) {
			return '';
		}

		$until = new \DateTimeImmutable( $slot->covers_to_gmt, new \DateTimeZone( 'UTC' ) );
		$order = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;
		$paid  = $order instanceof \WC_Order ? $order->get_date_paid() : null;

		if ( $paid && 'charge_all' !== get_option( 'submex_catch_up_policy', 'rebase' ) ) {
			$schedule = Billing_Schedule::from_subscription( $subscription );

			for ( $step = 0; $until->getTimestamp() <= $paid->getTimestamp() && $step < 1000; $step++ ) {
				$until = $schedule->next_date_from( $until );
			}
		}

		return $until->format( 'Y-m-d H:i' ) . ' UTC';
	}

	/**
	 * @return int[]
	 */
	private function flagged(): array {
		$ids = get_option( self::OPTION, array() );

		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}
}
