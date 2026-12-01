<?php

namespace Submex\Rest;

use Submex\Addons\Addons;
use Submex\Addons\Registry;
use Submex\Admin\Menu;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the Add-ons screen draws and does. Cookie-authenticated like every admin route:
 * WordPress refuses a logged-in request without a valid X-WP-Nonce before these run,
 * and each route also checks the capability.
 *
 * Add-on actions (e.g. "delete all data") run here, in core, so an add-on that is
 * switched off needs no REST route of its own to offer them.
 */
class Addons_Controller {

	public const NAMESPACE = 'submex/v1';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Menu::CAPABILITY );
		$id  = array(
			'type'     => 'string',
			'pattern'  => '^[a-z0-9][a-z0-9-]{0,63}$',
			'required' => true,
		);

		register_rest_route(
			self::NAMESPACE,
			'/addons',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list' ),
					'permission_callback' => $can,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/addons/(?P<id>[a-z0-9-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'toggle' ),
					'permission_callback' => $can,
					'args'                => array(
						'id'      => $id,
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/addons/(?P<id>[a-z0-9-]+)/actions/(?P<action>[a-z0-9-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'action' ),
					'permission_callback' => $can,
					'args'                => array(
						'id'      => $id,
						'action'  => $id,
						'confirm' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);
	}

	public function list(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'addons'     => array_values( array_map( array( Registry::class, 'describe' ), Registry::all() ) ),
				'pro_active' => Addons::pro_active(),
			)
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle( \WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$result = Addons::set_enabled( $id, (bool) $request['enabled'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$addon = Registry::get( $id );

		return new \WP_REST_Response( array( 'addon' => null === $addon ? null : Registry::describe( $addon ) ) );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action( \WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$result = Registry::run_action( $id, (string) $request['action'], (string) $request['confirm'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$addon = Registry::get( $id );

		return new \WP_REST_Response(
			array(
				'message' => $result['message'],
				'addon'   => null === $addon ? null : Registry::describe( $addon ),
			)
		);
	}
}
