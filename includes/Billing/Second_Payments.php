<?php

namespace Submex\Billing;

use Submex\Admin\Menu;
use Submex\Admin\Notice_Dismissals;
use Submex\Admin\Notices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renewals the customer has paid twice, or may have, listed under Renewals needing attention until a
 * person has refunded one payment and says so. Submex never refunds on its own.
 *
 * Kept on the renewal order, so two at once cannot overwrite each other.
 */
class Second_Payments {

	public const ACTION = 'submex_second_payment';

	public const NOTICE = 'submex-second-payments';

	private const META = '_submex_second_payment';

	/** One row per pair already reported, kept once dealt with so the same two are not listed again. */
	private const META_SEEN = '_submex_second_payment_seen';

	private const LIMIT = 100;

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * List a renewal order as paid by both payments.
	 *
	 * @param string $other The second reference, or '' when the provider cannot say whether it was taken.
	 * @return bool False when these two were reported before.
	 */
	public function add( \WC_Order $order, string $reference, string $other ): bool {
		$pair = array( $reference, $other );
		sort( $pair );
		$pair = implode( '|', $pair );

		foreach ( $order->get_meta( self::META_SEEN, false ) as $seen ) {
			if ( $pair === (string) $seen->value ) {
				return false;
			}
		}

		$order->add_meta_data( self::META_SEEN, $pair );
		$order->update_meta_data( self::META, $reference . '|' . $other );
		$order->save_meta_data();

		return true;
	}

	/**
	 * Take a renewal off the list because one of these two payments turned out to have failed.
	 */
	public function withdraw( \WC_Order $order, string $reference, string $other ): void {
		if ( in_array( (string) $order->get_meta( self::META ), array( $reference . '|' . $other, $other . '|' . $reference, $reference . '|' ), true ) ) {
			$order->delete_meta_data( self::META );
			$order->save_meta_data();
		}
	}

	/**
	 * @return \WC_Order[] Oldest first.
	 */
	public function orders(): array {
		return array_values( array_filter( array_map( 'wc_get_order', $this->ids() ), static fn( $order ): bool => $order instanceof \WC_Order ) );
	}

	/**
	 * @return int[]
	 */
	private function ids(): array {
		global $wpdb;

		$hpos   = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table  = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$column = $hpos ? 'order_id' : 'post_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a meta query through wc_get_orders() is not reliable on every store.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s ORDER BY %i ASC LIMIT %d', $column, $table, self::META, $column, self::LIMIT ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * A person has dealt with it.
	 */
	public function resolve( int $order_id ): bool {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( self::META ) ) {
			return false;
		}

		$order->delete_meta_data( self::META );
		$order->save_meta_data();

		$user = wp_get_current_user();

		/* translators: %s: user login */
		$order->add_order_note( sprintf( __( 'Second payment marked as dealt with by %s.', 'submex' ), $user->exists() ? $user->user_login : 'unknown user' ) );

		return true;
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below, before anything is read for use.
		$id   = absint( $_GET['order'] ?? 0 );
		$from = sanitize_key( wp_unslash( $_GET['from'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! current_user_can( Menu::CAPABILITY ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), self::ACTION . '_' . $id ) ) {
			wp_die( esc_html__( 'That request could not be verified.', 'submex' ) );
		}

		$done  = $this->resolve( $id );
		$order = wc_get_order( $id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'submex_unresolved'     => $done ? 'handled' : 'gone',
					'submex_unresolved_sub' => $order instanceof \WC_Order ? (int) $order->get_meta( '_submex_subscription_id' ) : 0,
				),
				Unresolved_Charges::list_url( $from )
			) . '#' . Unresolved_Charges::NOTICE
		);
		exit;
	}

	public function notice(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Notices::in_context( true ) ) {
			return;
		}

		$ids     = $this->ids();
		$problem = Notice_Dismissals::problem_key( array_map( 'strval', $ids ) );

		if ( ! $ids || ! Notice_Dismissals::shows_problem( self::NOTICE, $problem ) ) {
			return;
		}

		printf(
			'<div class="%s"><p>%s</p><p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p></div>',
			esc_attr( Notices::important( 'warning' ) ),
			esc_html(
				sprintf(
					/* translators: %d: number of renewals */
					_n(
						'Submex: %d renewal may have been paid twice, by an automatic charge and by the customer. Check both payments at the provider and refund one.',
						'Submex: %d renewals may have been paid twice, by an automatic charge and by the customer. Check the payments at the provider and refund one for each.',
						count( $ids ),
						'submex'
					),
					count( $ids )
				)
			),
			esc_url( Unresolved_Charges::list_url() . '#' . Unresolved_Charges::NOTICE ),
			esc_html__( 'Review renewals needing attention', 'submex' ),
			esc_url( Notice_Dismissals::problem_url( self::NOTICE, $problem ) ),
			esc_html__( 'Dismiss', 'submex' )
		);
	}

	/**
	 * @param \WC_Order[] $orders
	 */
	public function render( array $orders, string $from ): void {
		echo '<p class="description">' . esc_html__( 'These renewals may have been paid twice: by an automatic charge, and by the customer. Find both payments in the provider\'s dashboard. If both went through, refund one there, then choose "Dealt with". Submex refunds nothing by itself.', 'submex' ) . '</p>';

		printf(
			'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th></th></tr></thead><tbody>',
			esc_html__( 'Renewal', 'submex' ),
			esc_html__( 'Customer', 'submex' ),
			esc_html__( 'Payments', 'submex' )
		);

		foreach ( $orders as $order ) {
			$references      = explode( '|', (string) $order->get_meta( self::META ), 2 );
			$subscription_id = (int) $order->get_meta( '_submex_subscription_id' );

			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s" onclick="return confirm(%s)">%s</a></td></tr>',
				wp_kses(
					sprintf(
						/* translators: 1: subscription number, 2: amount, 3: renewal order number */
						esc_html__( 'Subscription %1$s, %2$s, renewal order %3$s', 'submex' ),
						sprintf( '<a href="%s">#%d</a>', esc_url( admin_url( 'admin.php?page=' . Menu::LIST_SLUG . '&subscription=' . $subscription_id ) ), $subscription_id ),
						wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ),
						sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) )
					),
					array( 'a' => array( 'href' => true ) )
				),
				esc_html( (string) $order->get_billing_email() ),
				esc_html( $references[0] . ', ' . ( ( $references[1] ?? '' ) ?: __( 'automatic charge not confirmed', 'submex' ) ) ),
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action' => self::ACTION,
								'order'  => $order->get_id(),
								'from'   => Unresolved_Charges::FROM_SUBMEX === $from ? Unresolved_Charges::FROM_SUBMEX : 'woocommerce',
							),
							admin_url( 'admin-post.php' )
						),
						self::ACTION . '_' . $order->get_id()
					)
				),
				esc_attr( (string) wp_json_encode( __( 'Take this renewal off the list? Do this once you have refunded one payment, or found that only one went through.', 'submex' ) ) ),
				esc_html__( 'Dealt with', 'submex' )
			);
		}

		echo '</tbody></table>';
	}
}
