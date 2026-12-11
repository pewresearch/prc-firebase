<?php
/**
 * Local Firebase emulator switch for PRC Firebase.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use Google\Auth\FetchAuthTokenInterface;
use Kreait\Firebase\Factory;

/**
 * Points the server SDK and the `@prc/firebase` client at the Firebase Auth
 * and Realtime Database emulators in `bin/firebase/emulator/`.
 *
 * Active only when the WordPress environment type is `local` and the
 * `PRC_PLATFORM_FIREBASE_EMULATOR_HOST` env var is set. Everywhere else every
 * method is a no-op. In emulator mode the server accepts unsigned ID tokens,
 * so the local check must stay.
 */
final class Emulator {
	public const PROJECT_ID    = 'demo-prc-platform';
	public const AUTH_PORT     = 9099;
	public const DATABASE_PORT = 9000;

	/**
	 * Emulator host reachable from the PHP container (the Docker gateway or
	 * `host.docker.internal`). The browser cannot use it: the dev-env page is
	 * HTTPS, and browsers allow plain http only to localhost.
	 *
	 * @return string|null Host, or null when the emulators are not enabled.
	 */
	public static function get_host(): ?string {
		if ( 'local' !== wp_get_environment_type() || ! function_exists( 'vip_get_env_var' ) ) {
			return null;
		}
		$host = vip_get_env_var( 'PRC_PLATFORM_FIREBASE_EMULATOR_HOST', '' );
		return is_string( $host ) && '' !== $host ? $host : null;
	}

	/**
	 * Emulator host reachable from the browser. Defaults to loopback, where
	 * the emulators publish their ports on the developer machine.
	 *
	 * @return string Host.
	 */
	public static function get_browser_host(): string {
		$host = vip_get_env_var( 'PRC_PLATFORM_FIREBASE_EMULATOR_BROWSER_HOST', '' );
		return is_string( $host ) && '' !== $host ? $host : '127.0.0.1';
	}

	/**
	 * Kreait factory wired to the emulators.
	 *
	 * Kreait needs credentials for every API client, even against the
	 * emulators, and has no setter for them. The emulators give the `owner`
	 * token admin access, as a service account has in production.
	 *
	 * @return Factory|null Factory, or null when the emulators are not enabled.
	 */
	public static function create_factory(): ?Factory {
		$host = self::get_host();
		if ( null === $host ) {
			return null;
		}

		$_SERVER['FIREBASE_AUTH_EMULATOR_HOST']     = $host . ':' . self::AUTH_PORT;
		$_SERVER['FIREBASE_DATABASE_EMULATOR_HOST'] = $host . ':' . self::DATABASE_PORT;

		$owner = new class() implements FetchAuthTokenInterface {
			/**
			 * Emulator admin token.
			 *
			 * @param callable|null $http_handler Unused.
			 * @return array{access_token: string}
			 */
			public function fetchAuthToken( ?callable $http_handler = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return array( 'access_token' => 'owner' );
			}

			/**
			 * No cache key: the token never changes.
			 *
			 * @return string|null
			 */
			public function getCacheKey() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				return null;
			}

			/**
			 * Emulator admin token.
			 *
			 * @return array{access_token: string}
			 */
			public function getLastReceivedToken() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				return array( 'access_token' => 'owner' );
			}
		};

		$factory = ( new Factory() )->withProjectId( self::PROJECT_ID );
		( new \ReflectionProperty( Factory::class, 'googleAuthTokenCredentials' ) )->setValue( $factory, $owner );

		return $factory;
	}

	/**
	 * Replace the client app identity with the demo project and add the
	 * emulator endpoints read by `src/index.js`.
	 *
	 * @param array $config Client Firebase config.
	 * @return array Config, unchanged when the emulators are not enabled.
	 */
	public static function filter_client_config( array $config ): array {
		$host = self::get_host();
		if ( null === $host ) {
			return $config;
		}

		return array_merge(
			$config,
			array(
				'apiKey'      => 'demo-api-key',
				'authDomain'  => self::PROJECT_ID . '.firebaseapp.com',
				'databaseURL' => 'https://' . self::PROJECT_ID . '.firebaseio.com',
				'projectId'   => self::PROJECT_ID,
				'emulator'    => array(
					'host'         => self::get_browser_host(),
					'authPort'     => self::AUTH_PORT,
					'databasePort' => self::DATABASE_PORT,
				),
			)
		);
	}
}
