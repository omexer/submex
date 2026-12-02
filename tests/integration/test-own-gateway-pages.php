<?php
/**
 * Stripe's and PayPal's WooCommerce payment pages: no Title or Description fields, checkout
 * still has a title and description (saved or default, classic and block), WooCommerce's
 * empty form loses its Save changes on these pages only, and the Submex panel's button is
 * the page's "Save changes" and still saves the same options.
 *
 * @package Submex
 */

use Submex\Admin\Gateway_Key_Check;
use Submex\Admin\Gateway_Panel;
use Submex\Admin\Settings_Page;
use Submex\Blocks\Gateway_Support;
use Submex\Gateways\Gateway_Switch;
use Submex\Gateways\PayPal\PayPal_Checkout_Gateway;
use Submex\Gateways\PayPal\PayPal_Client;
use Submex\Gateways\Stripe\Stripe_Checkout_Gateway;
use Submex\Plugin;

require __DIR__ . '/bootstrap.php';

if ( ! class_exists( 'Submex_Test_Redirected' ) ) {
	final class Submex_Test_Redirected extends Exception {}
}
add_filter(
	'wp_redirect',
	static function ( $to ) {
		throw new Submex_Test_Redirected( (string) $to );
	},
	1
);

// Nothing here may reach a provider, now or from the key check a save queues.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		return str_contains( $host, 'paypal' ) || str_contains( $host, 'stripe' ) ? new WP_Error( 'submex_test', 'no network in tests' ) : $pre;
	},
	10,
	3
);
add_action(
	'shutdown',
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Gateway_Key_Check::ACTION );
		}
	},
	99
);

wp_set_current_user( 1 );

$plugin = Plugin::instance();
$screen = $plugin->get( 'settings_page' );
$panel  = $plugin->get( 'gateway_panel' );
if ( ! $screen instanceof Settings_Page || ! $panel instanceof Gateway_Panel ) {
	submex_test_abort( 'the settings screen or gateway panel is not registered' );
}

// Every gateway whose checkout is Submex's own, with what checkout shows when nothing was saved.
$own = array(
	'paypal' => array(
		'id'          => PayPal_Checkout_Gateway::ID,
		'title'       => __( 'PayPal', 'submex' ),
		'description' => __( 'Approve a recurring payment with your PayPal account.', 'submex' ),
		'make'        => static fn() => new PayPal_Checkout_Gateway( $plugin->get( 'paypal_client' ), $plugin->get( 'paypal_plans' ) ),
	),
);
if ( Plugin::owns_stripe() ) {
	$own['stripe'] = array(
		'id'          => Stripe_Checkout_Gateway::ID,
		'title'       => __( 'Credit or debit card', 'submex' ),
		'description' => __( 'You will be redirected to Stripe to pay securely.', 'submex' ),
		'make'        => static fn() => new Stripe_Checkout_Gateway( $plugin->get( 'stripe_client' ) ),
	);
} else {
	echo "NOTE Stripe belongs to an older Submex Pro on this site; only PayPal is checked\n";
}

$keep = array();
foreach ( $own as $section => $gateway ) {
	$keep[ Gateway_Switch::settings_name( $gateway['id'] ) ] = get_option( Gateway_Switch::settings_name( $gateway['id'] ), null );
	foreach ( $screen->settings_for( $section ) as $field ) {
		if ( ! empty( $field['id'] ) && ! in_array( $field['type'] ?? '', array( 'title', 'sectionend' ), true ) ) {
			$keep[ $field['id'] ] = get_option( $field['id'], null );
		}
	}
}

$xpath = static function ( string $html ): DOMXPath {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	libxml_clear_errors();
	return new DOMXPath( $doc );
};

// The page as WooCommerce routes it: tab=checkout&section=<gateway id>.
$on_page = static function ( ?string $gateway_id ): void {
	$query    = null === $gateway_id ? array() : array( 'tab' => 'checkout', 'section' => $gateway_id );
	$_GET     = $query;
	$_REQUEST = $query;
};

$header_of = static function ( WC_Payment_Gateway $gateway ): array {
	unset( $GLOBALS['hide_save_button'] );
	ob_start();
	$gateway->admin_options();
	$html   = (string) ob_get_clean();
	$hidden = ! empty( $GLOBALS['hide_save_button'] );
	unset( $GLOBALS['hide_save_button'] );
	return array( $html, $hidden );
};

$panel_html = static function () use ( $panel ): string {
	ob_start();
	$panel->render();
	return (string) ob_get_clean();
};

echo "\n1. No Title or Description fields; checkout keeps a title and description\n";
foreach ( $own as $section => $gateway ) {
	$name = Gateway_Switch::settings_name( $gateway['id'] );
	$wc   = ( $gateway['make'] )();

	$check( "{$section}: its WooCommerce form has no Title or Description", ! isset( $wc->get_form_fields()['title'] ) && ! isset( $wc->get_form_fields()['description'] ), array_keys( $wc->get_form_fields() ) );

	$settings = (array) get_option( $name, array() );
	unset( $settings['title'], $settings['description'] );
	update_option( $name, $settings );
	$wc = ( $gateway['make'] )();
	$check( '  nothing saved: the translated defaults', $gateway['title'] === $wc->get_title() && $gateway['description'] === $wc->get_description(), array( $wc->get_title(), $wc->get_description() ) );

	update_option( $name, array_merge( $settings, array( 'title' => '', 'description' => '' ) ) );
	$wc = ( $gateway['make'] )();
	$check( '  saved empty: the defaults too', $gateway['title'] === $wc->get_title() && $gateway['description'] === $wc->get_description() );

	update_option( $name, array_merge( $settings, array( 'title' => "Saved {$section} title", 'description' => "Saved {$section} description" ) ) );
	$wc = ( $gateway['make'] )();
	$check( '  saved by a store before: kept', "Saved {$section} title" === $wc->get_title() && "Saved {$section} description" === $wc->get_description() );

	WC()->payment_gateways()->init();
	$blocks = ( new Gateway_Support( $gateway['id'] ) )->get_payment_method_data();
	$check( '  block checkout (Store API) gets the same', "Saved {$section} title" === $blocks['title'] && "Saved {$section} description" === $blocks['description'], $blocks );

	update_option( $name, $settings );
	WC()->payment_gateways()->init();
	$blocks = ( new Gateway_Support( $gateway['id'] ) )->get_payment_method_data();
	$check( '  and the defaults when nothing is saved', $gateway['title'] === $blocks['title'] && $gateway['description'] === $blocks['description'], $blocks );
}

echo "\n2. WooCommerce's Save changes is hidden on these pages only\n";
foreach ( $own as $section => $gateway ) {
	$on_page( $gateway['id'] );
	// What Gateway_Panel does on wp_loaded for this page: its Enable switch moves to the panel.
	( new Gateway_Panel( $screen ) )->hook_tabs();
	list( $html, $hidden ) = $header_of( ( $gateway['make'] )() );

	$check( "{$section}: on its page WooCommerce's form has no fields left", array() === ( $gateway['make'] )()->get_form_fields() );
	$check( '  so its Save changes is hidden', $hidden );
	$check( '  and no empty table is left behind', ! str_contains( $html, 'form-table' ), $html );
	$check( '  while its header and description stay', str_contains( $html, esc_html( ( $gateway['make'] )()->get_method_title() ) ) );

	remove_all_filters( 'woocommerce_settings_api_form_fields_' . $gateway['id'] );

	$on_page( null );
	list( $html, $hidden ) = $header_of( ( $gateway['make'] )() );
	$check( '  anywhere its Enable field is still drawn, WooCommerce\'s form and button stay', ! $hidden && str_contains( $html, 'form-table' ) );
}

foreach ( WC()->payment_gateways()->payment_gateways() as $other ) {
	if ( in_array( $other->id, array_column( $own, 'id' ), true ) || ! method_exists( $other, 'admin_options' ) ) {
		continue;
	}
	$on_page( $other->id );
	list( , $hidden ) = $header_of( $other );
	$check( "another gateway's page ({$other->id}) keeps WooCommerce's Save changes", ! $hidden );
	break;
}
$on_page( null );

echo "\n3. The panel keeps Submex's own look, with the page's only Save changes\n";
foreach ( $own as $section => $gateway ) {
	$on_page( $gateway['id'] );
	$html = $panel_html();
	$x    = $xpath( $html );
	$form = '//form[contains(@class,"submex-gateway-panel__form")]';

	$check( "{$section}: the panel is drawn", 1 === $x->query( '//div[@id="submex-gateway-panel"][contains(@class,"submex-gateway-panel")]' )->length, $html );
	$check( '  marked as the page\'s only form, so the empty WooCommerce form above it closes up', 1 === $x->query( '//div[@id="submex-gateway-panel"][contains(concat(" ",@class," ")," submex-gateway-panel--only-form ")]' )->length );
	$check( '  its button reads Save changes', 1 === $x->query( $form . '//p[contains(@class,"submex-gateway-panel__save")]/button[@type="submit"][contains(@class,"button-primary")][normalize-space()="Save changes"]' )->length );
	$check( '  and nothing says Save Submex settings', ! str_contains( $html, 'Save Submex settings' ) );
	$check( '  with no title or intro of its own', ! str_contains( $html, 'submex-gateway-panel__title' ) && ! str_contains( $html, 'submex-gateway-panel__lede' ) );
	$check( '  fields are drawn in the Submex card rows, as before', str_contains( $html, 'submex-settings__card' ) && str_contains( $html, 'submex-settings__row' ) && str_contains( $html, 'submex-switch' ) );

	$fields  = array_filter( $screen->settings_for( $section ), static fn( $f ) => ! empty( $f['id'] ) && in_array( $f['type'] ?? '', array( 'checkbox', 'select', 'text', 'password' ), true ) );
	$missing = array_values( array_filter( array_column( $fields, 'id' ), static fn( $id ) => 0 === $x->query( $form . '//*[@id="' . $id . '"][@name="' . $id . '"]' )->length ) );
	$check( '  every field is there under its option name', array() === $missing, $missing );
	$check( '  with the section and nonce it always posted', $section === $x->query( $form . '//input[@name="submex_section"]' )->item( 0 )?->getAttribute( 'value' ) && 1 === $x->query( $form . '//input[@name="submex_settings_nonce"]' )->length );
}

// A panel another plugin adds (Pro on Square, Mollie, …) sits beside its gateway's own Save and keeps its wording.
add_filter(
	Gateway_Panel::FILTER,
	static function ( $panels ) {
		$panels['submex_test_other'] = array( 'gateways' => array( 'submex_test_other_gateway' ) );
		return $panels;
	}
);
add_filter( 'woocommerce_get_sections_submex', static fn( $s ) => (array) $s + array( 'submex_test_other' => 'Other' ), 99 );
add_filter( 'woocommerce_get_settings_submex', static fn( $f, $s ) => 'submex_test_other' === $s ? array( array( 'title' => 'Other key', 'type' => 'text', 'id' => 'submex_test_other_key', 'default' => '' ) ) : $f, 99, 2 );
$on_page( 'submex_test_other_gateway' );
$html = $panel_html();
$check( 'another plugin\'s panel keeps Save Submex settings', str_contains( $html, 'Save Submex settings' ), $html );
$on_page( null );

echo "\n4. Saving the panel writes the same options as before\n";
$section = 'paypal';
$on_page( PayPal_Checkout_Gateway::ID );
update_option( 'submex_paypal_enabled', 'no' );
update_option( 'submex_paypal_live', 'no' );
$x    = $xpath( $panel_html() );
$post = array();
foreach ( $x->query( '//form[contains(@class,"submex-gateway-panel__form")]//*[self::input or self::select or self::textarea][@name]' ) as $el ) {
	$name = $el->getAttribute( 'name' );
	if ( 'select' === $el->nodeName ) {
		$chosen        = $x->query( './/option[@selected]', $el )->item( 0 ) ?? $x->query( './/option', $el )->item( 0 );
		$post[ $name ] = $chosen ? $chosen->getAttribute( 'value' ) : '';
	} elseif ( 'checkbox' === $el->getAttribute( 'type' ) ) {
		if ( $el->hasAttribute( 'checked' ) ) {
			$post[ $name ] = $el->getAttribute( 'value' );
		}
	} elseif ( 'textarea' === $el->nodeName ) {
		$post[ $name ] = $el->textContent;
	} else {
		$post[ $name ] = $el->getAttribute( 'value' );
	}
}
$on_page( null );

$sandbox_id                     = PayPal_Client::option( 'webhook_id', false );
$post['submex_paypal_enabled']  = '1';
$post[ $sandbox_id ]            = 'WH-PANEL-TEST';
$post['_wp_http_referer']       = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=' . PayPal_Checkout_Gateway::ID;

$save = static function ( array $post ) use ( $screen ): string {
	$_POST    = $post;
	$_REQUEST = $post;
	$to       = '';
	try {
		$screen->maybe_save();
	} catch ( Submex_Test_Redirected $e ) {
		$to = $e->getMessage();
	}
	$_POST    = array();
	$_REQUEST = array();
	return $to;
};

wp_set_current_user( 0 );
$save( $post );
$check( 'someone who cannot manage the store saves nothing', 'no' === get_option( 'submex_paypal_enabled' ) && 'WH-PANEL-TEST' !== get_option( $sandbox_id ) );
wp_set_current_user( 1 );

$to = $save( $post );
$check( 'the panel saves its options under the same names', 'yes' === get_option( 'submex_paypal_enabled' ) && 'WH-PANEL-TEST' === get_option( $sandbox_id ) );
$check( 'Enable still mirrors to WooCommerce\'s gateway switch', 'yes' === ( ( (array) get_option( Gateway_Switch::settings_name( PayPal_Checkout_Gateway::ID ), array() ) )['enabled'] ?? '' ) );
$check( 'and comes back to the gateway page, at the panel', str_contains( $to, 'section=' . PayPal_Checkout_Gateway::ID ) && str_contains( $to, 'submex_saved=1' ) && str_ends_with( $to, '#submex-gateway-panel' ), $to );

$on_page( PayPal_Checkout_Gateway::ID );
$_GET['submex_saved'] = '1';
$x = $xpath( $panel_html() );
$check( 'with the saved notice', 1 === $x->query( '//div[contains(@class,"submex-notice--good")][normalize-space()="Settings saved."]' )->length );
$on_page( null );

foreach ( $keep as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
delete_option( 'submex_test_other_key' );
WC()->payment_gateways()->init();

submex_test_done( $fail );
