<?php
/**
 * WP-CLI command for the cutover write freeze.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use WP_CLI;

/**
 * Turns the Firebase write freeze on and off for the network.
 */
class Write_Freeze_Command {
	/**
	 * Freeze Firebase writes: the listed REST routes return 503.
	 *
	 * ## EXAMPLES
	 *
	 *     wp prc firebase freeze on
	 */
	public function on(): void {
		update_site_option( Write_Freeze::OPTION, true );
		$this->status();
	}

	/**
	 * Unfreeze Firebase writes. Deletes the network option.
	 *
	 * ## EXAMPLES
	 *
	 *     wp prc firebase freeze off
	 */
	public function off(): void {
		delete_site_option( Write_Freeze::OPTION );
		$this->status();
	}

	/**
	 * Show whether writes are frozen and list the frozen routes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp prc firebase freeze status
	 */
	public function status(): void {
		$items = array();
		foreach ( Write_Freeze::ROUTES as list( $route_namespace, $route, $methods ) ) {
			$items[] = array(
				'methods' => implode( ',', $methods ),
				'route'   => Write_Freeze::full_route( $route_namespace, $route ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'methods', 'route' ) );
		WP_CLI::log( sprintf( 'Firebase writes are %s.', Write_Freeze::is_on() ? 'frozen' : 'not frozen' ) );
	}
}
