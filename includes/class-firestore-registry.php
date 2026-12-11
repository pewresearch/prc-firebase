<?php
/**
 * Named Firestore database registry for PRC Firebase.
 *
 * Maps logical Firestore names (profiles, …) to the environment-specific VIP
 * constants that hold the database ID. Same prod vs `__DEV` rule as
 * {@see Database_Registry}, which maps Realtime Database names to URLs.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use WP_Error;

/**
 * Resolves logical Firestore names to database IDs for the current environment.
 */
final class Firestore_Registry {
	public const PROFILES = 'profiles';

	/**
	 * Logical name => production constant name (`__DEV` is appended outside production).
	 */
	private const CONSTANTS = array(
		self::PROFILES => 'PRC_PLATFORM_FIREBASE_PROFILES_DB',
	);

	/**
	 * Process-wide cache keyed by environment type.
	 *
	 * @var array<string, self>
	 */
	private static $instances = array();

	/**
	 * Resolved name => database ID map for this environment.
	 *
	 * @var array<string, string>
	 */
	private $database_ids;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $database_ids Resolved name => database ID map.
	 */
	private function __construct( array $database_ids ) {
		$this->database_ids = $database_ids;
	}

	/**
	 * Registry for the current WordPress environment.
	 *
	 * @return self
	 */
	public static function from_wordpress(): self {
		return self::for_environment( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production' );
	}

	/**
	 * Registry for an explicit environment type (testable).
	 *
	 * @param string $environment WordPress environment type (`production`, `staging`, …).
	 * @return self
	 */
	public static function for_environment( string $environment ): self {
		if ( ! isset( self::$instances[ $environment ] ) ) {
			$suffix       = 'production' === $environment ? '' : '__DEV';
			$database_ids = array();
			foreach ( self::CONSTANTS as $name => $base ) {
				$value = defined( $base . $suffix ) ? constant( $base . $suffix ) : null;
				if ( is_string( $value ) && '' !== $value ) {
					$database_ids[ $name ] = $value;
				}
			}
			self::$instances[ $environment ] = new self( $database_ids );
		}

		return self::$instances[ $environment ];
	}

	/**
	 * Reset the process cache (for tests).
	 *
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$instances = array();
	}

	/**
	 * Resolve a logical Firestore name to its database ID.
	 *
	 * @param string $name Logical Firestore name.
	 * @return string|WP_Error Database ID, or WP_Error when unknown / unconfigured.
	 */
	public function get_database_id( string $name ) {
		if ( ! isset( self::CONSTANTS[ $name ] ) ) {
			return new WP_Error(
				'firebase_unknown_firestore',
				sprintf( 'Unknown Firestore database name: %s', $name )
			);
		}

		if ( ! isset( $this->database_ids[ $name ] ) ) {
			return new WP_Error(
				'firebase_firestore_unconfigured',
				sprintf( 'Firestore database "%s" is not configured.', $name )
			);
		}

		return $this->database_ids[ $name ];
	}
}
