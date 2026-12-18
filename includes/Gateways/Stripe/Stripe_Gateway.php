<?php

namespace Submex\Gateways\Stripe;

use Submex\Billing\Renewal_Scheduler;
use Submex\Domain\Currency;
use Submex\Domain\Money;
use Submex\Domain\Subscription;
use Submex\Gateways\Charge_Result;
use Submex\Gateways\Gateway_Model;
use Submex\Gateways\Recurring_Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stripe as a Model A gateway: Submex owns the schedule and charges a stored payment
 * method off-session when a renewal falls due.
 *
 * Deliberately not Stripe Billing. Letting Stripe own the schedule would make it a second
 * source of truth for when a customer is charged, and reconciling two schedules is worse
 * than owning one.
 */
class Stripe_Gateway implements Recurring_Gateway {

	public const ID = 'submex_stripe';

	public const META_CUSTOMER = '_submex_stripe_customer';
	public const META_METHOD   = '_submex_stripe_payment_method';

	/** On a renewal order: the customer its last automatic charge was sent for. */
	public const META_CHARGED = '_submex_stripe_charged_customer';

	/** On a renewal order: the refused payment whose wait for an earlier charge's outcome is already noted. */
	private const META_UNACCOUNTED = '_submex_stripe_unaccounted';

	public const ACTION_CHECK_INTENT = 'submex_stripe_check_intent';

	public const OPTION_KEY_REJECTED = 'submex_stripe_key_rejected';

	/** Stripe's own list, which differs from ISO 4217: it bills HUF and TWD in cents, for one. */
	private const ZERO_DECIMAL = array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/** Codes Stripe considers permanent; retrying these only annoys the customer. */
	private const HARD_DECLINES = array(
		'stolen_card',
		'lost_card',
		'pickup_card',
		'card_not_supported',
		'invalid_account',
		'revocation_of_authorization',
		'revocation_of_all_authorizations',
		'transaction_not_allowed',
	);

	public function __construct( private readonly Stripe_Client $client ) {}

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Stripe', 'submex' );
	}

	public function model(): Gateway_Model {
		return Gateway_Model::Tokenized;
	}

	public function supports( string $feature ): bool {
		return in_array( $feature, array( 'amount_change', 'date_change', 'pause', 'multiple_subs', 'refunds', 'payment_method_change' ), true );
	}

	public function create_mandate( Subscription $subscription, \WC_Order $initial ): Charge_Result {
		$customer = (string) $initial->get_meta( self::META_CUSTOMER );
		$method   = (string) $initial->get_meta( self::META_METHOD );

		if ( '' === $customer && '' !== $method ) {
			$problem = $this->recover_mandate( $subscription );

			return null === $problem ? Charge_Result::success( $method ) : Charge_Result::error( $problem );
		}

		if ( '' === $customer || '' === $method ) {
			return Charge_Result::error( 'Stripe did not return a saved payment method for this order.' );
		}

		$subscription->update_meta_data( self::META_CUSTOMER, $customer );
		$subscription->update_meta_data( self::META_METHOD, $method );
		$subscription->save();

		return Charge_Result::success( $method );
	}

	/**
	 * Charge the stored method with the customer away.
	 *
	 * off_session tells Stripe this is a merchant-initiated transaction, which is what
	 * makes SCA exemptions apply. Without it European cards challenge on every renewal.
	 */
	public function charge_renewal( Subscription $subscription, \WC_Order $renewal, string $idempotency_key ): Charge_Result {
		// Read first: paying on the pay page can replace it.
		$customer = (string) $subscription->get_meta( self::META_CUSTOMER );
		$paid     = $this->paid_on_pay_page( $subscription, $renewal );

		if ( $paid ) {
			$slots = \Submex\Plugin::instance()->get( 'charge_slots' );
			$slot  = $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->latest_unsettled( $subscription->get_id() ) : null;

			// This key went to Stripe in an earlier run, got no answer, and Stripe's search may only have been behind.
			if ( ( $paid->is_success() || $paid->is_pending() ) && $slot && (int) $slot->renewal_order_id === $renewal->get_id() && \Submex\Data\Charge_Slot_Repository::was_sent( $slot ) && strtotime( $slot->sent_gmt . ' UTC' ) < time() - MINUTE_IN_SECONDS ) {
				Stripe_Checkout_Gateway::watch_charge( $renewal, $idempotency_key, (string) $paid->reference, $customer );
			}

			return $paid;
		}

		$method = (string) $subscription->get_meta( self::META_METHOD );

		if ( '' === $customer || '' === $method ) {
			$problem = $this->recover_mandate( $subscription );

			if ( null !== $problem ) {
				return Charge_Result::hard_decline( 'no_payment_method', 'No stored Stripe payment method for this subscription. ' . $problem );
			}

			$customer = (string) $subscription->get_meta( self::META_CUSTOMER );
			$method   = (string) $subscription->get_meta( self::META_METHOD );
		}

		// Kept in case no answer comes: the subscription's customer can change before anybody looks for the charge.
		$renewal->update_meta_data( self::META_CHARGED, $customer );
		$renewal->save_meta_data();

		$response = $this->client->post(
			'/v1/payment_intents',
			array(
				'amount'         => self::stripe_amount( $renewal->get_total(), $renewal->get_currency() ),
				'currency'       => strtolower( $renewal->get_currency() ),
				'customer'       => $customer,
				'payment_method' => $method,
				'off_session'    => 'true',
				'confirm'        => 'true',
				'description'    => sprintf( 'Renewal for subscription #%d', $subscription->get_id() ),
				'metadata'       => array(
					'submex_subscription' => (string) $subscription->get_id(),
					'submex_order'        => (string) $renewal->get_id(),
					'submex_key'          => $idempotency_key,
				),
			),
			$idempotency_key
		);

		return $this->interpret( $response, $renewal );
	}

	/**
	 * Ask Stripe what happened to a charge we never got an answer for, found by its own
	 * idempotency key: any other payment for the subscription belongs to another period.
	 */
	public function reconcile( Subscription $subscription, string $idempotency_key ): ?Charge_Result {
		$search = $this->client->get(
			'/v1/payment_intents/search?query=' . rawurlencode( sprintf( 'metadata["submex_key"]:"%s"', $idempotency_key ) ) . '&limit=5'
		);

		// Without Stripe's list, a 200 says nothing; read as "no record" it would send the charge again.
		if ( ! $search['ok'] || ! is_array( $search['body']['data'] ?? null ) ) {
			return Charge_Result::error( $search['error'] ?: 'Stripe\'s answer could not be read.' );
		}

		foreach ( $search['body']['data'] as $intent ) {
			if ( 'succeeded' === ( $intent['status'] ?? '' ) ) {
				return Charge_Result::success( (string) $intent['id'] );
			}

			if ( 'processing' === ( $intent['status'] ?? '' ) ) {
				$order_id = (int) ( $intent['metadata']['submex_order'] ?? 0 );

				self::watch_intent( $order_id, (string) $intent['id'] );

				return Charge_Result::pending( (string) $intent['id'], 'Stripe is still processing the payment.' );
			}
		}

		return $this->reconcile_legacy( $subscription );
	}

	/**
	 * What became of the automatic charge sent under this key, for a renewal paid some other way since.
	 * Unlike reconcile() it starts nothing: the renewal is settled, and only the money is in question.
	 *
	 * @param string $customer The customer it was sent for, to look through when Stripe has no search (accounts in India).
	 * @param int    $since    Unix time before which it cannot have been sent.
	 * @return array{0: string, 1: string} landed, clearing, refused, none (Stripe shows no such charge) or unknown; and its reference.
	 */
	public function charge_sent_as( string $idempotency_key, string $customer, int $since ): array {
		$search  = $this->client->get(
			'/v1/payment_intents/search?query=' . rawurlencode( sprintf( 'metadata["submex_key"]:"%s"', $idempotency_key ) ) . '&limit=5'
		);
		$intents = $search['ok'] ? ( $search['body']['data'] ?? null ) : $this->customer_intents( $customer, $since );

		if ( ! is_array( $intents ) ) {
			return array( 'unknown', '' );
		}

		$found = array( 'none', '' );

		foreach ( $intents as $intent ) {
			if ( ! $search['ok'] && ( $intent['metadata']['submex_key'] ?? '' ) !== $idempotency_key ) {
				continue;
			}

			$status = (string) ( $intent['status'] ?? '' );

			if ( 'succeeded' === $status ) {
				return array( 'landed', (string) ( $intent['id'] ?? '' ) );
			}

			if ( 'processing' === $status || 'none' === $found[0] ) {
				$found = array( 'processing' === $status ? 'clearing' : 'refused', (string) ( $intent['id'] ?? '' ) );
			}
		}

		return $found;
	}

	/**
	 * @return array<int, array<string, mixed>>|null Null when Stripe could not list them all.
	 */
	private function customer_intents( string $customer, int $since ): ?array {
		$all   = array();
		$after = '';

		for ( $page = 0; '' !== $customer && $page < 5; $page++ ) {
			$list = $this->client->get( '/v1/payment_intents?customer=' . rawurlencode( $customer ) . '&created[gte]=' . $since . '&limit=100' . ( '' !== $after ? '&starting_after=' . rawurlencode( $after ) : '' ) );
			$data = $list['ok'] ? ( $list['body']['data'] ?? null ) : null;

			if ( ! is_array( $data ) ) {
				return null;
			}

			$all   = array_merge( $all, array_values( $data ) );
			$after = $data ? (string) ( end( $data )['id'] ?? '' ) : '';

			if ( empty( $list['body']['has_more'] ) || '' === $after ) {
				return $all;
			}
		}

		return null;
	}

	/**
	 * A charge sent before 1.2.1 carries no key to search by, only the renewal order it was for.
	 */
	private function reconcile_legacy( Subscription $subscription ): ?Charge_Result {
		$slots = \Submex\Plugin::instance()->get( 'charge_slots' );
		$slot  = $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->latest_unsettled( $subscription->get_id() ) : null;
		$order = $slot ? (string) (int) $slot->renewal_order_id : '';

		if ( '' === $order || '0' === $order ) {
			return null;
		}

		$search = $this->client->get(
			'/v1/payment_intents/search?query=' . rawurlencode( sprintf( 'metadata["submex_subscription"]:"%d"', $subscription->get_id() ) ) . '&limit=5'
		);

		// Without Stripe's list, a 200 says nothing; read as "no record" it would send the charge again.
		if ( ! $search['ok'] || ! is_array( $search['body']['data'] ?? null ) ) {
			return Charge_Result::error( $search['error'] ?: 'Stripe\'s answer could not be read.' );
		}

		foreach ( $search['body']['data'] as $intent ) {
			$legacy = ! isset( $intent['metadata']['submex_key'] ) && (string) ( $intent['metadata']['submex_order'] ?? '' ) === $order;

			if ( $legacy && 'succeeded' === ( $intent['status'] ?? '' ) ) {
				return Charge_Result::success( (string) $intent['id'] );
			}
		}

		// No matching successful charge, so nothing landed and the slot is safe to retry.
		return null;
	}

	/**
	 * Paid by the customer through Stripe Checkout on its pay page, whether or not they came back to say so.
	 */
	private function paid_on_pay_page( Subscription $subscription, \WC_Order $renewal ): ?Charge_Result {
		$session_id = (string) $renewal->get_meta( '_submex_stripe_session' );

		if ( '' === $session_id ) {
			return null;
		}

		$session = $this->client->get( '/v1/checkout/sessions/' . rawurlencode( $session_id ) . '?expand[]=payment_intent' );

		$intent = (array) ( $session['body']['payment_intent'] ?? array() );

		// A bank debit they chose there is still clearing; charging the saved card too would collect the renewal twice.
		if ( $session['ok'] && 'processing' === ( $intent['status'] ?? '' ) && '' !== (string) ( $intent['id'] ?? '' ) ) {
			return $this->processing( $renewal, (string) $intent['id'] );
		}

		// Unless Stripe says there is no such session, the customer may have paid there; ask again before charging.
		if ( ! $session['ok'] && 404 !== $session['status'] ) {
			return Charge_Result::error( $session['error'] );
		}

		// A 200 that is not the session says no more than an error would.
		if ( $session['ok'] && ! isset( $session['body']['payment_status'] ) ) {
			return Charge_Result::error( 'Stripe\'s answer about the Checkout session could not be read.' );
		}

		if ( 'paid' !== ( $session['body']['payment_status'] ?? '' ) ) {
			return null;
		}

		$method = (string) ( $intent['payment_method'] ?? '' );

		// The card they paid with is the one they chose; renewals follow it.
		if ( '' !== $method && '' !== (string) ( $session['body']['customer'] ?? '' ) ) {
			$subscription->update_meta_data( self::META_CUSTOMER, (string) $session['body']['customer'] );
			$subscription->update_meta_data( self::META_METHOD, $method );
			$subscription->save();
		}

		return Charge_Result::success( (string) ( $intent['id'] ?? $session_id ) );
	}

	/**
	 * A debit Stripe accepted but has not settled: SEPA, ACH and Bacs take days, and there is no webhook to say when.
	 *
	 * @param int|string $order_id
	 * @param string     $intent_id
	 */
	public function check_intent( $order_id, $intent_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$intent = $this->client->get( '/v1/payment_intents/' . rawurlencode( (string) $intent_id ) );
		$status = $intent['ok'] ? (string) ( $intent['body']['status'] ?? '' ) : '';
		$result = match ( $status ) {
			'succeeded'                           => Charge_Result::success( (string) $intent_id ),
			'requires_payment_method', 'canceled' => Charge_Result::soft_decline( (string) ( $intent['body']['last_payment_error']['code'] ?? $status ), 'Stripe could not collect the payment.' ),
			default                               => null,
		};

		// A refusal gives the next attempt a new key, so an earlier charge under this one must be accounted for first.
		if ( $result && $result->is_definitive_decline() ) {
			// Marked paid by hand while an earlier charge was looked for: asking the customer to pay again could collect it twice.
			if ( $order->is_paid() && (string) $intent_id === (string) $order->get_meta( self::META_UNACCOUNTED ) ) {
				return;
			}

			$refusal = $result;
			$result  = $this->or_earlier_charge( $order, (string) $intent_id, $refusal );

			if ( ! $result ) {
				return;
			}

			if ( $result->is_transient() ) {
				// Never given up on: nothing else moves a pending renewal.
				self::schedule_intent_check( $order->get_id(), (string) $intent_id, HOUR_IN_SECONDS );
				$this->note_waiting( $order, (string) $intent_id );
				return;
			}

			if ( $result->is_pending() ) {
				// Queued first: once the order has the new reference, the refused payment's check no longer acts.
				self::watch_intent( $order->get_id(), (string) $result->reference );
				$order->set_transaction_id( (string) $result->reference );
				$order->save();
				return;
			}

			if ( $result->is_success() ) {
				$this->note_only_payment( $order, (string) $intent_id, (string) $result->reference );
			}
		}

		if ( $result ) {
			\Submex\Plugin::instance()->get( 'processor' )->resolve_pending( $order, $result );
			return;
		}

		// Past a fortnight, or unknown to Stripe, it is left pending for Site Health to report.
		$created = (int) ( $intent['body']['created'] ?? time() );

		if ( 404 !== $intent['status'] && time() - $created < 14 * DAY_IN_SECONDS ) {
			self::schedule_intent_check( $order->get_id(), (string) $intent_id );
		}
	}

	/**
	 * What to settle a pending renewal with once its payment was refused.
	 *
	 * When that payment was a debit the customer chose on the pay page, an automatic charge may have been sent
	 * before it under the key the slot still has, with no answer. Unknown unless Stripe can account for it.
	 *
	 * @return Charge_Result|null Null when the renewal is not waiting for the refused payment.
	 */
	private function or_earlier_charge( \WC_Order $order, string $refused, Charge_Result $refusal ): ?Charge_Result {
		$slots = \Submex\Plugin::instance()->get( 'charge_slots' );
		$slot  = $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->find( (int) $order->get_meta( '_submex_subscription_id' ), (int) $order->get_meta( '_submex_period_index' ) ) : null;

		// Settled already, so the refusal releases nothing.
		if ( ! $slot || (int) $slot->renewal_order_id !== $order->get_id() || \Submex\Data\Charge_Slot_Repository::STATE_PENDING !== $slot->state ) {
			return $refusal;
		}

		// A late check of an older payment; the one it waits for has a check of its own.
		if ( ! in_array( (string) $order->get_transaction_id(), array( '', $refused ), true ) ) {
			return null;
		}

		$customer = (string) $order->get_meta( self::META_CHARGED );

		// A charge sent before its customer was kept.
		if ( '' === $customer ) {
			$subscription = wc_get_order( (int) $slot->subscription_id );
			$customer     = $subscription instanceof Subscription ? (string) $subscription->get_meta( self::META_CUSTOMER ) : '';
		}

		// No automatic charge can have been sent without one.
		if ( '' === $customer ) {
			return $refusal;
		}

		$created            = $order->get_date_created();
		[ $state, $charge ] = $this->charge_sent_as( $slots->idempotency_key( $slot ), $customer, $created ? $created->getTimestamp() - DAY_IN_SECONDS : 0 );

		// The search can still show the refused payment as it was before.
		if ( $charge === $refused || in_array( $state, array( 'none', 'refused' ), true ) ) {
			return $refusal;
		}

		if ( 'clearing' === $state ) {
			// Settled while Stripe was asked: the order keeps the payment it was settled by.
			$now = $slots->find( (int) $slot->subscription_id, (int) $slot->period_index );

			return $now && \Submex\Data\Charge_Slot_Repository::STATE_PENDING === $now->state ? Charge_Result::pending( $charge ) : null;
		}

		$refunded = 'landed' === $state ? $this->refunded_in_full( $order, $charge ) : null;

		if ( null === $refunded ) {
			return Charge_Result::error( 'Stripe could not say what became of an earlier charge for this renewal.' );
		}

		// Given back while the debit was clearing, so the renewal is unpaid after all.
		return $refunded ? $refusal : Charge_Result::success( $charge );
	}

	/**
	 * Tell the store once why a refused payment has not been acted on.
	 */
	private function note_waiting( \WC_Order $order, string $refused ): void {
		if ( $refused === (string) $order->get_meta( self::META_UNACCOUNTED ) ) {
			return;
		}

		$order->update_meta_data( self::META_UNACCOUNTED, $refused );
		$order->save_meta_data();

		/* translators: %s: payment reference of the customer's own payment */
		$order->add_order_note( sprintf( __( 'The customer\'s payment (%s) failed, but Stripe could not say whether an earlier automatic charge for this renewal went through. Nothing is charged until it can. Submex asks again every hour, and if that charge went through, it pays this renewal.', 'submex' ), $refused ) );
	}

	/**
	 * The store may have been told that both payments were taken, and refunding this one would leave the renewal unpaid.
	 */
	private function note_only_payment( \WC_Order $order, string $refused, string $charge ): void {
		$second = \Submex\Plugin::instance()->get( 'second_payments' );

		if ( $second instanceof \Submex\Billing\Second_Payments ) {
			$second->withdraw( $order, $refused, $charge );
		}

		/* translators: 1: payment reference of the customer's own payment, 2: payment reference of the automatic charge */
		$order->add_order_note( sprintf( __( 'The customer\'s payment (%1$s) failed, and the automatic charge sent earlier (%2$s) went through, so that charge pays this renewal. It is the only payment taken: do not refund it as a duplicate.', 'submex' ), $refused, $charge ) );
	}

	/**
	 * Whether a payment for this order has been given back in full. It stays "succeeded" at Stripe either way.
	 *
	 * @return bool|null Null when Stripe cannot say.
	 */
	public function refunded_in_full( \WC_Order $order, string $reference ): ?bool {
		$refunds = $this->client->get( '/v1/refunds?payment_intent=' . rawurlencode( $reference ) . '&limit=100' );
		$list    = $refunds['ok'] ? ( $refunds['body']['data'] ?? null ) : null;

		if ( ! is_array( $list ) ) {
			return null;
		}

		$amount = 0;

		foreach ( $list as $refund ) {
			$amount += in_array( $refund['status'] ?? '', array( 'failed', 'canceled' ), true ) ? 0 : (int) ( $refund['amount'] ?? 0 );
		}

		return $amount > 0 && $amount >= self::stripe_amount( $order->get_total(), $order->get_currency() );
	}

	/**
	 * Check a payment later unless a check is queued already: each one queues its own successor.
	 */
	private static function watch_intent( int $order_id, string $intent_id ): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! as_next_scheduled_action( self::ACTION_CHECK_INTENT, compact( 'order_id', 'intent_id' ), Renewal_Scheduler::GROUP ) ) {
			self::schedule_intent_check( $order_id, $intent_id );
		}
	}

	private static function schedule_intent_check( int $order_id, string $intent_id, int $delay = DAY_IN_SECONDS ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + $delay,
				self::ACTION_CHECK_INTENT,
				array(
					'order_id'  => $order_id,
					'intent_id' => $intent_id,
				),
				Renewal_Scheduler::GROUP
			);
		}
	}

	/**
	 * Before 0.18.3 checkout saved the card with no Stripe customer, so attach it to one now.
	 *
	 * @return string|null Why it could not be recovered, or null once the subscription can be charged.
	 */
	private function recover_mandate( Subscription $subscription ): ?string {
		$first = $subscription->get_parent_order_id() ? wc_get_order( $subscription->get_parent_order_id() ) : null;

		if ( ! $first instanceof \WC_Order ) {
			return 'Its first order is missing, so there is no card to recover.';
		}

		$method = (string) ( $subscription->get_meta( self::META_METHOD ) ?: $first->get_meta( self::META_METHOD ) );

		if ( '' === $method && str_starts_with( $first->get_transaction_id(), 'pi_' ) ) {
			$intent = $this->client->get( '/v1/payment_intents/' . rawurlencode( $first->get_transaction_id() ) );
			$method = $intent['ok'] ? (string) ( $intent['body']['payment_method'] ?? '' ) : '';
		}

		if ( '' === $method ) {
			return 'Stripe has no card from its first payment. Ask the customer to add one.';
		}

		$card = $this->client->get( '/v1/payment_methods/' . rawurlencode( $method ) );

		if ( ! $card['ok'] ) {
			return 'Stripe could not find the card from its first payment: ' . $card['error'];
		}

		$customer = (string) ( $card['body']['customer'] ?? '' );

		if ( '' === $customer ) {
			$created = $this->client->post(
				'/v1/customers',
				array(
					'email'    => $first->get_billing_email(),
					'name'     => trim( $first->get_formatted_billing_full_name() ),
					// Stripe refuses off-session charges without these on some accounts, such as Indian ones exporting.
					'address'  => array(
						'line1'       => $first->get_billing_address_1(),
						'line2'       => $first->get_billing_address_2(),
						'city'        => $first->get_billing_city(),
						'state'       => $first->get_billing_state(),
						'postal_code' => $first->get_billing_postcode(),
						'country'     => $first->get_billing_country(),
					),
					'metadata' => array( 'submex_subscription' => (string) $subscription->get_id() ),
				),
				// Reused by a retry after a failed attach; the site keeps stores sharing an account apart.
				'submex_customer_' . substr( md5( (string) get_option( 'siteurl' ) ), 0, 8 ) . '_' . $subscription->get_id()
			);
			$customer = $created['ok'] ? (string) ( $created['body']['id'] ?? '' ) : '';

			if ( '' === $customer ) {
				return 'Stripe could not create a customer for the card: ' . $created['error'];
			}

			$attached = $this->client->post( '/v1/payment_methods/' . rawurlencode( $method ) . '/attach', array( 'customer' => $customer ) );

			if ( ! $attached['ok'] ) {
				return 'Stripe would not save the card from its first payment for renewals, so the customer needs to add one: ' . $attached['error'];
			}
		}

		$subscription->update_meta_data( self::META_CUSTOMER, $customer );
		$subscription->update_meta_data( self::META_METHOD, $method );
		$subscription->save();

		return null;
	}

	public function cancel_mandate( Subscription $subscription ): bool {
		// Nothing to cancel at Stripe: we simply stop charging. Detaching the payment
		// method would break any other subscription sharing the same customer.
		return true;
	}

	public function update_payment_method( Subscription $subscription, string $token ): bool {
		if ( '' === $token ) {
			return false;
		}

		$subscription->update_meta_data( self::META_METHOD, $token );
		$subscription->save();

		return true;
	}

	/**
	 * Map a Stripe response onto the four outcomes the pipeline distinguishes.
	 */
	private function interpret( array $response, \WC_Order $renewal ): Charge_Result {
		// Retried quietly, a revoked key would leave every renewal unpaid with nobody told.
		if ( in_array( $response['status'], array( 401, 403 ), true ) ) {
			update_option( self::OPTION_KEY_REJECTED, time(), false );
		} elseif ( $response['ok'] ) {
			delete_option( self::OPTION_KEY_REJECTED );
		}

		if ( $response['ok'] ) {
			$intent = $response['body'];

			// Read as a refusal, an answer that is not a payment would give the next attempt a new key and charge again.
			if ( '' === (string) ( $intent['id'] ?? '' ) || '' === (string) ( $intent['status'] ?? '' ) ) {
				return Charge_Result::error( 'Stripe\'s answer to the charge could not be read.' );
			}

			return match ( (string) ( $intent['status'] ?? '' ) ) {
				'succeeded'              => Charge_Result::success( (string) ( $intent['id'] ?? '' ) ),
				'requires_action',
				'requires_confirmation'  => Charge_Result::requires_action(
					$renewal->get_checkout_payment_url(),
					(string) ( $intent['id'] ?? '' )
				),
				'processing'             => $this->processing( $renewal, (string) ( $intent['id'] ?? '' ) ),
				default                  => Charge_Result::soft_decline( (string) ( $intent['status'] ?? 'unknown' ), 'Stripe did not complete the payment.' ),
			};
		}

		// Unknown outcomes and the store's own problems (a revoked key, rate limits, a request still in flight), not the customer's card.
		if ( 0 === $response['status'] || $response['status'] >= 500 || in_array( $response['status'], array( 401, 403, 409, 429 ), true ) || in_array( $response['code'], array( 'idempotency_error', 'lock_timeout', 'rate_limit' ), true ) ) {
			return Charge_Result::error( $response['error'] );
		}

		$code = $response['code'];

		// Not a failure: Stripe Checkout on the order's pay page authenticates them, so no client secret leaves Stripe.
		if ( 'authentication_required' === $code ) {
			return Charge_Result::requires_action(
				$renewal->get_checkout_payment_url(),
				(string) ( $response['body']['error']['payment_intent']['id'] ?? '' )
			);
		}

		return in_array( $code, self::HARD_DECLINES, true )
			? Charge_Result::hard_decline( $code, $response['error'] )
			: Charge_Result::soft_decline( $code ?: 'card_declined', $response['error'] );
	}

	private function processing( \WC_Order $renewal, string $intent_id ): Charge_Result {
		self::schedule_intent_check( $renewal->get_id(), $intent_id );

		return Charge_Result::pending( $intent_id, 'Stripe is processing the payment, which can take a few days.' );
	}

	/**
	 * Stripe's units, not the store's display decimals: whole units for its zero-decimal list,
	 * and three-decimal currencies rounded to a multiple of 10, which Stripe insists on.
	 *
	 * @param string|float|int $amount
	 */
	public static function stripe_amount( $amount, string $currency ): int {
		$currency = strtoupper( $currency );

		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return (int) round( (float) $amount );
		}

		if ( 3 === Currency::decimals( $currency ) ) {
			return (int) ( round( Currency::minor_units( $amount, $currency ) / 10 ) * 10 );
		}

		return Money::from_decimal( $amount, $currency, 2 )->minor();
	}
}
