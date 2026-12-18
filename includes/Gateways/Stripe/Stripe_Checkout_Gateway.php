<?php

namespace Submex\Gateways\Stripe;

use Submex\Admin\Gateway_Refusals;
use Submex\Admin\Settings_Page;
use Submex\Gateways\Settings_In_Panel;
use Submex\Product\Subscription_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stripe at checkout, via a hosted Checkout Session in setup-and-pay mode.
 *
 * Hosted rather than an inline card field on purpose: the card never touches this site,
 * which keeps PCI scope at SAQ-A and means SCA is Stripe's problem at signup. The saved
 * payment method is what the recurring adapter charges later.
 */
class Stripe_Checkout_Gateway extends \WC_Payment_Gateway {

	use Settings_In_Panel;

	public const ID = 'submex_stripe';

	/** On an order paid through another gateway: the Stripe payment it was already told about. */
	private const META_EXTRA = '_submex_stripe_extra';

	public const ACTION_CHECK_SESSION = 'submex_stripe_check_session';

	public const ACTION_CHECK_CHARGE = 'submex_stripe_check_charge';

	/** On a renewal order: the Checkout session it is on hold for, so only that session's failure fails the order. */
	private const META_WAITING = '_submex_stripe_waiting';

	/** On a renewal order: the confirmation link taken off while that session's payment clears. */
	private const META_LINK = '_submex_stripe_link';

	/** On a renewal order: the Checkout session it was failed over while waiting for it; only its money counts from then on. */
	private const META_CLOSED = '_submex_stripe_closed';

	public function __construct( private readonly Stripe_Client $client ) {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Stripe Subscriptions (Submex)', 'submex' );
		$this->method_description = __( 'Take card payments for subscriptions. Renewals are charged automatically against the saved card. Its keys and renewals are set on this gateway\'s settings page.', 'submex' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		// No longer fields of their own: a value a store saved before stays, anything else is translated now.
		$this->title       = $this->get_option( 'title', __( 'Credit or debit card', 'submex' ) );
		$this->description = $this->get_option( 'description', __( 'You will be redirected to Stripe to pay securely.', 'submex' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_' . self::ID . '_return', array( $this, 'handle_return' ) );
	}

	/**
	 * Where WooCommerce → Payments → Manage goes: the credentials, not just the title.
	 */
	public function get_settings_url(): string {
		return Settings_Page::section_url( 'stripe' );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled' => array(
				'title'   => __( 'Enable/Disable', 'submex' ),
				'type'    => 'checkbox',
				'label'   => __( 'Offer card payments for subscription purchases', 'submex' ),
				'default' => 'no',
			),
		);
	}

	public function is_available(): bool {
		if ( ! $this->client->is_configured() ) {
			return false;
		}

		// Paying an existing order, such as a declined renewal, has nothing to do with what is in the cart.
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			// Switched off for new sign-ups, a renewal the saved card could not pay still needs a way to be paid.
			return ( 'yes' === $this->enabled || $this->paying_renewal() ) && $this->is_enabled_for_order_pay();
		}

		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		// Deliberately the cart, not is_checkout(): the block checkout asks over the Store
		// API, where is_checkout() is false, and the answer there has to be the same one
		// the classic checkout gets or the gateway appears for carts it cannot serve.
		$cart = function_exists( 'WC' ) && WC() ? WC()->cart : null;

		if ( ! $cart || $cart->is_empty() ) {
			return parent::is_available();
		}

		return Subscription_Product::cart_has_subscription() && parent::is_available();
	}

	private function paying_renewal(): bool {
		global $wp;
		$order = wc_get_order( absint( $wp->query_vars['order-pay'] ?? 0 ) );

		return $order instanceof \WC_Order && 'submex_renewal' === $order->get_created_via();
	}

	/**
	 * parent::is_available() without the enabled flag, which paying_renewal() may override.
	 */
	private function is_enabled_for_order_pay(): bool {
		$enabled       = $this->enabled;
		$this->enabled = 'yes';
		$available     = parent::is_available();
		$this->enabled = $enabled;

		return $available;
	}

	/**
	 * @param int $order_id
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return array( 'result' => 'failure' );
		}

		$earlier = 'submex_renewal' === $order->get_created_via() ? $this->earlier_payment( $order ) : '';

		if ( 'paid' === $earlier ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		if ( 'wait' === $earlier ) {
			wc_add_notice( __( 'An earlier payment for this renewal may still be on its way from your bank, so we did not start another. Please check back later.', 'submex' ), 'error' );

			return array( 'result' => 'failure' );
		}

		$response = $this->client->post( '/v1/checkout/sessions', $this->session_args( $order ) );

		if ( ! $response['ok'] || empty( $response['body']['url'] ) ) {
			$order->add_order_note( sprintf( 'Stripe: %s', $response['error'] ) );
			Gateway_Refusals::note( self::ID, 'Stripe', $response, 'stripe' );
			wc_add_notice( __( 'We could not start the card payment. Please try again or use another method.', 'submex' ), 'error' );

			return array( 'result' => 'failure' );
		}

		Gateway_Refusals::clear( self::ID );

		$order->update_meta_data( '_submex_stripe_session', $response['body']['id'] );
		$order->update_meta_data( '_submex_stripe_session_at', time() );
		$order->save();

		// A customer who pays and closes the tab never comes back to say so, and Stripe sends no webhook here.
		self::schedule_session_check( $order->get_id(), 20 * MINUTE_IN_SECONDS );

		return array(
			'result'   => 'success',
			'redirect' => (string) $response['body']['url'],
		);
	}

	/**
	 * What became of the payment a renewal's last session took. Only the latest session is ever looked at,
	 * so a new one would hide a debit still clearing, and the renewal would be collected twice.
	 *
	 * @return string paid (now settled), wait (it may still arrive) or '' (nothing to wait for).
	 */
	private function earlier_payment( \WC_Order $order ): string {
		$session_id = (string) $order->get_meta( '_submex_stripe_session' );

		if ( '' === $session_id ) {
			return '';
		}

		$session = $this->client->get( '/v1/checkout/sessions/' . rawurlencode( $session_id ) . '?expand[]=payment_intent' );

		if ( ! $session['ok'] ) {
			return 404 === $session['status'] ? '' : 'wait';
		}

		if ( $this->session_is_settled( (array) $session['body'] ) ) {
			$this->complete_from_session( $order );
			return $order->is_paid() ? 'paid' : 'wait';
		}

		$intent = $session['body']['payment_intent'] ?? null;

		return is_array( $intent ) && 'processing' === ( $intent['status'] ?? '' ) ? 'wait' : '';
	}

	/**
	 * A trial with no sign-up fee costs nothing today, and Stripe rejects a zero-amount
	 * payment. Setup mode stores the card without charging it, which is what a trial needs.
	 *
	 * @return array<string, mixed>
	 */
	private function session_args( \WC_Order $order ): array {
		$common = array(
			'customer_email'      => $order->get_billing_email(),
			// Stripe's default creates no customer, and a card without one cannot be charged again.
			'customer_creation'   => 'always',
			'client_reference_id' => (string) $order->get_id(),
			'success_url'         => $this->return_url( $order, 'success' ),
			'cancel_url'          => $this->return_url( $order, 'cancel' ),
			'metadata'            => array( 'submex_order' => (string) $order->get_id() ),
		);

		$amount = Stripe_Gateway::stripe_amount( $order->get_total(), $order->get_currency() );

		if ( $amount <= 0 ) {
			return $common + array(
				'mode'              => 'setup',
				'currency'          => strtolower( $order->get_currency() ),
				'setup_intent_data' => array( 'metadata' => array( 'submex_order' => (string) $order->get_id() ) ),
			);
		}

		return $common + array(
			'mode'                => 'payment',
			// Keep the card on file so renewals can be charged off-session later.
			'payment_intent_data' => array(
				'setup_future_usage' => 'off_session',
				'metadata'           => array( 'submex_order' => (string) $order->get_id() ),
			),
			'line_items'          => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( $order->get_currency() ),
						'unit_amount'  => $amount,
						'product_data' => array(
							'name' => sprintf(
								/* translators: %s: order number */
								__( 'Order %s', 'submex' ),
								$order->get_order_number()
							),
						),
					),
				),
			),
		);
	}

	public function handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Stripe controls this redirect; the HMAC below is the check.
		$order_id = absint( $_GET['order_id'] ?? 0 );
		$result   = sanitize_key( $_GET['submex_result'] ?? '' );
		$token    = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof \WC_Order || ! hash_equals( $this->return_token( $order ), $token ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		if ( 'success' !== $result && 'submex_renewal' === $order->get_created_via() ) {
			wc_add_notice( __( 'The card payment was cancelled, so this renewal is still unpaid.', 'submex' ), 'notice' );
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
		}

		if ( 'success' !== $result ) {
			wc_add_notice( __( 'The card payment was cancelled, so no subscription was started.', 'submex' ), 'notice' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		$this->complete_from_session( $order );

		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
	}

	/**
	 * Confirm with Stripe and capture the saved payment method for future renewals.
	 */
	public function complete_from_session( \WC_Order $order ): void {
		$session_id = (string) $order->get_meta( '_submex_stripe_session' );

		if ( '' === $session_id ) {
			return;
		}

		$session = $this->client->get( '/v1/checkout/sessions/' . rawurlencode( $session_id ) . '?expand[]=payment_intent&expand[]=setup_intent' );

		if ( ! $session['ok'] || ! $this->session_is_settled( $session['body'] ?? array() ) ) {
			if ( 'submex_renewal' === $order->get_created_via() ) {
				$this->await_renewal_payment( $order, $session_id, $session['ok'] ? (array) $session['body'] : array() );
				return;
			}

			$order->update_status( 'on-hold', __( 'Waiting for Stripe to confirm the payment.', 'submex' ) );
			return;
		}

		// Setup mode has no payment intent; the card lives on the setup intent instead.
		$intent   = $session['body']['payment_intent'] ?? $session['body']['setup_intent'] ?? array();
		$customer = (string) ( $session['body']['customer'] ?? '' );
		$method   = (string) ( $intent['payment_method'] ?? '' );

		// The recurring adapter charges these later; without them renewals cannot happen.
		$order->update_meta_data( Stripe_Gateway::META_CUSTOMER, $customer );
		$order->update_meta_data( Stripe_Gateway::META_METHOD, $method );
		$order->save();

		// Read first: the mandate may replace the customer, and paying the order settles the slot.
		$key     = $this->unanswered_key( $order );
		$charged = $this->charged_customer( $order );

		$this->attach_mandate( $order );

		$reference = (string) ( $intent['id'] ?? $session_id );

		// A retry charged it off-session while the customer was at Stripe; the same payment seen again is a revisited return link.
		if ( $order->is_paid() || $order->has_status( 'refunded' ) ) {
			// A setup session saves the card and takes no money.
			if ( 'setup' !== ( $session['body']['mode'] ?? '' ) && $order->get_transaction_id() !== $reference ) {
				$this->flag_second_capture( $order, $reference );
			}
			return;
		}

		// Once paid, nothing else asks about a charge that got no answer. Queued first, in case a listener fails.
		if ( '' !== $key ) {
			self::watch_charge( $order, $key, $reference, $charged );
		}

		$order->payment_complete( $reference );
	}

	/**
	 * Look up later an automatic charge that got no answer, for a renewal the customer has paid at Stripe.
	 */
	public static function watch_charge( \WC_Order $order, string $key, string $reference, string $customer ): void {
		// Answered: it asked the customer to confirm, so it took nothing.
		if ( $key === (string) $order->get_meta( \Submex\Billing\Renewal_Processor::META_ACTION_KEY ) ) {
			return;
		}

		// A charge sent before its customer was kept.
		if ( '' !== $customer && '' === (string) $order->get_meta( Stripe_Gateway::META_CHARGED ) ) {
			$order->update_meta_data( Stripe_Gateway::META_CHARGED, $customer );
			$order->save_meta_data();
		}

		self::schedule_charge_check( $order->get_id(), $key, $reference, time(), 10 * MINUTE_IN_SECONDS );
	}

	private function charged_customer( \WC_Order $order ): string {
		$subscription = wc_get_order( (int) $order->get_meta( '_submex_subscription_id' ) );

		return $subscription instanceof \Submex\Domain\Subscription ? (string) $subscription->get_meta( Stripe_Gateway::META_CUSTOMER ) : '';
	}

	/**
	 * Whether the automatic charge for a renewal landed after all, though the customer paid it at Stripe.
	 *
	 * Asked a while after the payment, and twice more within a day or so if Stripe shows nothing: its search can run behind.
	 *
	 * @param int|string $order_id
	 * @param string     $key       The idempotency key the charge was sent under.
	 * @param string     $reference The customer's own payment.
	 * @param int|string $since     When the order was paid.
	 */
	public function check_charge( $order_id, $key, $reference, $since ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$created            = $order->get_date_created();
		[ $state, $charge ] = ( new Stripe_Gateway( $this->client ) )->charge_sent_as( (string) $key, (string) $order->get_meta( Stripe_Gateway::META_CHARGED ), $created ? $created->getTimestamp() - DAY_IN_SECONDS : 0 );

		if ( 'refused' === $state || $charge === $reference ) {
			return;
		}

		$paid_by = (string) $order->get_transaction_id();
		$other   = (string) $reference;

		// The customer's debit failed, so this charge is at most the only payment, unless a later one paid the order.
		// Unpaid, the debit's own check (Stripe_Gateway::check_intent()) settles the renewal with it.
		if ( in_array( $this->payment_status( $other ), array( 'requires_payment_method', 'canceled' ), true ) ) {
			if ( ! $order->is_paid() || ( '' !== $charge && $paid_by === $charge ) || in_array( $paid_by, array( '', $other ), true ) ) {
				return;
			}

			$other = $paid_by;
		}

		$age  = time() - (int) $since;
		$wait = match ( $state ) {
			'none'     => $age < HOUR_IN_SECONDS ? HOUR_IN_SECONDS : ( $age < DAY_IN_SECONDS ? DAY_IN_SECONDS : 0 ),
			'clearing' => $age < 30 * DAY_IN_SECONDS ? DAY_IN_SECONDS : 0,
			'unknown'  => $age < 2 * DAY_IN_SECONDS ? HOUR_IN_SECONDS : 0,
			default    => 0,
		};

		if ( $wait ) {
			self::schedule_charge_check( $order->get_id(), (string) $key, (string) $reference, (int) $since, $wait );
			return;
		}

		if ( 'none' === $state ) {
			return;
		}

		if ( 'landed' !== $state ) {
			/* translators: %s: payment reference of the customer's own payment */
			$message = sprintf( __( 'The customer paid this renewal at Stripe (%s). An automatic charge had been sent for it too, and Stripe could not say whether that went through. Look for both in Stripe, and refund one if the customer paid twice.', 'submex' ), $other );
		} elseif ( $order->is_paid() ) {
			/* translators: 1: payment reference of the automatic charge, 2: payment reference of the customer's own payment */
			$message = sprintf( __( 'This renewal was paid twice: the automatic charge (%1$s) went through after all, and the customer also paid it at Stripe (%2$s). Refund one of them in Stripe.', 'submex' ), $charge, $other );
		} else {
			/* translators: 1: payment reference of the automatic charge, 2: payment reference of the customer's own payment */
			$message = sprintf( __( 'This renewal may be paid twice: the automatic charge (%1$s) went through after all, and the customer also paid it at Stripe (%2$s), which may still be clearing. Check both in Stripe, then cancel or refund one. If the customer\'s payment fails, the automatic charge pays this renewal, unless you refunded it in full.', 'submex' ), $charge, $other );
		}

		$this->report_paid_twice( $order, $other, 'landed' === $state ? $charge : '', $message );
	}

	private static function schedule_charge_check( int $order_id, string $key, string $reference, int $since, int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::ACTION_CHECK_CHARGE, compact( 'order_id', 'key', 'reference', 'since' ), \Submex\Billing\Renewal_Scheduler::GROUP );
		}
	}

	/**
	 * Note a second payment on the order and in the history, and list the renewal as needing attention.
	 */
	private function report_paid_twice( \WC_Order $order, string $reference, string $other, string $message ): void {
		$held = array_values( array_filter( array( $reference, $other ), fn( string $payment ): bool => '' !== $payment && ! $this->was_refunded( $order, $payment ) ) );

		// Both given back, or one while the renewal stands: somebody has put it right already, and another refund would leave it unpaid.
		if ( '' !== $other && ( ! $held || ( 1 === count( $held ) && ! $order->has_status( 'refunded' ) ) ) ) {
			return;
		}

		if ( '' !== $other && $order->has_status( 'refunded' ) ) {
			/* translators: %s: one or two payment references */
			$message = sprintf( __( 'This renewal order is refunded, but Stripe took more than one payment for it and still holds %s. If you meant to give the whole renewal back, refund that in Stripe too. If you only refunded the duplicate, keep it.', 'submex' ), implode( ', ', $held ) );
		}

		$second = \Submex\Plugin::instance()->get( 'second_payments' );

		if ( 'submex_renewal' === $order->get_created_via() && $second instanceof \Submex\Billing\Second_Payments && ! $second->add( $order, $reference, $other ) ) {
			return;
		}

		$order->add_order_note( $message );
		$this->log_second_payment( $order, $message, $reference, true );
	}

	/**
	 * Whether a payment for this order has been given back in full. It stays "succeeded" at Stripe either way.
	 */
	private function was_refunded( \WC_Order $order, string $reference ): bool {
		if ( ! str_starts_with( $reference, 'pi_' ) ) {
			return false;
		}

		return true === ( new Stripe_Gateway( $this->client ) )->refunded_in_full( $order, $reference );
	}

	private function log_second_payment( \WC_Order $order, string $message, string $reference, bool $refund ): void {
		$activity     = \Submex\Plugin::instance()->get( 'activity' );
		$subscription = (int) $order->get_meta( '_submex_subscription_id' );

		if ( $subscription && $activity instanceof \Submex\Data\Activity_Repository ) {
			$activity->log(
				$subscription,
				\Submex\Data\Activity_Repository::TYPE_CHARGE_ATTEMPT,
				$message,
				array(
					'reference' => $reference,
					'refund'    => $refund,
				)
			);
		}
	}

	/**
	 * A renewal whose pay-page payment is not money yet: on hold while it may still arrive, failed once it cannot.
	 *
	 * The renewal run leaves an order on hold without a confirmation link alone, so the link comes off
	 * while a bank debit clears, and the order must leave on-hold when the debit fails.
	 *
	 * @param array<string, mixed> $body The session with its payment intent expanded; empty when Stripe could not be asked.
	 */
	private function await_renewal_payment( \WC_Order $order, string $session_id, array $body ): void {
		if ( ! $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) || $session_id === (string) $order->get_meta( self::META_CLOSED ) ) {
			return;
		}

		if ( $this->session_is_dead( $body ) ) {
			$this->fail_awaited_payment( $order, $session_id );
			return;
		}

		$link = (string) $order->get_meta( '_submex_action_url' );

		// On hold with no link: already waiting for this payment, or for an automatic charge this session must not settle.
		if ( $order->has_status( 'on-hold' ) && '' === $link ) {
			return;
		}

		// Until Stripe says they paid, a customer asked to confirm can still use the link.
		if ( '' === $link || 'complete' === ( $body['status'] ?? '' ) ) {
			$order->delete_meta_data( '_submex_action_url' );
			$order->update_meta_data( self::META_LINK, $link );
			$order->update_meta_data( self::META_WAITING, $session_id );
			$order->save();
		}

		$order->update_status( 'on-hold', __( 'Waiting for Stripe to confirm the payment.', 'submex' ) );
	}

	/**
	 * Something else failed the order while it waited for a session: the store, or its "It wasn't paid".
	 *
	 * The session neither puts the order back on hold, which would stop the retry, nor fails it later, when it
	 * may be on hold for the charge that followed. A debit still clearing is not collected twice, because the
	 * renewal charge looks at the session first.
	 *
	 * @param int|string $order_id
	 */
	public static function on_failed( $order_id ): void {
		$order      = wc_get_order( (int) $order_id );
		$session_id = $order instanceof \WC_Order ? (string) $order->get_meta( self::META_WAITING ) : '';

		if ( '' === $session_id ) {
			return;
		}

		$order->update_meta_data( self::META_CLOSED, $session_id );
		$order->delete_meta_data( self::META_WAITING );
		$order->delete_meta_data( self::META_LINK );
		$order->save();
	}

	private function fail_awaited_payment( \WC_Order $order, string $session_id ): void {
		if ( ! $order->has_status( 'on-hold' ) || $session_id !== (string) $order->get_meta( self::META_WAITING ) ) {
			return;
		}

		$link = (string) $order->get_meta( self::META_LINK );

		$order->delete_meta_data( self::META_WAITING );
		$order->delete_meta_data( self::META_LINK );

		// The renewal run passes over an order on hold, so whatever follows it must leave that status.
		$order->update_status( 'failed', __( 'The payment made on the pay page did not go through.', 'submex' ) );

		$subscription = wc_get_order( (int) $order->get_meta( '_submex_subscription_id' ) );
		$slots        = \Submex\Plugin::instance()->get( 'charge_slots' );
		$slot         = $subscription instanceof \Submex\Domain\Subscription && $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->latest_unsettled( $subscription->get_id() ) : null;

		// An active subscription is charged by its next run (a payment made early, on its own date), and a slot
		// already failed has had its decline. Only one on hold for a confirmation has nothing left to move it.
		if ( '' === $link || ! $slot || (int) $slot->renewal_order_id !== $order->get_id() || \Submex\Data\Charge_Slot_Repository::STATE_CHARGING !== $slot->state || \Submex\Domain\Subscription_Status::OnHold !== $subscription->get_status_enum() ) {
			return;
		}

		// Its deadline did nothing while the link was off: count the confirmation as missed now.
		$order->update_meta_data( '_submex_action_url', $link );
		$order->save();

		do_action( \Submex\Billing\Renewal_Processor::ACTION_LAPSE, $order->get_id() );
	}

	/**
	 * Whether a session can no longer bring in money: it expired unpaid, or its bank debit failed.
	 *
	 * @param array<string, mixed> $body
	 */
	private function session_is_dead( array $body ): bool {
		$status = (string) ( $body['status'] ?? '' );
		$intent = is_array( $body['payment_intent'] ?? null ) ? (string) ( $body['payment_intent']['status'] ?? '' ) : '';

		return 'expired' === $status || ( 'complete' === $status && in_array( $intent, array( 'requires_payment_method', 'canceled' ), true ) );
	}

	/**
	 * Settle a Checkout payment the customer never returned from, until its session closes.
	 *
	 * Also watched once an automatic charge has paid the order: the customer can still pay the open session.
	 *
	 * @param int|string $order_id
	 */
	public function check_session( $order_id ): void {
		$order      = wc_get_order( (int) $order_id );
		$session_id = $order instanceof \WC_Order ? (string) $order->get_meta( '_submex_stripe_session' ) : '';

		if ( '' === $session_id || ( $order->is_paid() && ! $this->charge_was_sent( $order ) ) ) {
			return;
		}

		$session = $this->client->get( '/v1/checkout/sessions/' . rawurlencode( $session_id ) . '?expand[]=payment_intent' );
		$body    = $session['ok'] ? (array) $session['body'] : array();

		if ( $body && $this->session_is_settled( $body ) ) {
			$reference = (string) ( $body['payment_intent']['id'] ?? $session_id );

			// Only the money is looked at: the customer may have changed their card since.
			if ( ! $order->is_paid() && ! $order->has_status( 'refunded' ) ) {
				$this->complete_from_session( $order );
			} elseif ( 'setup' !== ( $body['mode'] ?? '' ) && $order->get_transaction_id() !== $reference ) {
				$this->flag_second_capture( $order, $reference );
			}
			return;
		}

		$state = $body ? (string) ( $body['status'] ?? '' ) : 'unknown';

		if ( 'submex_renewal' === $order->get_created_via() && in_array( $state, array( 'complete', 'expired' ), true ) ) {
			$this->await_renewal_payment( $order, $session_id, $body );
		}

		if ( $this->session_is_dead( $body ) ) {
			return;
		}

		// An open session can be paid until Stripe closes it a day on; a bank debit can take a fortnight, and a failed lookup proves nothing.
		$age   = time() - (int) $order->get_meta( '_submex_stripe_session_at' );
		$until = 'open' === $state ? 2 * DAY_IN_SECONDS : 30 * DAY_IN_SECONDS;

		if ( $age < $until ) {
			self::schedule_session_check( $order->get_id(), HOUR_IN_SECONDS );
		}
	}

	private static function schedule_session_check( int $order_id, int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::ACTION_CHECK_SESSION, array( 'order_id' => $order_id ), \Submex\Billing\Renewal_Scheduler::GROUP );
		}
	}

	/**
	 * @param int        $order_id
	 * @param float|null $amount
	 * @param string     $reason
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order  = wc_get_order( $order_id );
		$intent = $order instanceof \WC_Order ? (string) $order->get_transaction_id() : '';

		if ( ! str_starts_with( $intent, 'pi_' ) ) {
			return new \WP_Error( 'submex_stripe_refund', __( 'This order has no Stripe payment to refund.', 'submex' ) );
		}

		$params = array(
			'payment_intent' => $intent,
			'metadata'       => array( 'submex_order' => (string) $order->get_id() ),
		);

		if ( null !== $amount ) {
			$params['amount'] = Stripe_Gateway::stripe_amount( $amount, $order->get_currency() );
		}

		// WooCommerce records the refund before asking the gateway, so the newest one is this one.
		$refunds  = $order->get_refunds();
		$response = $this->client->post( '/v1/refunds', $params, 'submex_refund_' . ( $refunds ? $refunds[0]->get_id() : $order->get_id() . '_' . time() ) );

		if ( ! $response['ok'] ) {
			return new \WP_Error( 'submex_stripe_refund', $response['error'] );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: refund amount, 2: Stripe refund ID */
				__( 'Refunded %1$s through Stripe (%2$s).', 'submex' ),
				wc_price( (float) ( $amount ?? $order->get_total() ), array( 'currency' => $order->get_currency() ) ),
				(string) ( $response['body']['id'] ?? '' )
			)
		);

		return true;
	}

	/**
	 * Stripe took a payment for an order that was already paid.
	 *
	 * An order the store marked paid has no payment recorded, so this may be the only money it got.
	 */
	private function flag_second_capture( \WC_Order $order, string $reference ): void {
		// Stripe was asked since the order was read; a renewal run may have recorded its own payment meanwhile.
		clean_post_cache( $order->get_id() );
		wp_cache_delete( $order->get_id(), 'orders' );
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
		}

		$order    = wc_get_order( $order->get_id() );
		$recorded = $order instanceof \WC_Order ? (string) $order->get_transaction_id() : $reference;

		if ( $recorded === $reference || $reference === (string) $order->get_meta( self::META_EXTRA ) ) {
			return;
		}

		$status = $this->payment_status( $recorded );

		if ( '' !== $recorded && ! in_array( $status, array( 'requires_payment_method', 'canceled' ), true ) ) {
			$message = 'processing' === $status
				? sprintf( 'Stripe took payment %1$s for order #%2$s, while payment %3$s recorded on it is still clearing. If both go through, refund one in Stripe.', $reference, $order->get_order_number(), $recorded )
				: sprintf( 'Stripe took a second payment (%1$s) for order #%2$s, which was already paid. Refund it in Stripe.', $reference, $order->get_order_number() );

			$this->report_paid_twice( $order, $recorded, $reference, $message );
			return;
		}

		$check = true;
		$key   = $this->unanswered_key( $order );

		if ( '' !== $key ) {
			$message = sprintf( 'Stripe took payment %1$s for order #%2$s, which had been marked paid. An automatic charge was sent for the same renewal, so the customer may have paid twice. Look for both in Stripe, and refund one if both went through.', $reference, $order->get_order_number() );
		} elseif ( self::ID !== $order->get_payment_method() ) {
			$message = sprintf( 'Stripe took payment %1$s for order #%2$s, which is marked paid by another method (%3$s). If that payment arrived too, refund one of them.', $reference, $order->get_order_number(), $order->get_payment_method_title() ?: $order->get_payment_method() ?: 'none' );
		} else {
			$check   = false;
			$message = sprintf( 'Stripe took payment %1$s for order #%2$s, which had been marked paid with no successful payment recorded. Refund it only if the customer also paid another way.', $reference, $order->get_order_number() );
		}

		// Recorded, it can be refunded from the order, and a later payment is seen as the second.
		if ( self::ID === $order->get_payment_method() ) {
			$order->set_transaction_id( $reference );
		} else {
			$order->update_meta_data( self::META_EXTRA, $reference );
		}
		$order->save();

		$order->add_order_note( $message );
		$this->log_second_payment( $order, $message, $reference, $check );

		if ( '' !== $key ) {
			self::watch_charge( $order, $key, $reference, $this->charged_customer( $order ) );
		}
	}

	/**
	 * Where the payment an order has recorded stands: a bank debit leaves its reference behind when it fails.
	 */
	private function payment_status( string $reference ): string {
		if ( ! str_starts_with( $reference, 'pi_' ) ) {
			return '';
		}

		$intent = $this->client->get( '/v1/payment_intents/' . rawurlencode( $reference ) );

		return $intent['ok'] ? (string) ( $intent['body']['status'] ?? '' ) : '';
	}

	/**
	 * Whether an automatic charge for this renewal was sent and not declined: marking the order paid never asks what became of it.
	 */
	private function charge_was_sent( \WC_Order $order ): bool {
		$slot = $this->slot_for( $order );

		return $slot && \Submex\Data\Charge_Slot_Repository::was_sent( $slot );
	}

	/**
	 * The idempotency key of an automatic charge for this renewal that was, or may have been, sent and was not declined; else ''.
	 */
	private function unanswered_key( \WC_Order $order ): string {
		$slots = \Submex\Plugin::instance()->get( 'charge_slots' );
		$slot  = $this->slot_for( $order );

		// Charging or pending with no send time: sent before that was recorded.
		$sent = $slot && ( \Submex\Data\Charge_Slot_Repository::was_sent( $slot ) || in_array( $slot->state, array( \Submex\Data\Charge_Slot_Repository::STATE_CHARGING, \Submex\Data\Charge_Slot_Repository::STATE_PENDING ), true ) );

		$key = $sent && $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->idempotency_key( $slot ) : '';

		// Answered: the customer was asked to confirm, so it took nothing.
		return $key === (string) $order->get_meta( \Submex\Billing\Renewal_Processor::META_ACTION_KEY ) ? '' : $key;
	}

	private function slot_for( \WC_Order $order ): ?object {
		$slots = 'submex_renewal' === $order->get_created_via() ? \Submex\Plugin::instance()->get( 'charge_slots' ) : null;
		$slot  = $slots instanceof \Submex\Data\Charge_Slot_Repository ? $slots->find( (int) $order->get_meta( '_submex_subscription_id' ), (int) $order->get_meta( '_submex_period_index' ) ) : null;

		return $slot && (int) $slot->renewal_order_id === $order->get_id() ? $slot : null;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function session_is_settled( array $body ): bool {
		if ( 'setup' === ( $body['mode'] ?? '' ) ) {
			return 'complete' === ( $body['status'] ?? '' );
		}

		return 'paid' === ( $body['payment_status'] ?? '' );
	}

	private function attach_mandate( \WC_Order $order ): void {
		$id = (int) $order->get_meta( '_submex_subscription_id' );

		if ( ! $id ) {
			return;
		}

		$subscription = wc_get_order( $id );

		if ( ! $subscription instanceof \Submex\Domain\Subscription ) {
			return;
		}

		$result = ( new Stripe_Gateway( $this->client ) )->create_mandate( $subscription, $order );

		if ( ! $result->is_success() ) {
			$order->add_order_note( sprintf( 'Stripe: could not store the card for renewals — %s', $result->describe() ) );
		}
	}

	private function return_url( \WC_Order $order, string $result ): string {
		return add_query_arg(
			array(
				'order_id'      => $order->get_id(),
				'submex_result' => $result,
				'token'         => $this->return_token( $order ),
			),
			WC()->api_request_url( self::ID . '_return' )
		);
	}

	private function return_token( \WC_Order $order ): string {
		return hash_hmac( 'sha256', 'submex_stripe_return_' . $order->get_id() . $order->get_order_key(), wp_salt( 'auth' ) );
	}
}
