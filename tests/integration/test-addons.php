<?php
/**
 * The Add-ons screen and API: registry filter, option storage, REST toggling with
 * capability checks, unknown ids, add-on actions with a typed confirmation, and add-ons
 * that need Submex Pro shown locked while Pro is not active.
 *
 * Runs without Pro (CI's free-only site), so the Pro-missing state is real here; Pro's
 * own suite covers the add-on with Pro active.
 *
 * @package Submex
 */

require __DIR__ . '/bootstrap.php';

use Submex\Addons\Addons;
use Submex\Addons\Registry;

$saved_option = get_option( Addons::OPTION, null );
$ran          = 0;

add_filter(
	'submex_addons',
	static function ( $addons ) use ( &$ran ) {
		$addons['zz-harness']     = array(
			'name'            => 'Zz Harness',
			'description'     => 'A test add-on.',
			'status'          => static fn(): string => 'Harness status',
			'disable_warning' => 'Harness warning',
			'actions'         => array(
				'wipe' => array(
					'label'    => 'Wipe',
					'confirm'  => 'WIPE',
					'callback' => static function () use ( &$ran ): array {
						++$ran;
						return array( 'message' => 'Wiped.' );
					},
				),
			),
		);
		$addons['Not Valid']      = array( 'name' => 'Rejected' );
		$addons['zz-harness-pro'] = array(
			'name'         => 'Zz Harness Pro',
			'requires_pro' => true,
		);
		return $addons;
	}
);

$rest = static function ( string $method, string $path, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $path );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};

$card = static function ( string $id ) use ( $rest ): ?array {
	foreach ( (array) ( $rest( 'GET', '/submex/v1/addons' )->get_data()['addons'] ?? array() ) as $addon ) {
		if ( $id === $addon['id'] ) {
			return $addon;
		}
	}
	return null;
};

delete_option( Addons::OPTION );
wp_set_current_user( 1 );

// Registry.
$all = Registry::all();
$check( 'core lists Software Licensing', isset( $all['software-licensing'] ) );
$check( 'a filtered add-on is listed', isset( $all['zz-harness'] ) );
$check( 'an invalid id is dropped', ! isset( $all['Not Valid'] ) );
$check( 'everything is off by default', array() === Addons::enabled_ids() );

// Pro missing.
$check( 'Pro is not active in this run', ! Addons::pro_active() );
$licensing = $card( 'software-licensing' );
$check( 'the licensing card is locked without Pro', is_array( $licensing ) && $licensing['locked'] && $licensing['requires_pro'] && ! $licensing['enabled'], wp_json_encode( $licensing ) );
$response = $rest( 'POST', '/submex/v1/addons/software-licensing', array( 'enabled' => true ) );
$check( 'enabling it is refused with 409', 409 === $response->get_status(), (string) $response->get_status() );
$check( 'and nothing was stored', ! Addons::is_enabled( 'software-licensing' ) );
update_option( Addons::OPTION, array( 'software-licensing' ) );
$check( 'stored as on but Pro gone: still shown off and locked', ! $card( 'software-licensing' )['enabled'] && $card( 'software-licensing' )['locked'] );
delete_option( Addons::OPTION );

// Toggling.
$harness = $card( 'zz-harness' );
$check( 'a callable status is resolved', 'Harness status' === ( $harness['status'] ?? '' ) );
$check( 'the warning is passed to the dialog', 'Harness warning' === ( $harness['disable_warning'] ?? '' ) );
$check( 'action callbacks never reach the browser', ! isset( $harness['actions'][0]['callback'] ) );

$events = array();
$on     = static function ( $id ) use ( &$events ) {
	$events[] = 'on:' . $id;
};
$off    = static function ( $id ) use ( &$events ) {
	$events[] = 'off:' . $id;
};
add_action( 'submex_addon_enabled', $on );
add_action( 'submex_addon_disabled', $off );

$response = $rest( 'POST', '/submex/v1/addons/zz-harness', array( 'enabled' => true ) );
$check( 'switching on answers 200', 200 === $response->get_status() );
$check( 'and is stored in the one option', array( 'zz-harness' ) === get_option( Addons::OPTION ) );
$check( 'the response carries the updated card', true === ( $response->get_data()['addon']['enabled'] ?? null ) );
$rest( 'POST', '/submex/v1/addons/zz-harness', array( 'enabled' => true ) );
$rest( 'POST', '/submex/v1/addons/zz-harness', array( 'enabled' => false ) );
$check( 'hooks fire once per real change', array( 'on:zz-harness', 'off:zz-harness' ) === $events, wp_json_encode( $events ) );
$check( 'switched off', ! Addons::is_enabled( 'zz-harness' ) );

remove_action( 'submex_addon_enabled', $on );
remove_action( 'submex_addon_disabled', $off );

// Bad requests.
$check( 'unknown add-on is 404', 404 === $rest( 'POST', '/submex/v1/addons/no-such', array( 'enabled' => true ) )->get_status() );
$check( 'enabled is required', 400 === $rest( 'POST', '/submex/v1/addons/zz-harness' )->get_status() );

// Actions.
$path = '/submex/v1/addons/zz-harness/actions/wipe';
$check( 'an action without its phrase is refused', 400 === $rest( 'POST', $path )->get_status() && 0 === $ran );
$check( 'a wrong phrase is refused', 400 === $rest( 'POST', $path, array( 'confirm' => 'wipe' ) )->get_status() && 0 === $ran );
$response = $rest( 'POST', $path, array( 'confirm' => 'WIPE' ) );
$check( 'the right phrase runs it once', 200 === $response->get_status() && 1 === $ran && 'Wiped.' === $response->get_data()['message'] );
$check( 'unknown action is 404', 404 === $rest( 'POST', '/submex/v1/addons/zz-harness/actions/nope' )->get_status() );

// Permissions.
$subscriber = wp_insert_user(
	array(
		'user_login' => 'sb_addons_sub_' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $subscriber );
$check( 'a subscriber cannot list', 403 === $rest( 'GET', '/submex/v1/addons' )->get_status() );
$check( 'a subscriber cannot toggle', 403 === $rest( 'POST', '/submex/v1/addons/zz-harness', array( 'enabled' => true ) )->get_status() && ! Addons::is_enabled( 'zz-harness' ) );
$check( 'a subscriber cannot run actions', 403 === $rest( 'POST', $path, array( 'confirm' => 'WIPE' ) )->get_status() && 1 === $ran );
wp_set_current_user( 0 );
$check( 'logged out is 401', 401 === $rest( 'GET', '/submex/v1/addons' )->get_status() );

// Cookie requests without the REST nonce are treated as logged out.
global $wp_rest_auth_cookie;
wp_set_current_user( 1 );
$wp_rest_auth_cookie = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what WordPress sets for a cookie-authenticated request.
unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
rest_cookie_check_errors( null );
$check( 'a cookie request without a nonce loses its user', 0 === get_current_user_id() );
wp_set_current_user( 1 );
$_SERVER['HTTP_X_WP_NONCE'] = 'bad';
$check( 'a bad nonce is refused', is_wp_error( rest_cookie_check_errors( null ) ) );
unset( $_SERVER['HTTP_X_WP_NONCE'] );
$wp_rest_auth_cookie = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
wp_set_current_user( 1 );

// Page.
$check( 'the page is an app route', in_array( 'submex-addons', \Submex\Admin\App_Host::pages(), true ) );
ob_start();
( new \Submex\Admin\Addons_Page() )->render();
$html = (string) ob_get_clean();
$check( 'the fallback lists the cards', str_contains( $html, 'Zz Harness' ) && str_contains( $html, 'Software Licensing' ) );
$check( 'with the Pro badge', str_contains( $html, 'Requires Submex Pro' ) );

wp_delete_user( $subscriber );
null === $saved_option ? delete_option( Addons::OPTION ) : update_option( Addons::OPTION, $saved_option );

submex_test_done( $fail );
