<?php

namespace Submex;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Submex\Billing\Lock;
use Submex\Billing\Renewal_Order_Factory;
use Submex\Billing\Renewal_Processor;
use Submex\Billing\Renewal_Scheduler;
use Submex\Billing\Line_Tax_Class_Restore;
use Submex\Billing\Renewal_Stall_Notice;
use Submex\Billing\Renewal_Tax_Repair;
use Submex\Billing\Second_Payments;
use Submex\Billing\Unresolved_Charges;
use Submex\Data\Activity_Repository;
use Submex\Data\Charge_Slot_Repository;
use Submex\Data\Cleanup;
use Submex\Data\Migrator;
use Submex\Data\Order_Type;
use Submex\Data\Retention_Event_Repository;
use Submex\Data\Stats;
use Submex\Rest\Dashboard_Controller;
use Submex\Rest\Addons_Controller;
use Submex\Rest\Help_Controller;
use Submex\Rest\Integrations_Controller;
use Submex\Rest\Overview_Controller;
use Submex\Rest\Retention_Controller;
use Submex\Rest\Settings_Controller;
use Submex\Rest\Subscriptions_Controller;
use Submex\Checkout\Cart_Validation;
use Submex\Checkout\Guest_Checkout;
use Submex\Checkout\Store_Api;
use Submex\Checkout\Subscription_Factory;
use Submex\Checkout\Initial_Payment;
use Submex\Checkout\Renewal_Order_Pay;
use Submex\Checkout\Trial_Payment;
use Submex\Frontend\Disclosure;
use Submex\Frontend\Product_Display;
use Submex\Gateways\Gateway_Registry;
use Submex\Gateways\Gateway_Switch;
use Submex\Gateways\PayPal\PayPal_Checkout_Gateway;
use Submex\Gateways\PayPal\PayPal_Client;
use Submex\Gateways\PayPal\PayPal_Plans;
use Submex\Gateways\PayPal\PayPal_Gateway;
use Submex\Gateways\PayPal\Webhook_Controller as PayPal_Webhooks;
use Submex\Gateways\Stripe\Keys_Guard as Stripe_Keys_Guard;
use Submex\Gateways\Stripe\Stripe_Checkout_Gateway;
use Submex\Gateways\Stripe\Stripe_Client;
use Submex\Gateways\Stripe\Stripe_Gateway;
use Submex\Integrations\FluentCRM;
use Submex\Integrations\Integrations;
use Submex\Product\Product_Meta_Fields;
use Submex\Product\Product_Types;
use Submex\Admin\App_Host;
use Submex\Admin\Assets as Admin_Assets;
use Submex\Admin\Help_Page;
use Submex\Admin\Integration_Installer;
use Submex\Admin\Addons_Page;
use Submex\Admin\Integrations_Page;
use Submex\Admin\Gateway_Notice;
use Submex\Blocks\Gateway_Support;
use Submex\Admin\Menu;
use Submex\Admin\Notice_Dismissals;
use Submex\Admin\Notices;
use Submex\Admin\Retention_Page;
use Submex\Admin\Settings;
use Submex\Admin\Settings_Page;
use Submex\Admin\Setup_Guide;
use Submex\Emails\Mailer;
use Submex\Emails\Notification_Settings;
use Submex\Privacy\Personal_Data;
use Submex\Lifecycle\Auto_Renewal;
use Submex\Lifecycle\Cancellation_Survey;
use Submex\Lifecycle\Role_Management;
use Submex\Frontend\Downloadable_Access;
use Submex\Frontend\MyAccount\Account_Endpoint;
use Submex\Frontend\MyAccount\Assets as Account_Assets;
use Submex\Frontend\MyAccount\Cancel_Flow;
use Submex\Frontend\MyAccount\WooPayments_Guard;

/**
 * Service registration. Deliberately a plain registry rather than a DI container —
 * there is not enough here yet to justify one.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	/** How many quietly() calls are running; a counter so nested scopes stay quiet until the outer one ends. */
	private static int $quiet_depth = 0;

	private bool $booted = false;

	/** @var array<string, object> */
	private array $services = array();

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->services['order_type'] = new Order_Type();
		$this->services['order_type']->register();

		$this->services['migrator'] = new Migrator();
		$this->services['migrator']->register();

		$this->services['cleanup'] = new Cleanup();
		$this->services['cleanup']->register();

		$this->services['charge_slots']  = new Charge_Slot_Repository();
		$this->services['activity']      = new Activity_Repository();
		$this->services['lock']          = new Lock();
		$this->services['order_factory'] = new Renewal_Order_Factory();

		$this->services['gateways'] = new Gateway_Registry();
		$this->services['gateways']->register();

		$this->services['scheduler'] = new Renewal_Scheduler( $this->services['activity'] );
		$this->services['scheduler']->register();

		$this->services['tax_repair'] = new Renewal_Tax_Repair( $this->services['activity'] );
		$this->services['tax_repair']->register();

		$this->services['tax_class_restore'] = new Line_Tax_Class_Restore( $this->services['activity'] );
		$this->services['tax_class_restore']->register();

		$this->services['renewal_stalls'] = new Renewal_Stall_Notice( $this->services['charge_slots'], $this->services['gateways'] );
		$this->services['renewal_stalls']->register();

		$this->services['processor'] = new Renewal_Processor(
			$this->services['charge_slots'],
			$this->services['activity'],
			$this->services['gateways'],
			$this->services['order_factory'],
			$this->services['scheduler'],
			$this->services['lock'],
			$this->services['renewal_stalls']
		);
		$this->services['processor']->register();

		$this->services['second_payments'] = new Second_Payments();
		$this->services['second_payments']->register();

		$this->services['unresolved_charges'] = new Unresolved_Charges( $this->services['charge_slots'], $this->services['processor'], $this->services['second_payments'] );
		$this->services['unresolved_charges']->register();

		$this->services['stats'] = new Stats();
		$this->services['stats']->register();

		$this->services['overview_api'] = new Overview_Controller( $this->services['stats'] );
		$this->services['overview_api']->register();

		$this->services['subscriptions_api'] = new Subscriptions_Controller( $this->services['activity'], $this->services['processor'] );
		$this->services['subscriptions_api']->register();

		$this->services['product_types'] = new Product_Types();
		$this->services['product_types']->register();

		$this->services['product_fields'] = new Product_Meta_Fields();
		$this->services['product_fields']->register();

		$this->services['disclosure'] = new Disclosure();

		$this->services['product_display'] = new Product_Display( $this->services['disclosure'] );
		$this->services['product_display']->register();

		$this->services['cart_rules'] = new Cart_Validation();
		$this->services['cart_rules']->register();

		$this->services['initial_payment'] = new Initial_Payment();
		$this->services['initial_payment']->register();

		$this->services['trial_payment'] = new Trial_Payment();
		$this->services['trial_payment']->register();

		$this->services['store_api'] = new Store_Api( $this->services['disclosure'] );
		$this->services['store_api']->register();

		$this->services['guest_checkout'] = new Guest_Checkout();
		$this->services['guest_checkout']->register();

		( new \Submex\Checkout\Order_Summary() )->register();

		$this->services['subscription_factory'] = new Subscription_Factory(
			$this->services['charge_slots'],
			$this->services['activity'],
			$this->services['scheduler']
		);
		$this->services['subscription_factory']->register();

		$this->services['renewal_order_pay'] = new Renewal_Order_Pay( $this->services['gateways'] );
		$this->services['renewal_order_pay']->register();

		$this->services['retention_events'] = new Retention_Event_Repository();
		$this->services['survey']           = new Cancellation_Survey();

		$this->services['cancel_flow'] = new Cancel_Flow( $this->services['retention_events'], $this->services['survey'], $this->services['activity'] );

		$this->services['account'] = new Account_Endpoint( $this->services['activity'], $this->services['cancel_flow'] );
		$this->services['account']->register();

		( new WooPayments_Guard() )->register();

		$this->services['account_assets'] = new Account_Assets();
		$this->services['account_assets']->register();

		Gateway_Switch::link( PayPal_Checkout_Gateway::ID, 'submex_paypal_enabled' );

		PayPal_Client::adopt_shared_credentials();
		$this->services['paypal_client'] = PayPal_Client::from_settings();
		$this->services['paypal_plans']  = new PayPal_Plans( $this->services['paypal_client'] );

		// WC_Payment_Gateway is only defined once WooCommerce has loaded its gateway classes.
		add_filter(
			'woocommerce_payment_gateways',
			function ( array $gateways ): array {
				$gateways[] = new PayPal_Checkout_Gateway(
					$this->services['paypal_client'],
					$this->services['paypal_plans']
				);

				return $gateways;
			}
		);

		( new Stripe_Keys_Guard() )->register();
		( new \Submex\Admin\Gateway_Key_Check() )->register();

		if ( self::owns_stripe() ) {
			Gateway_Switch::link( Stripe_Checkout_Gateway::ID, 'submex_stripe_enabled' );

			$this->services['stripe_client'] = Stripe_Client::from_settings();

			add_action( Stripe_Gateway::ACTION_CHECK_INTENT, fn( $order_id, $intent_id ) => ( new Stripe_Gateway( $this->services['stripe_client'] ) )->check_intent( $order_id, $intent_id ), 10, 2 );
			add_action( Stripe_Checkout_Gateway::ACTION_CHECK_SESSION, fn( $order_id ) => ( new Stripe_Checkout_Gateway( $this->services['stripe_client'] ) )->check_session( $order_id ) );
			add_action( Stripe_Checkout_Gateway::ACTION_CHECK_CHARGE, fn( $order_id, $key, $reference, $since ) => ( new Stripe_Checkout_Gateway( $this->services['stripe_client'] ) )->check_charge( $order_id, $key, $reference, $since ), 10, 4 );
			add_action( 'woocommerce_order_status_failed', array( Stripe_Checkout_Gateway::class, 'on_failed' ) );

			add_filter(
				'woocommerce_payment_gateways',
				function ( array $gateways ): array {
					$gateways[] = new Stripe_Checkout_Gateway( $this->services['stripe_client'] );

					return $gateways;
				}
			);
		}

		add_action(
			'submex_register_gateways',
			function ( Gateway_Registry $registry ): void {
				if ( $this->services['paypal_client']->is_enabled() ) {
					$registry->add( new PayPal_Gateway( $this->services['paypal_client'] ) );
				}

				// Configured, not switched on: the switch stops new sign-ups, while saved cards keep renewing.
				if ( isset( $this->services['stripe_client'] ) && $this->services['stripe_client']->is_configured() ) {
					$registry->add( new Stripe_Gateway( $this->services['stripe_client'] ) );
				}
			}
		);

		$this->services['paypal_webhooks'] = new PayPal_Webhooks(
			$this->services['paypal_client'],
			$this->services['charge_slots'],
			$this->services['activity'],
			$this->services['order_factory']
		);
		$this->services['paypal_webhooks']->register();

		$this->services['auto_renewal'] = new Auto_Renewal( $this->services['activity'] );
		$this->services['auto_renewal']->register();

		$this->services['roles'] = new Role_Management();
		$this->services['roles']->register();

		$this->services['downloads'] = new Downloadable_Access();
		$this->services['downloads']->register();

		$this->services['privacy'] = new Personal_Data( $this->services['activity'] );
		$this->services['privacy']->register();

		$this->services['mailer'] = new Mailer();
		$this->services['mailer']->register();

		$this->services['notification_settings'] = new Notification_Settings();
		$this->services['notification_settings']->register();

		add_filter(
			'woocommerce_get_settings_pages',
			static function ( array $pages ): array {
				// WC_Settings_Page is only loaded on admin screens; instantiating without it fatals.
				if ( class_exists( '\WC_Settings_Page' ) ) {
					$pages[] = new Settings();
				}

				return $pages;
			}
		);

		$this->services['setup'] = new Setup_Guide( $this->services['scheduler'] );
		$this->services['setup']->register();

		// After the setup guide, which it reads the steps from.
		$this->services['dashboard_api'] = new Dashboard_Controller( $this->services['stats'], $this->services['setup'] );
		$this->services['dashboard_api']->register();

		$this->services['gateway_notice'] = new Gateway_Notice();
		$this->services['gateway_notice']->register();

		$this->services['notice_dismissals'] = new Notice_Dismissals();
		$this->services['notice_dismissals']->register();

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}

				if ( self::owns_stripe() ) {
					$registry->register( new Gateway_Support( Stripe_Checkout_Gateway::ID ) );
				}

				$registry->register( new Gateway_Support( PayPal_Checkout_Gateway::ID ) );
			}
		);

		$this->services['admin_menu'] = new Menu(
			$this->services['activity'],
			$this->services['processor'],
			$this->services['setup']
		);
		$this->services['admin_menu']->register();

		$this->services['retention_page'] = new Retention_Page();
		$this->services['retention_page']->register();

		$this->services['retention_api'] = new Retention_Controller();
		$this->services['retention_api']->register();

		$this->services['integrations_page'] = new Integrations_Page();
		$this->services['integrations_page']->register();

		$this->services['addons_page'] = new Addons_Page();
		$this->services['addons_page']->register();

		$this->services['help_page'] = new Help_Page();
		$this->services['help_page']->register();

		$this->services['settings_page'] = new Settings_Page();
		$this->services['settings_page']->register();

		$this->services['gateway_panel'] = new \Submex\Admin\Gateway_Panel( $this->services['settings_page'] );
		$this->services['gateway_panel']->register();

		( new \Submex\Admin\Own_Gateways(
			self::owns_stripe(),
			fn(): bool => isset( $this->services['stripe_client'] ) && $this->services['stripe_client']->is_enabled(),
			fn(): bool => $this->services['paypal_client']->is_enabled()
		) )->register();

		$this->services['settings_api'] = new Settings_Controller( $this->services['settings_page'] );
		$this->services['settings_api']->register();

		$this->services['admin_notices'] = new Notices();
		$this->services['admin_notices']->register();

		$this->services['admin_assets'] = new Admin_Assets();
		$this->services['admin_assets']->register();

		$this->services['app_host'] = new App_Host();
		$this->services['app_host']->register();

		$this->services['integrations_api'] = new Integrations_Controller( $this->services['integrations_page'] );
		$this->services['integrations_api']->register();

		$this->services['addons_api'] = new Addons_Controller();
		$this->services['addons_api']->register();

		$this->services['help_api'] = new Help_Controller( $this->services['help_page'] );
		$this->services['help_api']->register();

		$this->services['integration_installer'] = new Integration_Installer();
		$this->services['integration_installer']->register();

		// After every plugin's default plugins_loaded boot: FluentCRM only defines FluentCrmApi() there.
		$this->services['integrations'] = new Integrations();
		add_action( 'plugins_loaded', array( $this->services['integrations'], 'register' ), 20, 0 );

		add_filter( 'submex_admin_integrations', array( FluentCRM::class, 'describe' ) );

		/**
		 * Fires once Submex Free is loaded and its public API is available.
		 *
		 * Submex Pro boots from this hook; see Developer Guide 4.
		 *
		 * @param string $version Free plugin version.
		 */
		do_action( 'submex_loaded', SUBMEX_VERSION );
	}

	public function get( string $id ): ?object {
		return $this->services[ $id ] ?? null;
	}

	/**
	 * Run a write that must not reach customers or other systems: no emails, no role
	 * changes, no integration tags, and (in Pro) no webhooks, messages or access grants.
	 * Built for imports and their rollback, which save subscriptions in their real status
	 * without anything having happened to them. The data is still saved and logged.
	 *
	 * Listeners check `submex_is_quiet()` and return early. Scopes nest, and the scope
	 * ends even when the callback throws.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function quietly( callable $callback ) {
		++self::$quiet_depth;

		try {
			return $callback();
		} finally {
			--self::$quiet_depth;
		}
	}

	public static function is_quiet(): bool {
		return self::$quiet_depth > 0;
	}

	/**
	 * Whether Stripe is this plugin's to offer: Pro before 0.54.0 still registers its own, under the same gateway ID.
	 */
	public static function owns_stripe(): bool {
		return ! defined( 'SUBMEX_PRO_VERSION' ) || version_compare( SUBMEX_PRO_VERSION, '0.54.0', '>=' );
	}
}
