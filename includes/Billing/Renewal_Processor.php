<?php

namespace Submex\Billing;

use Submex\Data\Activity_Repository;
use Submex\Data\Charge_Slot_Repository;
use Submex\Domain\Billing_Schedule;
use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Gateways\Charge_Result;
use Submex\Gateways\Gateway_Model;
use Submex\Gateways\Gateway_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The renewal pipeline. Everything else in Submex is UI around this.
 *
 * Developer Guide 7. The ordering is not stylistic: nothing contacts a gateway before
 * the charge slot is claimed, and the lock is always released in a finally.
 */
class Renewal_Processor {

	public const ACTION_SETTLE = 'submex_settle_paid_renewal';

	public const ACTION_RESOLVE = 'submex_resolve_pending_renewal';

	public const ACTION_LAPSE = 'submex_customer_action_lapsed';

	private const META_PAID_WHILE_PENDING = '_submex_paid_while_pending';

	/** On a renewal order: the key a person marked not paid, so the next run asks the gateway once before re-sending it. */
	private const META_RELEASED_KEY = '_submex_released_key';

	/** On a renewal order: the key whose wait for a pay-page payment is already logged, since the sweep asks again every hour. */
	private const META_CLEARING_KEY = '_submex_clearing_key';

	/** On a renewal order: the key whose likely second payment the merchant has been told about. */
	private const META_SECOND_PAYMENT_KEY = '_submex_second_payment_key';

	/** On a renewal order: the payment reference it already carried when its customer was asked to confirm. */
	private const META_ACTION_REFERENCE = '_submex_action_reference';

	/** On a renewal order: the idempotency key of the charge the customer was asked to confirm, so it took nothing. */
	public const META_ACTION_KEY = '_submex_action_key';

	/** How many times a released charge's lookup may fail to answer before it is sent anyway. */
	private const RELEASED_LOOKUPS = 3;

	public function __construct(
		private readonly Charge_Slot_Repository $slots,
		private readonly Activity_Repository $activity,
		private readonly Gateway_Registry $gateways,
		private readonly Renewal_Order_Factory $orders,
		private readonly Renewal_Scheduler $scheduler,
		private readonly Lock $lock,
		private readonly Renewal_Stall_Notice $stalls
	) {}

	public function register(): void {
		add_action( Renewal_Scheduler::ACTION_RENEWAL, array( $this, 'process' ), 10, 1 );

		// BACS and cheque are marked paid by hand, which changes the status but never calls payment_complete().
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', self::ACTION_SETTLE ) as $hook ) {
			add_action( $hook, array( $this, 'settle_paid_order' ), 10, 1 );
		}

		add_action( self::ACTION_RESOLVE, array( $this, 'resolve_queued' ), 10, 5 );
		add_action( self::ACTION_LAPSE, array( $this, 'lapse_customer_action' ), 10, 1 );
	}

	/**
	 * @param int $subscription_id
	 */
	/**
	 * @param int|string $subscription_id
	 * @param bool       $even_if_not_due Charge a period that is not due yet — paying early.
	 */
	public function process( $subscription_id, bool $even_if_not_due = false ): void {
		$subscription_id = (int) $subscription_id;

		if ( ! $this->lock->acquire( $subscription_id ) ) {
			return;
		}

		try {
			$this->run( $subscription_id, $even_if_not_due );
		} catch ( \Throwable $e ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Renewal aborted: ' . $e->getMessage() );
		} finally {
			// A lock left set silently stops this subscription billing forever.
			$this->lock->release( $subscription_id );
		}
	}

	private function run( int $subscription_id, bool $even_if_not_due = false ): void {
		$subscription = wc_get_order( $subscription_id );

		if ( ! $subscription instanceof Subscription ) {
			return;
		}

		// Before anything else: a held subscription must neither be charged, nor resumed, nor ended.
		if ( Billing_Hold::is_held( $subscription ) ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Renewal skipped: billing is on hold.' );
			return;
		}

		$status = $subscription->get_status_enum();

		if ( Subscription_Status::PendingCancel === $status ) {
			$this->end_cancelled_period( $subscription );
			return;
		}

		if ( ! $status || ! $status->is_billable() ) {
			return;
		}

		/**
		 * Lets an extension end a subscription instead of renewing it — an instalment plan
		 * finishing, a fixed-term ending. Returning a reason string stops billing.
		 *
		 * @param string|false $reason
		 * @param Subscription $subscription
		 */
		$stop = apply_filters( 'submex_stop_billing', $this->end_date_reached( $subscription ), $subscription );

		if ( is_string( $stop ) && '' !== $stop ) {
			$due = $this->as_date( $subscription->get_next_payment() );

			// Asked for ahead of time, finishing now would take away a period already paid for.
			if ( $even_if_not_due && $due && $due > new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
				return;
			}

			$this->finish( $subscription, $stop );
			return;
		}

		// Staging clones must never charge a real customer.
		if ( ! self::is_billing_site( $subscription ) ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Renewal halted: this site is not the one the subscription was created on.' );
			return;
		}

		$schedule = Billing_Schedule::from_subscription( $subscription );
		$gateway  = $this->gateways->for_subscription( $subscription );

		// 2a. Resume anything left unsettled before considering a new period. A slot stuck
		// in `charging` is an UNKNOWN outcome, not a failure, and must be reconciled with
		// the gateway before we ever charge again.
		$open = $this->slots->latest_unsettled( $subscription_id );
		if ( $open ) {
			$this->resume( $subscription, $gateway, $open );
			return;
		}

		// 2b. Only bill a period that is actually due, unless somebody asked for it now.
		// Paying early still covers the period that was coming, so the date does not shift.
		$due_at = $this->as_date( $subscription->get_next_payment() );
		if ( ! $even_if_not_due && $due_at && $due_at > new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
			return;
		}

		$covers_from = $due_at ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$covers_to   = $this->covers_to( $schedule, $covers_from );

		// This due date is already claimed: another run billed it after this one loaded the
		// subscription, or it was paid and the schedule never moved on. Stop before leaving a
		// slot or order behind; charge() re-checks after the claim, which is the check a racing
		// worker cannot slip past.
		$claimed = $this->slots->claimed_slot( $subscription_id, $covers_from->format( 'Y-m-d H:i:s' ) );
		if ( $claimed ) {
			if ( Charge_Slot_Repository::STATE_PAID !== $claimed->state ) {
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Renewal skipped: the period starting %s is already claimed by another run.', $covers_from->format( 'Y-m-d H:i:s' ) ) );
				return;
			}

			// An older paid period than the one the subscription has reached: a date set back by
			// hand. Moving on from it would set the period count back, and instalment and cap
			// rules count payments from it, so leave it for the merchant to correct.
			if ( (int) $claimed->period_index < (int) $subscription->get_period_index() ) {
				// Every run lands here until the date is fixed: tell the merchant once, by notice.
				// Somebody who asked for the renewal now still gets an answer in the history.
				if ( ! $this->stalls->flag( $subscription_id ) && ! $even_if_not_due ) {
					return;
				}

				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Renewal skipped: the next payment date is the start of period %d, which is paid but not the latest (%d). Set the next payment date to the end of the latest paid period.', $claimed->period_index, $subscription->get_period_index() ) );
				return;
			}

			// Paid, so move on from it exactly as the charge would have. The same values whoever
			// does it, so a racing worker that already advanced is not undone.
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Period %d starting %s is already paid; moving the next payment on instead of charging it again.', $claimed->period_index, $claimed->covers_from_gmt ) );
			$this->advance( $subscription, $claimed );
			return;
		}

		$this->stalls->clear( $subscription_id );

		// 2c. Claim the slot. Losing this insert means another worker already has it.
		$slot = $this->slots->claim_next( $subscription_id, $covers_from, $covers_from, $covers_to );
		if ( ! $slot ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Renewal skipped: this billing period was already claimed.' );
			return;
		}

		$order = $this->orders->create( $subscription, $slot );
		$this->slots->attach_order( (int) $slot->id, $order->get_id() );

		$this->charge( $subscription, $gateway, $order, $slot );
	}

	/**
	 * Settle a slot left behind by an unknown outcome or a decline.
	 */
	private function resume( Subscription $subscription, $gateway, object $slot ): void {
		$subscription_id = $subscription->get_id();
		$order           = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

		if ( ! $order ) {
			$order = $this->orders->create( $subscription, $slot );
			$this->slots->attach_order( (int) $slot->id, $order->get_id() );
		}

		// Paid through its payment link while this waited; charging it too bills the period twice.
		if ( $order->is_paid() ) {
			$this->settle( $subscription, $order, $slot );
			return;
		}

		// Submitted and awaiting the gateway's answer; charging again would collect it twice.
		if ( Charge_Slot_Repository::STATE_PENDING === $slot->state ) {
			return;
		}

		// A payment started on its pay page (a bank transfer, a Direct Debit) is still clearing; a retry must not leave it active and unpaid.
		if ( Charge_Slot_Repository::STATE_FAILED === $slot->state && $order->has_status( 'on-hold' ) ) {
			$this->hold( $subscription, __( 'Waiting for the payment made on the renewal\'s pay page to clear.', 'submex' ) );
			return;
		}

		// Claimed but never sent, and the customer has started paying its order meanwhile.
		if ( Charge_Slot_Repository::STATE_CLAIMED === $slot->state && $this->is_clearing( $order ) ) {
			$this->wait_for_clearing( $subscription, $order, $slot );
			return;
		}

		if ( Charge_Slot_Repository::STATE_CHARGING === $slot->state ) {
			$verdict = $gateway->reconcile( $subscription, $this->slots->idempotency_key( $slot ) );

			// The customer may have come back from the pay page while the gateway was being asked.
			$reread = wc_get_order( $order->get_id() );
			$order  = $reread instanceof \WC_Order ? $reread : $order;

			if ( $order->is_paid() ) {
				$this->settle( $subscription, $order, $slot );
				return;
			}

			// Only money the gateway did take is acted on while the pay-page payment clears. A refusal or
			// "no record" would fail the order being paid or send the charge again, and recording a pending
			// charge would replace the reference the pay-page payment's own webhook is matched by.
			if ( $this->is_clearing( $order ) ) {
				if ( $verdict && ( $verdict->is_success() || $verdict->is_pending() ) ) {
					$this->warn_of_second_payment( $subscription, $order, $slot, $verdict );
				}

				if ( ! $verdict || ! $verdict->is_success() ) {
					$this->wait_for_clearing( $subscription, $order, $slot );
					return;
				}
			}

			// Sent before send times were recorded, or cut off between start_charging and the send:
			// the gateway may simply not show it, or no longer keep its key, so neither "no record"
			// nor "safe to re-send" proves anything.
			if ( ( ! $verdict || $verdict->is_resend_safe() ) && ! Charge_Slot_Repository::was_sent( $slot ) ) {
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Outcome of period %d unknown and it has no recorded send time, so it may still have landed. Check the gateway, then settle it under Submex → Settings → Renewals needing attention.', $slot->period_index ) );
				$this->scheduler->schedule_retry( $subscription_id, (int) $slot->period_index );
				return;
			}

			// The gateway keeps this key's answer, so asking again is the lookup; but only the live
			// slot may be sent, since a re-send that never reached it before would charge now.
			if ( $verdict && $verdict->is_resend_safe() && ! $this->slots->superseded( $slot ) ) {
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Outcome of period %d unknown; re-sending it under the same idempotency key, which the gateway answers with the original charge.', $slot->period_index ) );
				$this->charge( $subscription, $gateway, $order, $slot );
				return;
			}

			if ( $verdict ) {
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Reconciled unknown charge: ' . $verdict->describe() );
				$this->apply( $subscription, $order, $slot, $verdict );
				return;
			}

			// No record, so it never landed; but a duplicate of a period already paid is not
			// sent again (only the stale-read race could have left one charging).
			if ( $this->slots->superseded( $slot ) ) {
				$this->refuse_superseded( $subscription, $order, $slot, Charge_Slot_Repository::STATE_CHARGING );
				return;
			}

			// No record at the gateway, so the charge never landed. Same slot, same key.
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Gateway has no record of period %d; retrying the same slot.', $slot->period_index ) );
		}

		if ( Charge_Slot_Repository::STATE_FAILED === $slot->state ) {
			if ( $this->slots->superseded( $slot ) ) {
				$this->refuse_superseded( $subscription, $order, $slot );
				return;
			}

			// Released by a person as "not paid": ask the gateway before sending, since the provider may no
			// longer keep the key that would stop a second charge. A lookup that cannot answer is asked
			// again a few times; after that the person's word stands.
			$released = (string) $order->get_meta( self::META_RELEASED_KEY );
			$key      = $this->slots->idempotency_key( $slot );

			if ( str_starts_with( $released, $key . '|' ) ) {
				$asked   = (int) substr( $released, strlen( $key ) + 1 ) + 1;
				$verdict = $gateway->reconcile( $subscription, $key );

				if ( $verdict && $verdict->is_transient() && $asked < self::RELEASED_LOOKUPS ) {
					$order->update_meta_data( self::META_RELEASED_KEY, $key . '|' . $asked );
					$order->save_meta_data();
					$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Charge for period %d was marked not paid, but the gateway could not be asked (%s); asking again before sending it.', $slot->period_index, $verdict->describe() ) );
					$this->scheduler->schedule_retry( $subscription_id, (int) $slot->period_index );
					return;
				}

				$order->delete_meta_data( self::META_RELEASED_KEY );
				$order->save_meta_data();

				if ( $verdict && ! $verdict->is_transient() ) {
					$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Charge marked not paid was found at the gateway: ' . $verdict->describe() );
					$this->apply( $subscription, $order, $slot, $verdict );
					return;
				}
			}

			$slot = $this->slots->begin_retry( $subscription_id, (int) $slot->period_index );

			// No longer failed since it was read, so something else has settled it.
			if ( ! $slot ) {
				return;
			}
		}

		$this->charge( $subscription, $gateway, $order, $slot );
	}

	/**
	 * Whether a payment the customer made on the renewal's pay page (a Direct Debit, a bank transfer) is still clearing.
	 *
	 * An order on hold with a confirmation link is only waiting for its customer, unless it has
	 * gained a payment reference since the link was made: not every gateway removes the link.
	 */
	private function is_clearing( \WC_Order $order ): bool {
		if ( ! $order->has_status( 'on-hold' ) ) {
			return false;
		}

		$reference = (string) $order->get_transaction_id();

		return '' === (string) $order->get_meta( '_submex_action_url' )
			|| ( '' !== $reference && $reference !== (string) $order->get_meta( self::META_ACTION_REFERENCE ) );
	}

	/**
	 * Leave the slot, the order and the subscription as they are until the pay-page payment settles.
	 *
	 * Paid, the order settles the slot (settle_paid_order); failed, it is no longer on hold, so the
	 * hourly sweep's next run takes the slot up again. No retry is queued: a Direct Debit takes days,
	 * and would use up the few retries an unknown outcome gets.
	 */
	private function wait_for_clearing( Subscription $subscription, \WC_Order $order, object $slot ): void {
		$key = $this->slots->idempotency_key( $slot );

		if ( $key === (string) $order->get_meta( self::META_CLEARING_KEY ) ) {
			return;
		}

		$order->update_meta_data( self::META_CLEARING_KEY, $key );
		$order->save_meta_data();

		$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Period %d was not charged: the payment made on the pay page of renewal order #%s is still clearing. If that payment failed, set the order to Failed and the next run charges the renewal.', $slot->period_index, $order->get_order_number() ) );
	}

	/**
	 * The charge thought lost was taken after all, while the customer also paid the same renewal on its pay page.
	 */
	private function warn_of_second_payment( Subscription $subscription, \WC_Order $order, object $slot, Charge_Result $verdict ): void {
		$paid_by = (string) $order->get_transaction_id();
		$key     = $this->slots->idempotency_key( $slot );

		// The same payment found by both routes, or already reported.
		if ( ( '' !== $paid_by && $paid_by === (string) $verdict->reference ) || $key === (string) $order->get_meta( self::META_SECOND_PAYMENT_KEY ) ) {
			return;
		}

		$order->update_meta_data( self::META_SECOND_PAYMENT_KEY, $key );
		$order->save_meta_data();

		$message = sprintf(
			/* translators: 1: payment reference of the automatic charge, 2: payment reference of the customer's own payment, or "unknown" */
			__( 'The automatic charge for this renewal (%1$s) reached the payment provider after all, and the customer also paid on the renewal\'s pay page (payment %2$s), so they may pay twice. Check both at the payment provider, then cancel or refund one.', 'submex' ),
			(string) $verdict->reference,
			'' !== $paid_by ? $paid_by : __( 'unknown', 'submex' )
		);

		$order->add_order_note( $message );
		$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, $message, array( 'period_index' => (int) $slot->period_index ) );
	}

	/**
	 * A person settles a charge of unknown outcome after checking the gateway.
	 *
	 * Paid: recorded exactly as if the gateway had said so, without contacting it. Not paid:
	 * the attempt is released under the same idempotency key and a run is queued, which
	 * retries the live slot and refuses a superseded one as usual. An order on hold for a
	 * pay-page payment fails; if the customer had been asked to confirm, that counts as a decline.
	 *
	 * @return bool False when the slot is no longer charging (settled meanwhile) or a run holds the lock.
	 */
	public function resolve_unknown( int $subscription_id, int $period_index, bool $paid ): bool {
		if ( ! $this->lock->acquire( $subscription_id ) ) {
			return false;
		}

		try {
			$subscription = wc_get_order( $subscription_id );
			$slot         = $this->slots->find( $subscription_id, $period_index );

			// Waiting for the customer to confirm is not an unknown outcome; it lapses into a decline on its own.
			if ( ! $subscription instanceof Subscription || ! $slot || Charge_Slot_Repository::STATE_CHARGING !== $slot->state || ! Unresolved_Charges::is_unknown( $slot ) ) {
				return false;
			}

			$user  = wp_get_current_user();
			$who   = $user->exists() ? $user->user_login : 'unknown user';
			$order = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

			if ( ! $paid ) {
				// Paid, with its settlement waiting for the lock: failing it would charge the renewal again.
				if ( $order instanceof \WC_Order && $order->is_paid() ) {
					$this->settle( $subscription, $order, $slot );
					return false;
				}

				$status = $subscription->get_status_enum();

				// Not renewing any more: there is nothing to send again, and its order must not stay payable.
				if ( ! $status || ! ( Subscription_Status::OnHold === $status || $status->is_billable() ) ) {
					$this->slots->mark_abandoned( (int) $slot->id );

					if ( $order instanceof \WC_Order && ! $order->is_paid() ) {
						$order->update_status( 'cancelled', __( 'Marked not paid, and the subscription is not renewing.', 'submex' ) );
					}

					$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Charge for period %d marked not paid by %s; the subscription is not renewing, so it is abandoned.', $slot->period_index, $who ) );
					return true;
				}

				if ( ! $order instanceof \WC_Order ) {
					$order = $this->orders->create( $subscription, $slot );
					$this->slots->attach_order( (int) $slot->id, $order->get_id() );
				}

				// Already declined: released before and listed again, or failed and set charging again by an extension
				// (a later attempt with no send time).
				$declined = str_starts_with( (string) $order->get_meta( self::META_RELEASED_KEY ), $this->slots->idempotency_key( $slot ) . '|' )
					|| ( (int) $slot->attempt_group > 0 && ! Charge_Slot_Repository::was_sent( $slot ) );

				// Held since its customer was asked to confirm, so no run takes it up: only a decline starts the retries.
				$decline = Subscription_Status::OnHold === $status && $order->meta_exists( self::META_ACTION_REFERENCE ) && ! $declined;

				// As when a confirmation lapses: nothing may be declined, or the customer emailed, meanwhile.
				if ( $decline && Billing_Hold::is_held( $subscription_id ) ) {
					return false;
				}

				if ( ! $this->slots->release_charging( (int) $slot->id ) ) {
					return false;
				}

				// Read again: a payment that has just landed must not be overwritten.
				$reread = wc_get_order( $order->get_id() );
				$order  = $reread instanceof \WC_Order ? $reread : $order;

				if ( $order->is_paid() ) {
					$this->settle( $subscription, $order, $slot );
					return false;
				}

				$order->update_meta_data( self::META_RELEASED_KEY, $this->slots->idempotency_key( $slot ) . '|0' );
				$order->save_meta_data();

				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Charge for period %d marked not paid by %s; the next run asks the gateway once more, then sends it again under the same idempotency key.', $slot->period_index, $who ) );
				$this->scheduler->forget_unknown_retries( $subscription );

				if ( $decline ) {
					$this->decline( $subscription, $order, Charge_Result::soft_decline( 'not_paid', 'The store found no payment for this renewal at the payment provider.' ) );
					return true;
				}

				// A run passes over a failed slot whose order is on hold for a pay-page payment.
				if ( $order->has_status( 'on-hold' ) ) {
					$order->update_status( 'failed', __( 'Marked not paid: no payment for this renewal was found at the payment provider.', 'submex' ) );
				}

				// Paying early is the customer's choice; charging them waits for the due date.
				if ( $this->is_early( $subscription ) ) {
					$this->scheduler->schedule_next( $subscription );
				} else {
					$this->scheduler->schedule_at( $subscription_id, time() );
				}

				return true;
			}

			if ( ! $order instanceof \WC_Order ) {
				$order = $this->orders->create( $subscription, $slot );
				$this->slots->attach_order( (int) $slot->id, $order->get_id() );
			}

			$superseded = $this->slots->superseded( $slot );

			// Paid first, so the payment_complete hooks find nothing left to settle.
			if ( ! $this->slots->settle_unpaid( (int) $slot->id, $order->get_id() ) ) {
				return false;
			}

			$order->add_order_note( sprintf( /* translators: %s: user login */ __( 'Marked paid by %s: the renewal charge of unknown outcome was found at the payment provider.', 'submex' ), $who ) );

			if ( ! $order->is_paid() ) {
				$order->payment_complete();
			}

			$this->scheduler->forget_unknown_retries( $subscription );

			// A duplicate of a period already paid: the schedule stays, and the customer likely paid twice.
			if ( $superseded ) {
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Charge for period %d marked paid by %s, but that period starts on the same date as one already paid: the customer was likely charged twice. Check the payment provider and refund one.', $slot->period_index, $who ) );
				return true;
			}

			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Charge for period %d marked paid by %s after checking the gateway.', $slot->period_index, $who ) );

			// As a payment taken outside the run: credit() moves the subscription on only as far as its status allows.
			$this->credit( $subscription_id, $order, $slot );

			return true;
		} finally {
			$this->lock->release( $subscription_id );
		}
	}

	/**
	 * A renewal paid outside the renewal run: through its payment link, or marked paid by the store.
	 *
	 * @param int|string $order_id
	 */
	public function settle_paid_order( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		$slot  = $order instanceof \WC_Order && $order->is_paid() ? $this->unpaid_slot( $order ) : null;

		if ( ! $slot ) {
			return;
		}

		$subscription_id = (int) $slot->subscription_id;

		if ( ! $this->lock->acquire( $subscription_id ) ) {
			// A renewal run holds it; settling alongside could let that run bill the next period early.
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::ACTION_SETTLE, array( 'order_id' => $order->get_id() ), Renewal_Scheduler::GROUP );
			}
			return;
		}

		try {
			$subscription = wc_get_order( $subscription_id );

			if ( $subscription instanceof Subscription ) {
				$this->settle( $subscription, $order, $slot );
			}
		} finally {
			$this->lock->release( $subscription_id );
		}
	}

	/**
	 * The charge slot this renewal order was raised for, while it is still unpaid.
	 */
	private function unpaid_slot( \WC_Order $order ): ?object {
		$slot = $this->slot_for( $order );

		return ! $slot || in_array( $slot->state, array( Charge_Slot_Repository::STATE_PAID, Charge_Slot_Repository::STATE_ABANDONED ), true ) ? null : $slot;
	}

	private function slot_for( \WC_Order $order ): ?object {
		$slot_id = (int) $order->get_meta( '_submex_charge_slot_id' );

		if ( 'submex_renewal' !== $order->get_created_via() || ! $slot_id ) {
			return null;
		}

		$slot = $this->slots->find( (int) $order->get_meta( '_submex_subscription_id' ), (int) $order->get_meta( '_submex_period_index' ) );

		return $slot && (int) $slot->id === $slot_id ? $slot : null;
	}

	/**
	 * Settle a renewal the gateway accepted as pending, with its final answer (a webhook, days later).
	 *
	 * @return bool Whether this call settled it. False when it was not pending, the answer is not final, or it was queued behind a running renewal.
	 */
	public function resolve_pending( \WC_Order $order, Charge_Result $result ): bool {
		$slot = $this->slot_for( $order );

		if ( ! $slot || ! ( $result->is_success() || $result->is_definitive_decline() ) ) {
			return false;
		}

		$late = Charge_Slot_Repository::STATE_PAID === $slot->state && $result->is_definitive_decline();

		if ( ! $late && Charge_Slot_Repository::STATE_PENDING !== $slot->state ) {
			return false;
		}

		$subscription_id = (int) $slot->subscription_id;

		if ( ! $this->lock->acquire( $subscription_id ) ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action(
					time() + MINUTE_IN_SECONDS,
					self::ACTION_RESOLVE,
					array(
						'order_id'  => $order->get_id(),
						'outcome'   => $result->outcome->value,
						'reference' => (string) $result->reference,
						'code'      => (string) $result->code,
						'message'   => (string) $result->message,
					),
					Renewal_Scheduler::GROUP
				);
			}
			return false;
		}

		try {
			if ( $late ) {
				$this->report_late_failure( $order->get_id(), $slot, $result );
				return false;
			}

			$subscription = wc_get_order( $subscription_id );

			if ( ! $subscription instanceof Subscription ) {
				return false;
			}

			return $result->is_success() ? $this->confirm( $subscription, $order, $slot, $result ) : $this->reject( $subscription, $order, $slot, $result );
		} finally {
			$this->lock->release( $subscription_id );
		}
	}

	/**
	 * @param int|string $order_id
	 * @param string     $outcome
	 * @param string     $reference
	 * @param string     $code
	 * @param string     $message
	 */
	public function resolve_queued( $order_id, $outcome, $reference = '', $code = '', $message = '' ): void {
		$order  = wc_get_order( (int) $order_id );
		$result = match ( (string) $outcome ) {
			'success'      => Charge_Result::success( (string) $reference ),
			'soft_decline' => Charge_Result::soft_decline( (string) $code, (string) $message ),
			'hard_decline' => Charge_Result::hard_decline( (string) $code, (string) $message ),
			default        => null,
		};

		if ( $order instanceof \WC_Order && $result ) {
			$this->resolve_pending( $order, $result );
		}
	}

	private function confirm( Subscription $subscription, \WC_Order $order, object $slot, Charge_Result $result ): bool {
		if ( ! $this->slots->leave_pending( (int) $slot->id, Charge_Slot_Repository::STATE_PAID ) ) {
			return false;
		}

		$this->log_resolved( $subscription, $slot, $result );

		// The slot is already paid, so the payment_complete hooks find nothing left to settle.
		$order->payment_complete( (string) $result->reference );

		// A run queued while this waited would otherwise stop the next renewal being queued at its date.
		$this->scheduler->unschedule( $subscription->get_id() );

		$this->credit( $subscription->get_id(), $order, $slot );

		return true;
	}

	private function reject( Subscription $subscription, \WC_Order $order, object $slot, Charge_Result $result ): bool {
		if ( ! $this->slots->leave_pending( (int) $slot->id, Charge_Slot_Repository::STATE_FAILED ) ) {
			return false;
		}

		$this->log_resolved( $subscription, $slot, $result );

		$status = $subscription->get_status_enum();

		if ( $status && ( Subscription_Status::OnHold === $status || $status->is_billable() ) ) {
			$this->decline( $subscription, $order, $result );
			return true;
		}

		$order->update_status( 'failed', $result->describe() );

		// Ending anyway: the period-end run closes it rather than chasing the payment.
		if ( Subscription_Status::PendingCancel === $status ) {
			$this->scheduler->schedule_at( $subscription->get_id(), time() );
		}

		return true;
	}

	/**
	 * The provider failed a renewal the store had already marked paid; only the merchant can decide whether to chase it.
	 */
	private function report_late_failure( int $order_id, object $slot, Charge_Result $result ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::META_PAID_WHILE_PENDING ) ) {
			return;
		}

		$order->update_meta_data( self::META_PAID_WHILE_PENDING, 'failed' );
		$order->save_meta_data();

		$reason  = '' !== (string) $result->message ? (string) $result->message : (string) $result->code;
		$message = sprintf(
			/* translators: %s: renewal order number */
			__( 'The payment provider reported that the payment for renewal order #%s failed after the order was marked paid. Nothing was changed automatically: collect the payment from the customer, or cancel the subscription.', 'submex' ),
			$order->get_order_number()
		);

		if ( '' !== $reason ) {
			/* translators: %s: the reason the payment provider gave */
			$message .= ' ' . sprintf( __( 'Reason given: %s', 'submex' ), $reason );
		}

		$order->add_order_note( $message );

		$this->activity->log(
			(int) $slot->subscription_id,
			Activity_Repository::TYPE_CHARGE_ATTEMPT,
			$message,
			array(
				'reference'    => $result->reference,
				'code'         => $result->code,
				'period_index' => (int) $slot->period_index,
			)
		);
	}

	private function log_resolved( Subscription $subscription, object $slot, Charge_Result $result ): void {
		$this->activity->log(
			$subscription->get_id(),
			Activity_Repository::TYPE_CHARGE_ATTEMPT,
			sprintf( 'Pending charge for period %d settled: %s', $slot->period_index, $result->describe() ),
			array(
				'reference'    => $result->reference,
				'code'         => $result->code,
				'period_index' => (int) $slot->period_index,
			)
		);
	}

	private function settle( Subscription $subscription, \WC_Order $order, object $slot ): void {
		if ( ! $this->slots->settle_unpaid( (int) $slot->id, $order->get_id() ) ) {
			return;
		}

		// The provider may still fail it, and resolve_pending must then tell the merchant rather than ignore it.
		if ( Charge_Slot_Repository::STATE_PENDING === $slot->state ) {
			$order->update_meta_data( self::META_PAID_WHILE_PENDING, 'yes' );
			$order->save_meta_data();
		}

		$this->activity->log(
			$subscription->get_id(),
			Activity_Repository::TYPE_CHARGE_ATTEMPT,
			sprintf( 'Renewal order #%s for period %d was paid outside the renewal run.', $order->get_order_number(), $slot->period_index ),
			array(
				'reference'    => $order->get_transaction_id(),
				'period_index' => (int) $slot->period_index,
			)
		);

		$this->adopt_payment_method( $subscription, $order );

		$this->credit( $subscription->get_id(), $order, $slot );
	}

	/**
	 * Move a subscription on for a renewal paid after its run, as far as its status still allows.
	 */
	private function credit( int $subscription_id, \WC_Order $order, object $slot ): void {
		$subscription = wc_get_order( $subscription_id );
		$status       = $subscription instanceof Subscription ? $subscription->get_status_enum() : null;

		// Still ending, but not before the end of the period just paid for.
		if ( $subscription instanceof Subscription && Subscription_Status::PendingCancel === $status ) {
			$subscription->set_next_payment( ( new \DateTimeImmutable( $slot->covers_to_gmt, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' ) );
			$subscription->set_period_index( (int) $slot->period_index );
			$subscription->save();

			do_action( 'submex_renewal_succeeded', $subscription, $order );
			return;
		}

		if ( ! $subscription instanceof Subscription || ! $status || ! ( Subscription_Status::OnHold === $status || $status->is_billable() ) ) {
			$this->activity->log( (int) $slot->subscription_id, Activity_Repository::TYPE_NOTE, 'The subscription is no longer renewing, so this payment did not restart it. Refund it, or reactivate the subscription by hand.' );
			return;
		}

		$this->advance( $subscription, $slot );

		do_action( 'submex_renewal_succeeded', $subscription, $order );
	}

	/**
	 * Keep the card the customer just paid with; a fresh copy, so a gateway that cannot leaves the old mandate intact.
	 */
	private function adopt_payment_method( Subscription $subscription, \WC_Order $order ): void {
		// No transaction means no gateway took it: the store marked it paid.
		if ( '' === (string) $order->get_transaction_id() || $order->get_payment_method() !== $subscription->get_payment_method() ) {
			return;
		}

		$gateway   = $this->gateways->for_subscription( $subscription );
		$candidate = wc_get_order( $subscription->get_id() );

		if ( Gateway_Model::Tokenized !== $gateway->model() || ! $candidate instanceof Subscription ) {
			return;
		}

		try {
			$result = $gateway->create_mandate( $candidate, $order );
		} catch ( \Throwable $e ) {
			$result = null;
		}

		if ( ! $result || ! $result->is_success() ) {
			$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_NOTE, sprintf( '%s did not keep the payment method from order #%s, so renewals stay on the previous one.', $gateway->title(), $order->get_order_number() ) );
			return;
		}

		$candidate->save();

		$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_NOTE, sprintf( 'Renewals will now be charged to the payment method used for order #%s.', $order->get_order_number() ) );
	}

	private function charge( Subscription $subscription, $gateway, \WC_Order $order, object $slot ): void {
		// Not yet sent, and a lower slot already claimed this due date: a stale read, never a new charge.
		if ( Charge_Slot_Repository::STATE_CLAIMED === $slot->state && $this->slots->superseded( $slot ) ) {
			$this->refuse_superseded( $subscription, $order, $slot );
			return;
		}

		// Gateway-managed plans bill themselves; we wait for the webhook.
		if ( Gateway_Model::GatewayManaged === $gateway->model() ) {
			$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Awaiting %s webhook for period %d.', $gateway->id(), $slot->period_index ) );
			return;
		}

		// A claimed slot goes to charging once; losing that means another worker is sending it.
		// A retried slot is already charging (begin_retry won it, or the gateway had no record).
		if ( Charge_Slot_Repository::STATE_CLAIMED === $slot->state && ! $this->slots->start_charging( (int) $slot->id ) ) {
			$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Renewal skipped: period %d is already being charged.', $slot->period_index ) );
			return;
		}

		$key = $this->slots->idempotency_key( $this->slots->find( $subscription->get_id(), (int) $slot->period_index ) ?? $slot );

		do_action( 'submex_before_renewal_charge', $subscription, $order );

		$this->slots->mark_sent( (int) $slot->id );

		$result = $gateway->charge_renewal( $subscription, $order, $key );

		$this->apply( $subscription, $order, $slot, $result );
	}

	private function refuse_superseded( Subscription $subscription, \WC_Order $order, object $slot, string $from = '' ): void {
		if ( ! $this->slots->abandon_unsent( (int) $slot->id, $from ) ) {
			return;
		}

		$order->update_status( 'cancelled', __( 'Not charged: this billing period was already claimed.', 'submex' ) );

		$this->activity->log(
			$subscription->get_id(),
			Activity_Repository::TYPE_CHARGE_ATTEMPT,
			sprintf( 'Renewal refused: period %d starts %s, the same date as an earlier period, so it was not charged.', $slot->period_index, $slot->covers_from_gmt ),
			array( 'period_index' => (int) $slot->period_index )
		);
	}

	private function apply( Subscription $subscription, \WC_Order $order, object $slot, $result ): void {
		$subscription_id = $subscription->get_id();

		$this->activity->log(
			$subscription_id,
			Activity_Repository::TYPE_CHARGE_ATTEMPT,
			sprintf( 'Charge attempt for period %d: %s', $slot->period_index, $result->describe() ),
			array(
				'reference'    => $result->reference,
				'code'         => $result->code,
				'period_index' => (int) $slot->period_index,
			)
		);

		// May have been sent again since the customer was asked to confirm, so it is no longer known to have taken nothing.
		// Kept, emptied: an order waiting since before keys were recorded is told apart from one sent again since.
		if ( ( $result->is_pending() || $result->is_transient() ) && '' !== (string) $order->get_meta( self::META_ACTION_KEY ) ) {
			$order->update_meta_data( self::META_ACTION_KEY, '' );
			$order->save_meta_data();
		}

		// Paying early: the period is already paid for, so nothing below may hold it or start dunning.
		$early = $this->is_early( $subscription );

		if ( $result->is_success() ) {
			// Before payment_complete(), whose hooks would otherwise settle this slot a second time.
			$this->slots->mark_paid( (int) $slot->id, $order->get_id() );

			try {
				$order->payment_complete( (string) $result->reference );
			} catch ( \Throwable $e ) {
				// The money is taken; a listener failing must not leave the date unmoved, or the next sweep bills the period again.
				$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Payment taken, but completing its order failed: ' . $e->getMessage() );
			}

			$this->advance( $subscription, $slot );

			do_action( 'submex_renewal_succeeded', $subscription, $order );
			return;
		}

		if ( $result->needs_customer_action() ) {
			// Not a failure. No dunning, no attempt_group bump — the customer just has to confirm.
			$order->update_status( 'on-hold', __( 'Awaiting customer authentication.', 'submex' ) );
			$order->update_meta_data( '_submex_action_url', $result->action_url );
			$order->update_meta_data( self::META_ACTION_REFERENCE, (string) $order->get_transaction_id() );
			$order->update_meta_data( self::META_ACTION_KEY, $this->slots->idempotency_key( $slot ) );
			$order->save();

			if ( ! $early ) {
				$this->hold( $subscription, __( 'Waiting for the customer to confirm payment.', 'submex' ) );

				// A manual renewal is an invoice that waits as long as it takes, not a charge the customer failed to confirm.
				if ( Gateway_Model::Manual !== $this->gateways->for_subscription( $subscription )->model() ) {
					$this->schedule_lapse( $order );
				}
			}

			do_action( 'submex_renewal_requires_action', $subscription, $order, $result );
			return;
		}

		if ( $result->is_pending() ) {
			// Not money yet, so the date waits; the subscription keeps its status, and its access, meanwhile.
			$this->slots->mark_pending( (int) $slot->id );
			$order->set_transaction_id( (string) $result->reference );
			// A link left from an earlier confirmation step would make the order payable again.
			$order->delete_meta_data( '_submex_action_url' );
			$order->update_status( 'on-hold', __( 'Payment submitted; awaiting confirmation from the payment provider.', 'submex' ) );

			do_action( 'submex_renewal_pending', $subscription, $order, $result );
			return;
		}

		if ( $result->is_transient() ) {
			// Outcome unknown. Leave the slot charging, keep the key, and try again later.
			$this->scheduler->schedule_retry( $subscription_id, (int) $slot->period_index );
			return;
		}

		if ( $early ) {
			// The renewal on its own date starts afresh; this attempt simply did not happen.
			$this->slots->mark_abandoned( (int) $slot->id );
			$order->update_status( 'cancelled', sprintf( 'Paying early was declined: %s', $result->describe() ) );

			do_action( 'submex_early_renewal_declined', $subscription, $order, $result );
			return;
		}

		// Definitive decline: bump attempt_group so the next attempt uses a fresh key.
		$this->slots->mark_failed( (int) $slot->id );
		$this->decline( $subscription, $order, $result );
	}

	private function is_early( Subscription $subscription ): bool {
		$due = $this->as_date( $subscription->get_next_payment() );

		return $due && $due > new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A renewal waiting for the customer would otherwise wait for ever, on hold with no dunning to end it.
	 */
	private function schedule_lapse( \WC_Order $order ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		/**
		 * How long a renewal waits for the customer to confirm before it counts as a failed payment.
		 *
		 * @param int $days
		 */
		$days = max( 1, (int) apply_filters( 'submex_customer_action_days', 7 ) );

		as_schedule_single_action( time() + $days * DAY_IN_SECONDS, self::ACTION_LAPSE, array( 'order_id' => $order->get_id() ), Renewal_Scheduler::GROUP );
	}

	/**
	 * @param int|string $order_id
	 */
	public function lapse_customer_action( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		$slot  = $order instanceof \WC_Order && ! $order->is_paid() && '' !== (string) $order->get_meta( '_submex_action_url' ) ? $this->slot_for( $order ) : null;

		if ( ! $slot || Charge_Slot_Repository::STATE_PAID === $slot->state || Charge_Slot_Repository::STATE_FAILED === $slot->state ) {
			return;
		}

		$subscription_id = (int) $slot->subscription_id;

		// Failing it now would put a held subscription on hold and email the customer; look again once a day.
		if ( Billing_Hold::is_held( $subscription_id ) ) {
			as_schedule_single_action( time() + DAY_IN_SECONDS, self::ACTION_LAPSE, array( 'order_id' => $order->get_id() ), Renewal_Scheduler::GROUP );
			return;
		}

		if ( ! $this->lock->acquire( $subscription_id ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::ACTION_LAPSE, array( 'order_id' => $order->get_id() ), Renewal_Scheduler::GROUP );
			return;
		}

		try {
			$subscription = wc_get_order( $subscription_id );

			if ( $subscription instanceof Subscription ) {
				// Sent again since the customer was asked, without an answer: it may have been taken, and a decline gives the next attempt a new key.
				if ( Charge_Slot_Repository::STATE_CHARGING === $slot->state && $order->meta_exists( self::META_ACTION_KEY ) && $this->slots->idempotency_key( $slot ) !== (string) $order->get_meta( self::META_ACTION_KEY ) && ! $this->lapse_unanswered( $subscription, $order, $slot ) ) {
					return;
				}

				$this->slots->mark_failed( (int) $slot->id );
				$this->decline( $subscription, $order, Charge_Result::soft_decline( 'authentication_required', 'The customer did not confirm the payment.' ) );
			}
		} finally {
			$this->lock->release( $subscription_id );
		}
	}

	/**
	 * Ask the gateway about a charge re-sent after its customer was asked to confirm, before the deadline declines it.
	 *
	 * @return bool Whether it may be declined: the gateway has no record of it, or refused it.
	 */
	private function lapse_unanswered( Subscription $subscription, \WC_Order $order, object $slot ): bool {
		$verdict = $this->gateways->for_subscription( $subscription )->reconcile( $subscription, $this->slots->idempotency_key( $slot ) );

		// Read again: the customer may have paid, or a webhook settled it, while the gateway was asked.
		$order = wc_get_order( $order->get_id() );
		$now   = $this->slots->find( (int) $slot->subscription_id, (int) $slot->period_index );

		if ( ! $order instanceof \WC_Order || ! $now || Charge_Slot_Repository::STATE_CHARGING !== $now->state ) {
			return false;
		}

		if ( $order->is_paid() ) {
			$this->settle( $subscription, $order, $now );
			return false;
		}

		// No record, refused, or still waiting for the customer, whose time is up: nothing was taken.
		if ( ! $verdict || $verdict->is_definitive_decline() || $verdict->needs_customer_action() ) {
			return true;
		}

		if ( $verdict->is_transient() ) {
			// No longer waiting for the customer: without the link and off hold, it is an unknown outcome like any other,
			// listed under Renewals needing attention, and not taken for a pay-page payment that is clearing.
			$order->delete_meta_data( '_submex_action_url' );
			$order->save_meta_data();
			$order->update_status( 'pending', __( 'The confirmation deadline passed, but the charge was sent again since and its outcome is unknown.', 'submex' ) );
			$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'The deadline to confirm period %d passed, but the charge was sent again since then and the gateway could not say what became of it (%s). It is not declined; check the gateway, then settle it under Submex → Settings → Renewals needing attention.', $slot->period_index, $verdict->describe() ) );
			return false;
		}

		$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Reconciled the charge sent again after the customer was asked to confirm: ' . $verdict->describe() );

		if ( $verdict->is_pending() ) {
			$this->apply( $subscription, $order, $now, $verdict );
			return false;
		}

		// Taken: paid first, so the payment_complete hooks find nothing left to settle, and credited only as far as the subscription's status allows.
		if ( $this->slots->settle_unpaid( (int) $now->id, $order->get_id() ) ) {
			try {
				$order->payment_complete( (string) $verdict->reference );
			} catch ( \Throwable $e ) {
				// The money is taken; a listener failing must not leave the subscription held.
				$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Payment taken, but completing its order failed: ' . $e->getMessage() );
			}

			$this->credit( $subscription->get_id(), $order, $now );
		}

		return false;
	}

	/**
	 * The renewal a held subscription is waiting for its customer to pay, if any; reactivating it would bill nothing.
	 */
	public function awaiting_customer( Subscription $subscription ): ?\WC_Order {
		$slot  = $this->slots->latest_unsettled( $subscription->get_id() );
		$order = $slot && $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

		return $order instanceof \WC_Order && ! $order->is_paid() && '' !== (string) $order->get_meta( '_submex_action_url' ) ? $order : null;
	}

	private function decline( Subscription $subscription, \WC_Order $order, Charge_Result $result ): void {
		$order->update_status( 'failed', $result->describe() );

		/**
		 * Fires before a declined renewal puts the subscription on hold, so a grace period can start before access is reconsidered.
		 *
		 * @param Subscription  $subscription Not saved yet; the hold that follows saves it.
		 * @param \WC_Order     $order
		 * @param Charge_Result $result
		 */
		do_action( 'submex_before_failed_renewal_hold', $subscription, $order, $result );

		$this->hold( $subscription, $result->describe() );

		do_action( 'submex_renewal_failed', $subscription, $order, $result );
	}

	/**
	 * No renewal is charged on or after the end date; the period already paid for runs out.
	 *
	 * @return string|false
	 */
	private function end_date_reached( Subscription $subscription ) {
		$end = $this->as_date( $subscription->get_end_date() );
		$due = $this->as_date( $subscription->get_next_payment() );

		return $end && $due && $due >= $end ? 'Subscription reached its end date.' : false;
	}

	/**
	 * End a subscription that has reached its natural conclusion rather than renewing it.
	 */
	/**
	 * Whether the coming due date ends this subscription rather than renewing it, so there is nothing to pay ahead for.
	 */
	public function ends_at_next_due( Subscription $subscription ): bool {
		/** This filter is documented in includes/Billing/Renewal_Processor.php */
		$stop = apply_filters( 'submex_stop_billing', $this->end_date_reached( $subscription ), $subscription );

		return is_string( $stop ) && '' !== $stop;
	}

	private function finish( Subscription $subscription, string $reason ): void {
		$this->close( $subscription, Subscription_Status::Expired, $reason );

		do_action( 'submex_subscription_finished', $subscription, $reason );
	}

	/**
	 * Carry out a cancellation the customer timed for the end of the period they paid for.
	 */
	private function end_cancelled_period( Subscription $subscription ): void {
		$paid_to = $this->as_date( $subscription->get_next_payment() );

		if ( $paid_to && $paid_to > new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
			return;
		}

		// Releasing the mandate from a staging clone would stop the live site's agreement.
		if ( ! self::is_billing_site( $subscription ) ) {
			return;
		}

		$open = $this->slots->latest_unsettled( $subscription->get_id() );

		// The gateway's answer on a submitted renewal decides whether another period was paid for.
		if ( $open && Charge_Slot_Repository::STATE_PENDING === $open->state ) {
			return;
		}

		if ( $open && Charge_Slot_Repository::STATE_CHARGING === $open->state && ! $this->settle_before_ending( $subscription, $open ) ) {
			return;
		}

		// Not submex_subscription_finished: that means the plan ran its course, not that the customer left.
		$this->close( $subscription, Subscription_Status::Cancelled, __( 'Cancelled at the end of the paid period.', 'submex' ) );
	}

	/**
	 * Resolve a charge of unknown outcome before ending: if it landed, the customer paid for another period.
	 *
	 * @return bool Whether the subscription can end now.
	 */
	private function settle_before_ending( Subscription $subscription, object $slot ): bool {
		$subscription_id = $subscription->get_id();
		$verdict         = $this->gateways->for_subscription( $subscription )->reconcile( $subscription, $this->slots->idempotency_key( $slot ) );
		$order           = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

		if ( $verdict && $verdict->is_transient() ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Could not confirm the outcome of period %d before ending; will check again.', $slot->period_index ) );
			return false;
		}

		if ( ! $verdict && ! Charge_Slot_Repository::was_sent( $slot ) ) {
			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Could not confirm the outcome of period %d before ending: it has no recorded send time; will check again.', $slot->period_index ) );
			return false;
		}

		if ( $verdict && $verdict->is_pending() ) {
			if ( ! $order instanceof \WC_Order ) {
				$order = $this->orders->create( $subscription, $slot );
				$this->slots->attach_order( (int) $slot->id, $order->get_id() );
			}

			$this->apply( $subscription, $order, $slot, $verdict );
			return false;
		}

		if ( $verdict && $verdict->is_success() ) {
			if ( ! $order instanceof \WC_Order ) {
				$order = $this->orders->create( $subscription, $slot );
				$this->slots->attach_order( (int) $slot->id, $order->get_id() );
			}

			$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, 'Reconciled unknown charge before ending: ' . $verdict->describe() );

			// Paid before payment_complete, so a listener settling paid renewal orders finds nothing left to do.
			$this->slots->mark_paid( (int) $slot->id, $order->get_id() );
			$order->payment_complete( (string) $verdict->reference );

			$subscription->set_next_payment( $slot->covers_to_gmt );
			$subscription->set_period_index( (int) $slot->period_index );
			$subscription->save();

			$this->scheduler->schedule_at( $subscription_id, (int) strtotime( $slot->covers_to_gmt . ' UTC' ) );

			do_action( 'submex_renewal_succeeded', $subscription, $order );
			return false;
		}

		$this->activity->log( $subscription_id, Activity_Repository::TYPE_CHARGE_ATTEMPT, sprintf( 'Unknown charge for period %d never landed; abandoned before ending.', $slot->period_index ) );
		$this->slots->mark_abandoned( (int) $slot->id );

		if ( $order instanceof \WC_Order && ! $order->is_paid() ) {
			$order->update_status( 'cancelled', __( 'The subscription ended before this renewal was paid.', 'submex' ) );
		}

		return true;
	}

	private function close( Subscription $subscription, Subscription_Status $to, string $reason ): void {
		$this->activity->log( $subscription->get_id(), Activity_Repository::TYPE_STATUS_CHANGE, $reason );

		$subscription->set_next_payment( null );
		$subscription->transition_to( $to, $reason );
		$subscription->save();

		$this->scheduler->unschedule( $subscription->get_id() );
		$this->release_mandate( $subscription );
	}

	/**
	 * Tell a gateway that bills on a plan of its own that we are done.
	 *
	 * Unscheduling stops Submex asking for money; it does nothing to PayPal, which bills
	 * from its own plan and would go on charging a customer whose subscription has ended.
	 * A tokenized gateway only moves money when we ask it to, so it has nothing to undo.
	 */
	private function release_mandate( Subscription $subscription ): void {
		$gateway = $this->gateways->for_subscription( $subscription );

		if ( Gateway_Model::GatewayManaged !== $gateway->model() ) {
			return;
		}

		try {
			$released = $gateway->cancel_mandate( $subscription );
		} catch ( \Throwable $e ) {
			// The message can carry a gateway payload, so only the fact is recorded.
			$released = false;
		}

		$this->activity->log(
			$subscription->get_id(),
			Activity_Repository::TYPE_NOTE,
			$released
				/* translators: %s: payment gateway name */
				? sprintf( __( '%s was told to stop billing.', 'submex' ), $gateway->title() )
				/* translators: %s: payment gateway name */
				: sprintf( __( '%s could not be told to stop billing and may keep charging this customer. Cancel the agreement in your gateway account.', 'submex' ), $gateway->title() )
		);
	}

	/**
	 * The end of the period this charge pays for.
	 *
	 * Under the default catch-up policy a subscription that missed several renewals — a site
	 * whose scheduler stopped — is charged once, and that one charge covers the gap up to its
	 * next date in the future. Charging each missed period instead bills the customer several
	 * times at once for an outage they did not cause.
	 */
	private function covers_to( Billing_Schedule $schedule, \DateTimeImmutable $from ): \DateTimeImmutable {
		$to = $schedule->next_date_from( $from );

		if ( 'charge_all' === get_option( 'submex_catch_up_policy', 'rebase' ) ) {
			return $to;
		}

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );

		// Bounded, so a subscription dark for decades cannot spin here.
		for ( $step = 0; $to <= $now && $step < 1000; $step++ ) {
			$to = $schedule->next_date_from( $to );
		}

		return $to;
	}

	private function advance( Subscription $subscription, object $slot ): void {
		// The charge just taken covers the period ending at covers_to, which is the moment
		// the next one falls due. Advancing from it instead skipped a whole period.
		$next = new \DateTimeImmutable( $slot->covers_to_gmt, new \DateTimeZone( 'UTC' ) );

		// Paid after that date had passed: under catch-up the next charge is the next date still ahead, not straight away.
		if ( 'charge_all' !== get_option( 'submex_catch_up_policy', 'rebase' ) && $next <= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
			$next = $this->covers_to( Billing_Schedule::from_subscription( $subscription ), $next );
		}

		$subscription->set_next_payment( $next->format( 'Y-m-d H:i:s' ) );
		$subscription->set_period_index( (int) $slot->period_index );
		// Saved before the status change, whose listeners may throw.
		$subscription->save();

		if ( Subscription_Status::Active !== $subscription->get_status_enum() ) {
			$subscription->transition_to( Subscription_Status::Active );
		}

		$subscription->save();

		$this->scheduler->schedule_next( $subscription );
	}

	private function hold( Subscription $subscription, string $reason ): void {
		$current = $subscription->get_status_enum();

		if ( $current && $current->can_transition_to( Subscription_Status::OnHold ) ) {
			$subscription->transition_to( Subscription_Status::OnHold, $reason );
			$subscription->save();
		}
	}

	/**
	 * A cloned staging site inherits every subscription and will happily bill real people.
	 */
	public static function is_billing_site( Subscription $subscription ): bool {
		$origin = (string) $subscription->get_meta( '_submex_site_url' );

		return '' === $origin || get_option( 'siteurl' ) === $origin;
	}

	private function as_date( $value ): ?\DateTimeImmutable {
		if ( empty( $value ) ) {
			return null;
		}

		try {
			return new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
