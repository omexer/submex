<?php

namespace Submex\Billing;

use Submex\Admin\Menu;
use Submex\Admin\Notice_Dismissals;
use Submex\Admin\Notices;
use Submex\Admin\Settings_Page;
use Submex\Data\Charge_Slot_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renewals needing attention: charges whose outcome the gateway never told us, left charging for hours.
 *
 * Submex cannot settle these itself without risking a second charge or a lost one, so the
 * merchant checks the payment at the provider and records what happened: "It was paid"
 * records the payment, "It wasn't paid" releases the attempt to be sent again under the
 * same idempotency key.
 */
class Unresolved_Charges {

	public const ACTION = 'submex_unresolved_charge';

	public const NOTICE = 'submex-unresolved-charges';

	public const FROM_SUBMEX = 'submex';

	public function __construct(
		private readonly Charge_Slot_Repository $slots,
		private readonly Renewal_Processor $processor,
		private readonly Second_Payments $second
	) {}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * How long a charge may stay unknown before a person is asked. Retries and webhooks settle
	 * most within minutes; a warning that clears itself teaches merchants to ignore it.
	 */
	public static function hours(): int {
		return max( 1, (int) apply_filters( 'submex_unresolved_charge_hours', 24 ) );
	}

	/**
	 * @return object[] Slots charging for longer than hours(), oldest first. A renewal waiting for its
	 *                  customer to confirm the payment is not unknown: it lapses on its own deadline.
	 */
	public function slots(): array {
		return array_values( array_filter( $this->slots->stuck_charging( self::hours() * 60 ), array( self::class, 'is_unknown' ) ) );
	}

	public static function is_unknown( object $slot ): bool {
		$order = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

		return ! ( $order instanceof \WC_Order && ! $order->is_paid() && '' !== (string) $order->get_meta( '_submex_action_url' ) );
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below, before anything is read for use.
		$id     = absint( $_GET['subscription'] ?? 0 );
		$period = absint( $_GET['period'] ?? 0 );
		$paid   = ! empty( $_GET['paid'] );
		$from   = sanitize_key( wp_unslash( $_GET['from'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! current_user_can( Menu::CAPABILITY ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), self::nonce_action( $id, $period, $paid ) ) ) {
			wp_die( esc_html__( 'That request could not be verified.', 'submex' ) );
		}

		$done = $this->processor->resolve_unknown( $id, $period, $paid );

		wp_safe_redirect(
			add_query_arg(
				array(
					'submex_unresolved'     => $done ? ( $paid ? 'paid' : 'released' ) : 'unchanged',
					'submex_unresolved_sub' => $id,
				),
				self::list_url( $from )
			) . '#' . self::NOTICE
		);
		exit;
	}

	public static function url( object $slot, bool $paid, string $from = '' ): string {
		$id     = (int) $slot->subscription_id;
		$period = (int) $slot->period_index;

		return wp_nonce_url(
			add_query_arg(
				array(
					'action'       => self::ACTION,
					'subscription' => $id,
					'period'       => $period,
					'paid'         => $paid ? 1 : 0,
					'from'         => self::FROM_SUBMEX === $from ? self::FROM_SUBMEX : 'woocommerce',
				),
				admin_url( 'admin-post.php' )
			),
			self::nonce_action( $id, $period, $paid )
		);
	}

	/**
	 * The list lives on both settings screens' Health section; each action comes back to it.
	 */
	public static function list_url( string $from = self::FROM_SUBMEX ): string {
		return self::FROM_SUBMEX === $from
			? Settings_Page::section_url()
			: add_query_arg(
				array(
					'page' => 'wc-settings',
					'tab'  => 'submex',
				),
				admin_url( 'admin.php' )
			);
	}

	public function notice(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Notices::in_context( true ) ) {
			return;
		}

		$count = count( $this->slots() );

		if ( ! Notice_Dismissals::shows( self::NOTICE, $count ) ) {
			return;
		}

		printf(
			'<div class="%s"><p>%s</p><p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p></div>',
			esc_attr( Notices::important( 'warning' ) ),
			esc_html(
				sprintf(
					/* translators: 1: number of renewals, 2: number of hours */
					_n(
						'Submex: %1$d renewal charge has had no answer from its payment provider for more than %2$d hours, so that renewal is stuck. Check the payment at the provider and record whether it was paid.',
						'Submex: %1$d renewal charges have had no answer from their payment providers for more than %2$d hours, so those renewals are stuck. Check the payments at the providers and record whether each was paid.',
						$count,
						'submex'
					),
					$count,
					self::hours()
				)
			),
			esc_url( self::list_url() . '#' . self::NOTICE ),
			esc_html__( 'Review renewals needing attention', 'submex' ),
			esc_url( Notice_Dismissals::url( self::NOTICE, $count ) ),
			esc_html__( 'Dismiss', 'submex' )
		);
	}

	/**
	 * The list as a settings row: each charge, how long it has been unknown, and the two actions.
	 */
	public function render_list(): void {
		$slots = $this->slots();
		$twice = $this->second->orders();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only; the action itself was verified.
		$result = sanitize_key( wp_unslash( $_GET['submex_unresolved'] ?? '' ) );
		$sub    = absint( $_GET['submex_unresolved_sub'] ?? 0 );
		$from   = Settings_Page::SLUG === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ? self::FROM_SUBMEX : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $slots && ! $twice && '' === $result ) {
			return;
		}

		printf(
			'<tr valign="top" id="%s"><th scope="row" class="titledesc">%s</th><td class="forminp">',
			esc_attr( self::NOTICE ),
			esc_html__( 'Renewals needing attention', 'submex' )
		);

		$messages = array(
			/* translators: %d: subscription number */
			'paid'      => __( 'Subscription #%d: the renewal is recorded as paid.', 'submex' ),
			/* translators: %d: subscription number */
			'released'  => __( 'Subscription #%d: the charge is released. The next attempt asks the payment provider once more, then sends it again. If the subscription is on hold, that is its next retry, if it has one; until then the customer can pay the renewal order.', 'submex' ),
			/* translators: %d: subscription number */
			'handled'   => __( 'Subscription #%d: the second payment is marked as dealt with.', 'submex' ),
			/* translators: %d: subscription number */
			'gone'      => __( 'Subscription #%d: that renewal was already taken off the list.', 'submex' ),
			/* translators: %d: subscription number */
			'unchanged' => __( 'Subscription #%d was not changed: its charge was settled meanwhile, or a renewal was running. Check the list again.', 'submex' ),
		);

		if ( isset( $messages[ $result ] ) ) {
			echo '<p><strong>' . esc_html( sprintf( $messages[ $result ], $sub ) ) . '</strong></p>';
		}

		if ( $slots ) {
			echo '<p class="description">' . esc_html__( 'Submex sent these renewal charges but never got an answer, and the payment provider cannot be asked again safely. Find each payment in the provider\'s dashboard (search by the renewal order number or the date sent), then record what you found. "It wasn\'t paid" asks the provider once more and then sends the charge again. Many providers forget a request after a day or so, so if the payment did go through, sending it again can charge the customer twice: check carefully first.', 'submex' ) . '</p>';

			printf(
				'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th></th></tr></thead><tbody>',
				esc_html__( 'Renewal', 'submex' ),
				esc_html__( 'Customer', 'submex' ),
				esc_html__( 'Sent', 'submex' )
			);

			foreach ( $slots as $slot ) {
				$subscription = wc_get_order( (int) $slot->subscription_id );
				$order        = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;

				// Listed with its order on hold: the customer has paid on the pay page, or confirmed, and it has not arrived.
				$clearing = $order instanceof \WC_Order && $order->has_status( 'on-hold' )
					? __( 'The customer also paid this renewal on its pay page, and that payment may still be clearing. Choose "It wasn\'t paid" only if the provider shows neither payment as paid or pending.', 'submex' )
					: '';

				printf(
					'<tr><td>%s%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s" onclick="return confirm(%s)">%s</a> <a class="button" href="%s" onclick="return confirm(%s)">%s</a></td></tr>',
					wp_kses( self::item( $slot ), array( 'a' => array( 'href' => true ) ) ),
					'' !== $clearing ? '<br><strong>' . esc_html( $clearing ) . '</strong>' : '',
					esc_html( $subscription instanceof \WC_Order ? (string) $subscription->get_billing_email() : '' ),
					esc_html( Charge_Slot_Repository::sent_since( $slot ) . ' UTC' ),
					esc_url( self::url( $slot, true, $from ) ),
					esc_attr( (string) wp_json_encode( __( 'Record this renewal as paid? Do this only if you found the payment at the payment provider. Submex will not charge it again.', 'submex' ) ) ),
					esc_html__( 'It was paid', 'submex' ),
					esc_url( self::url( $slot, false, $from ) ),
					esc_attr( (string) wp_json_encode( __( 'Record that this charge was not paid? Submex will ask the payment provider once more and then charge it again. If the payment did go through, the customer may be charged twice.', 'submex' ) . ( '' !== $clearing ? ' ' . $clearing : '' ) ) ),
					esc_html__( 'It wasn\'t paid', 'submex' )
				);
			}

			echo '</tbody></table>';
		}

		if ( $twice ) {
			$this->second->render( $twice, $from );
		}

		echo '</td></tr>';
	}

	/**
	 * One charge as HTML: the subscription, the amount, how long it has been unknown, and the renewal order.
	 */
	public static function item( object $slot ): string {
		$subscription_id = (int) $slot->subscription_id;
		$order           = $slot->renewal_order_id ? wc_get_order( (int) $slot->renewal_order_id ) : null;
		$hours           = (int) floor( ( time() - (int) strtotime( Charge_Slot_Repository::sent_since( $slot ) . ' UTC' ) ) / HOUR_IN_SECONDS );
		$subscription    = sprintf(
			'<a href="%s">#%d</a>',
			esc_url( admin_url( 'admin.php?page=' . Menu::LIST_SLUG . '&subscription=' . $subscription_id ) ),
			$subscription_id
		);

		if ( ! $order instanceof \WC_Order ) {
			/* translators: 1: subscription number, 2: number of hours */
			return sprintf( esc_html( _n( 'Subscription %1$s, unknown for %2$d hour', 'Subscription %1$s, unknown for %2$d hours', $hours, 'submex' ) ), $subscription, $hours );
		}

		return sprintf(
			/* translators: 1: subscription number, 2: amount, 3: number of hours, 4: renewal order number */
			esc_html( _n( 'Subscription %1$s, %2$s, unknown for %3$d hour, renewal order %4$s', 'Subscription %1$s, %2$s, unknown for %3$d hours, renewal order %4$s', $hours, 'submex' ) ),
			$subscription,
			wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ),
			$hours,
			sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) )
		);
	}

	private static function nonce_action( int $subscription_id, int $period_index, bool $paid ): string {
		return self::ACTION . '_' . $subscription_id . '_' . $period_index . '_' . ( $paid ? 1 : 0 );
	}
}
