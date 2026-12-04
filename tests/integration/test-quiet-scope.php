<?php
/**
 * Inside Plugin::quietly() free's listeners send no email, queue no email, change no role
 * and call no integration; outside it they do. The scope nests and ends on an exception.
 *
 * @package Submex
 */

use Submex\Domain\Subscription;
use Submex\Domain\Subscription_Status;
use Submex\Emails\Mailer;
use Submex\Gateways\Test_Gateway;
use Submex\Integrations\Integration;
use Submex\Integrations\Integrations;
use Submex\Plugin;

require __DIR__ . '/bootstrap.php';

$snapshot = submex_test_site_snapshot();
$roles    = array(
	'submex_active_role'   => get_option( 'submex_active_role', null ),
	'submex_inactive_role' => get_option( 'submex_inactive_role', null ),
);
update_option( 'submex_active_role', 'subscriber' );
update_option( 'submex_inactive_role', 'customer' );

$product = submex_test_product();
$created = array();
$users   = array();

$customer = static function () use ( &$users ): WP_User {
	$id      = wp_insert_user(
		array(
			'user_login' => 'sb_quiet_' . wp_generate_password( 6, false, false ),
			'user_pass'  => wp_generate_password(),
			'user_email' => 'sb-quiet-' . wp_generate_password( 6, false, false ) . '@example.test',
			'role'       => 'customer',
		)
	);
	$users[] = (int) $id;
	return get_userdata( (int) $id );
};

$make = static function ( WP_User $user ) use ( $product, &$created ): Subscription {
	$s = new Subscription();
	$s->set_customer_id( $user->ID );
	$s->set_currency( get_woocommerce_currency() );
	$s->set_billing_period( 'month' );
	$s->set_billing_interval( 1 );
	$s->set_payment_method( Test_Gateway::ID );
	$s->set_address( array( 'first_name' => 'Quiet', 'email' => $user->user_email, 'country' => 'US' ), 'billing' );
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'Harness', 'product_id' => $product->get_id(), 'quantity' => 1, 'subtotal' => '20', 'total' => '20' ) );
	$s->add_item( $item );
	$s->set_next_payment( gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) );
	$s->calculate_totals( false );
	$s->save();
	$s->update_meta_data( '_submex_activated', 'yes' );
	$s->save();
	$created[] = $s->get_id();
	return $s;
};

$role_of = static fn( WP_User $user ): array => (array) get_userdata( $user->ID )->roles;

echo "\n1. The scope itself\n";
$check( 'not quiet outside a scope', ! Plugin::is_quiet() && ! submex_is_quiet() );
$inner  = null;
$after  = null;
$result = Plugin::quietly(
	static function () use ( &$inner, &$after ) {
		Plugin::quietly(
			static function () use ( &$inner ) {
				$inner = submex_is_quiet();
			}
		);
		$after = submex_is_quiet();
		return 'value';
	}
);
$check( 'quietly() returns the callback value', 'value' === $result );
$check( 'quiet inside, and still quiet after a nested scope ends', true === $inner && true === $after );
$check( 'not quiet once the outer scope ends', ! submex_is_quiet() );
try {
	Plugin::quietly(
		static function () {
			throw new RuntimeException( 'boom' );
		}
	);
} catch ( RuntimeException $e ) {
	unset( $e );
}
$check( 'not quiet after the callback throws', ! submex_is_quiet() );

echo "\n2. Mailer sends and queues nothing\n";
$sent = array();
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$sent ) {
		$sent[] = (string) ( $atts['subject'] ?? '' );
		return true;
	},
	10,
	2
);
$emails = WC()->mailer()->get_emails();
foreach ( array( 'Submex_Subscription_Started', 'Submex_Merchant_New_Subscription', 'Submex_Subscription_Cancelled', 'Submex_Merchant_Cancelled' ) as $key ) {
	if ( isset( $emails[ $key ] ) ) {
		add_filter( 'woocommerce_email_enabled_' . $emails[ $key ]->id, '__return_true' );
	}
}
$mailer  = Plugin::instance()->get( 'mailer' );
$mail_to = $make( $customer() );
Plugin::quietly(
	static function () use ( $mailer, $mail_to ) {
		$mailer->on_activated( $mail_to );
		$mailer->on_cancelled( $mail_to );
	}
);
$check( 'no email inside the scope', 0 === count( $sent ), $sent );
$mailer->on_activated( $mail_to );
$check( 'the same call outside the scope sends (the capture works)', count( $sent ) > 0, $sent );

// Only this test's own actions, matched on their args: other reactivation emails on the site are left alone.
$reactivated = static fn( int $id ): array => array_keys(
	array_filter(
		as_get_scheduled_actions( array( 'hook' => Mailer::ACTION_REACTIVATED, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ) ),
		static fn( $action ): bool => (int) ( $action->get_args()['subscription_id'] ?? 0 ) === $id
	)
);
Plugin::quietly( static fn() => $mailer->queue_reactivated( $mail_to ) );
$check( 'no reactivated email queued inside the scope', array() === $reactivated( $mail_to->get_id() ) );
$mailer->queue_reactivated( $mail_to );
$check( 'queued outside the scope', array() !== $reactivated( $mail_to->get_id() ) );
foreach ( $reactivated( $mail_to->get_id() ) as $action_id ) {
	ActionScheduler::store()->cancel_action( $action_id );
}

echo "\n3. Roles are neither granted nor taken away\n";
$roles_service = Plugin::instance()->get( 'roles' );
$member        = $customer();
$member_sub    = $make( $member );
Plugin::quietly( static fn() => $roles_service->on_status_change( $member_sub, 'submex-pending', 'submex-active' ) );
$check( 'no role granted inside the scope', array( 'customer' ) === array_values( $role_of( $member ) ), $role_of( $member ) );
$roles_service->on_status_change( $member_sub, 'submex-pending', 'submex-active' );
$check( 'granted outside the scope', in_array( 'subscriber', $role_of( $member ), true ), $role_of( $member ) );
Plugin::quietly( static fn() => $roles_service->demote( $member_sub ) );
$check( 'no role taken away inside the scope', in_array( 'subscriber', $role_of( $member ), true ), $role_of( $member ) );
$roles_service->demote( $member_sub );
$check( 'taken away outside the scope', array( 'customer' ) === array_values( $role_of( $member ) ), $role_of( $member ) );

// Through the real hooks: a status saved inside the scope is stored, and no role follows it.
$saved_user = $customer();
$saved_sub  = $make( $saved_user );
Plugin::quietly(
	static function () use ( $saved_sub ) {
		$saved_sub->transition_to( Subscription_Status::Active );
		$saved_sub->save();
	}
);
$check( 'a status saved inside the scope is stored', Subscription_Status::Active === wc_get_order( $saved_sub->get_id() )->get_status_enum() );
$check( 'and the status-change hook granted no role', array( 'customer' ) === array_values( $role_of( $saved_user ) ), $role_of( $saved_user ) );
$loud_user = $customer();
$loud_sub  = $make( $loud_user );
$loud_sub->transition_to( Subscription_Status::Active );
$loud_sub->save();
$check( 'the same save outside the scope grants it (the hook is reached)', in_array( 'subscriber', $role_of( $loud_user ), true ), $role_of( $loud_user ) );

echo "\n4. Integrations are not called\n";
$calls = array();
$fake  = new class( $calls ) implements Integration {
	public function __construct( public array &$calls ) {}
	public function slug(): string { return 'sb_quiet_fake'; }
	public function title(): string { return 'Fake'; }
	public function is_available(): bool { return true; }
	public function grant( Subscription $subscription ): void { $this->calls[] = 'grant'; }
	public function revoke( Subscription $subscription ): void { $this->calls[] = 'revoke'; }
	public function render_fields( ?\WC_Product $product ): void {}
	public function save_fields( \WC_Product $product ): void {}
};
$add_fake = static fn( array $list ): array => array( $fake );
add_filter( 'submex_integrations', $add_fake );
$integrations = new Integrations();
$integrations->register();
remove_filter( 'submex_integrations', $add_fake );
$tagged = $make( $customer() );
Plugin::quietly(
	static function () use ( $integrations, $tagged ) {
		$integrations->on_activated( $tagged );
		$integrations->on_status_changed( $tagged, 'submex-active', 'submex-on-hold' );
		$integrations->on_cancelled( $tagged );
	}
);
$check( 'no integration call inside the scope', array() === $calls, $calls );
$integrations->on_activated( $tagged );
$integrations->on_status_changed( $tagged, 'submex-active', 'submex-on-hold' );
$integrations->on_cancelled( $tagged );
$check( 'called outside the scope', array( 'grant', 'revoke', 'revoke' ) === $calls, $calls );
remove_action( 'submex_subscription_activated', array( $integrations, 'on_activated' ), 10 );
remove_action( 'submex_subscription_status_changed', array( $integrations, 'on_status_changed' ), 10 );
remove_action( 'submex_subscription_cancelled', array( $integrations, 'on_cancelled' ), 10 );
remove_action( 'submex_subscription_grace_ended', array( $integrations, 'on_cancelled' ), 10 );

foreach ( $created as $id ) {
	wc_get_order( $id ) && wc_get_order( $id )->delete( true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $users as $id ) {
	wp_delete_user( $id );
}
foreach ( $roles as $option => $value ) {
	null === $value ? delete_option( $option ) : update_option( $option, $value );
}
submex_test_site_restore( $snapshot );

submex_test_done( $fail );
