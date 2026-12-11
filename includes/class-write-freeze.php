<?php
/**
 * Cutover write freeze for the REST routes and WP-CLI commands that write Firebase.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use WP_CLI;
use WP_Error;
use WP_REST_Request;

/**
 * Refuses the Firebase write routes with a 503, and halts the Firebase write
 * commands, while the freeze is on.
 *
 * The Admin SDK ignores security rules, so during the cutover copy (PRC-138)
 * the server itself must stop writing. Reads and every other route and command
 * keep working.
 */
class Write_Freeze {
	/**
	 * Network option that holds the switch. Absent means off.
	 *
	 * @var string
	 */
	const OPTION = 'prc_firebase_write_freeze';

	/**
	 * Error code of the 503 response.
	 *
	 * @var string
	 */
	const ERROR_CODE = 'prc_firebase_writes_frozen';

	/**
	 * REST routes whose callbacks write Firebase RTDB or Auth, as registered:
	 * namespace, route regex, methods. A write route missing here keeps
	 * writing during the freeze.
	 *
	 * @var list<array{0: string, 1: string, 2: list<string>}>
	 */
	const ROUTES = array(
		array( 'prc-api/v3', 'quiz/create-group', array( 'POST' ) ),
		array( 'prc-api/v3', 'quiz/submit', array( 'POST' ) ),
		array( 'prc-api/v3', 'quiz/purge-archetypes', array( 'POST' ) ),
		array( 'prc-api/v3', 'quiz/build-audience', array( 'POST' ) ),
		array( 'prc-api/v3', 'quiz/session-create', array( 'POST' ) ),
		array( 'prc-api/v3', 'quiz/session-finalize', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-surveys/new-entry', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-surveys/record-funnel-event', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-accounts/saved-articles', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-accounts/saved-articles/(?P<post_id>\d+)', array( 'DELETE' ) ),
		array( 'prc-api/v3', 'user-accounts/starred-files', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-accounts/starred-files/(?P<attachment_id>\d+)', array( 'DELETE' ) ),
		array( 'prc-api/v3', 'user-accounts/complete-profile', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-accounts/listening-history', array( 'POST', 'DELETE' ) ),
		array( 'prc-api/v3', 'user-accounts/delete-user', array( 'DELETE' ) ),
		array( 'prc-api/v3', 'user-accounts/protected-files/download', array( 'POST' ) ),
		array( 'prc-api/v3', 'user-accounts/protected-files/zip', array( 'POST' ) ),
		array( 'prc-api/v3', 'datasets/get-download', array( 'POST' ) ),
		array( 'prc-api/v3', 'datasets/accept-atp', array( 'POST' ) ),
		array( 'prc-api/v3', 'datasets/log-download', array( 'POST' ) ),
		array( 'prc-api/v3', 'datasets/build-audience', array( 'POST' ) ),
		array( 'prc-email-builder/v1', '/auth-domain-audiences', array( 'POST' ) ),
		array( 'prc-email-builder/v1', '/audience-jobs', array( 'POST' ) ),
	);

	/**
	 * WP-CLI commands that write Firebase RTDB or start an audience scan, as
	 * full command paths without `wp`. A write command missing here keeps
	 * writing during the freeze.
	 *
	 * Each path is the name WP-CLI dispatches: a method's `@subcommand` tag,
	 * else the PHP method name. WP-CLI does not turn `_` into `-`, so a
	 * hyphenated path for `sync_firebase()` never fires its hook.
	 *
	 * @var list<string>
	 */
	const CLI_COMMANDS = array(
		'prc quiz report set',
		'prc quiz report add',
		'prc quiz report sync_firebase',
		'prc quiz build-group-owners-audience',
		'prc datasets build-audience',
		'prc email audience build_from_auth_domain',
	);

	/**
	 * Constructor.
	 *
	 * @param Loader|null $loader The loader instance.
	 */
	public function __construct( $loader = null ) {
		if ( null === $loader ) {
			return;
		}

		$loader->add_filter( 'rest_pre_dispatch', $this, 'refuse_frozen_write', 10, 3 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			self::register_cli();
		}
	}

	/**
	 * Register `wp prc firebase freeze` and halt CLI_COMMANDS while frozen.
	 */
	public static function register_cli(): void {
		require_once __DIR__ . '/class-write-freeze-command.php';
		WP_CLI::add_command( 'prc firebase freeze', Write_Freeze_Command::class );

		foreach ( self::CLI_COMMANDS as $command ) {
			WP_CLI::add_hook( 'before_invoke:' . $command, array( self::class, 'refuse_frozen_command' ) );
		}
	}

	/**
	 * Stop a listed WP-CLI command with the maintenance message while frozen.
	 *
	 * @hook before_invoke:{command}
	 */
	public static function refuse_frozen_command(): void {
		if ( self::is_on() ) {
			WP_CLI::error( self::message() );
		}
	}

	/**
	 * Whether Firebase writes are frozen.
	 *
	 * @return bool
	 */
	public static function is_on(): bool {
		/**
		 * Filters whether Firebase writes are frozen.
		 *
		 * @param bool $frozen Value of the network option.
		 */
		return (bool) apply_filters( 'prc_firebase_writes_frozen', (bool) get_site_option( self::OPTION, false ) );
	}

	/**
	 * The full route, as `register_rest_route()` builds it.
	 *
	 * @param string $route_namespace Route namespace.
	 * @param string $route           Route regex.
	 * @return string
	 */
	public static function full_route( string $route_namespace, string $route ): string {
		return '/' . trim( $route_namespace, '/' ) . '/' . trim( $route, '/' );
	}

	/**
	 * Whether the request is a method and route listed in ROUTES.
	 *
	 * Matches the way `WP_REST_Server` matches routes: anchored and case-insensitive.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return bool
	 */
	public static function is_write_route( WP_REST_Request $request ): bool {
		$method = $request->get_method();
		$path   = $request->get_route();
		foreach ( self::ROUTES as list( $route_namespace, $route, $methods ) ) {
			if ( ! in_array( $method, $methods, true ) ) {
				continue;
			}
			if ( preg_match( '@^' . self::full_route( $route_namespace, $route ) . '$@i', $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return a 503 for a listed write route while the freeze is on.
	 *
	 * @hook rest_pre_dispatch
	 *
	 * @param mixed           $result  Response from an earlier filter, or null.
	 * @param mixed           $server  REST server.
	 * @param WP_REST_Request $request REST request.
	 * @return mixed The unchanged `$result`, or a 503 WP_Error.
	 */
	public function refuse_frozen_write( $result, $server, $request ) {
		if ( null !== $result || ! self::is_write_route( $request ) || ! self::is_on() ) {
			return $result;
		}

		return new WP_Error( self::ERROR_CODE, self::message(), array( 'status' => 503 ) );
	}

	/**
	 * The message shown when a Firebase write is frozen.
	 *
	 * @return string
	 */
	private static function message(): string {
		/**
		 * Filters the message shown when a Firebase write is frozen.
		 *
		 * @param string $message Message.
		 */
		return (string) apply_filters(
			'prc_firebase_write_freeze_message',
			__( 'This feature is paused for scheduled maintenance. Please try again later.', 'prc-firebase' )
		);
	}
}
