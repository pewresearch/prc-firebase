<?php
/**
 * Named Realtime Database registry for PRC Firebase.
 *
 * One table describes each logical database (quiz-builder, user-accounts, …):
 * its URL constant, whether its data sits under a `{blogId}/` prefix, and the
 * legacy source callers use until that constant is set. Prod vs `__DEV`
 * resolution stays at this boundary.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use WP_Error;

/**
 * Resolves logical RTDB names for the current WordPress environment.
 */
final class Database_Registry {
	public const INTERACTIVE_FEATURES = 'interactive-features';
	public const QUIZ_BUILDER         = 'quiz-builder';
	public const DATASETS             = 'datasets';
	public const USER_ACCOUNTS        = 'user-accounts';
	public const USER_SURVEYS         = 'user-surveys';
	public const DATA_TABLE_BUILDER   = 'data-table-builder';
	public const EMAIL_BUILDER        = 'email-builder';

	/**
	 * Default HTTP timeouts (seconds) for every named database client.
	 *
	 * A slow or hung database fails fast instead of holding a PHP worker for
	 * the default HTTP timeout (PRC-1197). Callers that read large subtrees or
	 * run exports override per call; `0` removes a timeout.
	 */
	public const DEFAULT_HTTP_OPTIONS = array(
		'timeout'         => 3.0,
		'connect_timeout' => 1.0,
	);

	/**
	 * `legacy` value for names whose old data is in the service account
	 * project's default database (`$firebase->db`).
	 */
	private const DEFAULT_DATABASE = 'default';

	/**
	 * Logical name => primary constant, site scoping, and legacy source.
	 *
	 * `constant` is the production constant name; `__DEV` is appended outside
	 * production. `legacy` applies only while `constant` is unset: a constant
	 * name, {@see DEFAULT_DATABASE}, or null when the name has no legacy
	 * source. The PRC-138 cutover sets every primary URL; then the `legacy`
	 * column is deleted.
	 */
	private const DATABASES = array(
		self::INTERACTIVE_FEATURES => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_INTERACTIVE_FEATURES_DB',
			'site_scoped' => true,
			'legacy'      => 'PRC_PLATFORM_FIREBASE_INTERACTIVES_DB',
		),
		self::QUIZ_BUILDER         => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_QUIZ_BUILDER_DB',
			'site_scoped' => true,
			'legacy'      => self::DEFAULT_DATABASE,
		),
		self::USER_SURVEYS         => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_USER_SURVEYS_DB',
			'site_scoped' => true,
			'legacy'      => self::DEFAULT_DATABASE,
		),
		self::USER_ACCOUNTS        => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_USER_ACCOUNTS_DB',
			'site_scoped' => false,
			'legacy'      => self::DEFAULT_DATABASE,
		),
		self::EMAIL_BUILDER        => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_EMAIL_BUILDER_DB',
			'site_scoped' => false,
			'legacy'      => self::DEFAULT_DATABASE,
		),
		self::DATA_TABLE_BUILDER   => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_DATA_TABLE_BUILDER_DB',
			'site_scoped' => false,
			'legacy'      => null,
		),
		self::DATASETS             => array(
			'constant'    => 'PRC_PLATFORM_FIREBASE_DATASETS_DB',
			'site_scoped' => false,
			'legacy'      => null,
		),
	);

	/**
	 * Process-wide cache keyed by environment type.
	 *
	 * @var array<string, self>
	 */
	private static $instances = array();

	/**
	 * Suffix appended to every constant name: `''` in production, `__DEV` elsewhere.
	 *
	 * @var string
	 */
	private $suffix;

	/**
	 * Constructor.
	 *
	 * @param string $suffix Constant name suffix for this environment.
	 */
	private function __construct( string $suffix ) {
		$this->suffix = $suffix;
	}

	/**
	 * Registry for the current WordPress environment.
	 *
	 * @return self
	 */
	public static function from_wordpress(): self {
		$environment = function_exists( 'wp_get_environment_type' )
			? wp_get_environment_type()
			: 'production';

		return self::for_environment( $environment );
	}

	/**
	 * Registry for an explicit environment type (testable).
	 *
	 * @param string $environment WordPress environment type (`production`, `staging`, …).
	 * @return self
	 */
	public static function for_environment( string $environment ): self {
		if ( ! isset( self::$instances[ $environment ] ) ) {
			self::$instances[ $environment ] = new self( 'production' === $environment ? '' : '__DEV' );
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
	 * Resolve a logical database name to its primary URL.
	 *
	 * @param string $name Logical database name.
	 * @return string|WP_Error URL, or WP_Error when unknown / unconfigured.
	 */
	public function get_url( string $name ) {
		if ( ! isset( self::DATABASES[ $name ] ) ) {
			return self::unknown_database( $name );
		}

		$url = $this->resolve_constant( self::DATABASES[ $name ]['constant'] );
		if ( null === $url ) {
			return new WP_Error(
				'firebase_database_unconfigured',
				sprintf( 'Firebase database "%s" URL is not configured.', $name )
			);
		}

		return $url;
	}

	/**
	 * All configured name => primary URL pairs.
	 *
	 * @return array<string, string>
	 */
	public function get_urls(): array {
		$urls = array();
		foreach ( self::DATABASES as $name => $database ) {
			$url = $this->resolve_constant( $database['constant'] );
			if ( null !== $url ) {
				$urls[ $name ] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Path prefix for a name's data in its primary database.
	 *
	 * @param string $name Logical database name.
	 * @return string `{blogId}/` for site-scoped names, `''` otherwise.
	 */
	public function get_path_prefix( string $name ): string {
		if ( empty( self::DATABASES[ $name ]['site_scoped'] ) ) {
			return '';
		}
		return get_current_blog_id() . '/';
	}

	/**
	 * Resolve the legacy source a name uses while its primary URL is unset.
	 *
	 * @param string $name Logical database name.
	 * @return string|WP_Error|null Legacy URL, null for the default database,
	 *                              or WP_Error when unknown or without a legacy source.
	 */
	public function get_legacy_url( string $name ) {
		if ( ! isset( self::DATABASES[ $name ] ) ) {
			return self::unknown_database( $name );
		}

		$legacy = self::DATABASES[ $name ]['legacy'];
		if ( self::DEFAULT_DATABASE === $legacy ) {
			return null;
		}

		$url = null === $legacy ? null : $this->resolve_constant( $legacy );
		if ( null === $url ) {
			return new WP_Error(
				'firebase_database_unconfigured',
				sprintf( 'Firebase database "%s" has no configured URL or legacy source.', $name )
			);
		}

		return $url;
	}

	/**
	 * Read a URL constant for this environment.
	 *
	 * @param string $base Production constant name.
	 * @return string|null URL, or null when the constant is undefined or empty.
	 */
	private function resolve_constant( string $base ): ?string {
		$constant = $base . $this->suffix;
		if ( ! defined( $constant ) ) {
			return null;
		}
		$value = constant( $constant );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Error for a name that is not in the registry.
	 *
	 * @param string $name Logical database name.
	 * @return WP_Error
	 */
	private static function unknown_database( string $name ): WP_Error {
		return new WP_Error(
			'firebase_unknown_database',
			sprintf( 'Unknown Firebase database name: %s', $name )
		);
	}
}
