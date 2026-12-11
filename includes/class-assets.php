<?php
/**
 * Assets registrar for PRC Firebase.
 *
 * Registers two client-side artifacts produced by this plugin:
 *
 *   1. The `@prc/firebase` script module (built from `src/index.js`),
 *      consumed via `import from '@prc/firebase'` and exposed to other
 *      blocks via the `requestToExternalModule` rule in
 *      [`dependency-extraction.js`](dependency-extraction.js).
 *      Client-side Firebase config is injected through the
 *      `script_module_data_@prc/firebase` filter so the module reads it
 *      from the inline `<script type="application/json"
 *      id="wp-script-module-data-@prc/firebase">` element WordPress emits.
 *
 *   2. The legacy `firebase` script handle (built from `src/compat/index.js`),
 *      which boots the Firebase JS SDK using the `compat/*` API and exposes
 *      `window.firebase`, `window.firebaseDb`, `window.firebaseAuth`, and
 *      `window.interactivesDb`. This is consumed via the existing
 *      `wp_enqueue_script( 'firebase' )` calls in prc-user-accounts,
 *      prc-legacy-content, prc-interactive-features, and prc-datasets.
 *      Required globals (`prcFirebaseConfig`, `prcFirebaseInteractivesConfig`)
 *      are localized onto that handle by `localize_firebase()`.
 *
 *   3. The `@prc/firebase/browser-messaging` script module (built from
 *      `src/browser-messaging/index.js`), consumed via
 *      `import from '@prc/firebase/browser-messaging'`. Depends on
 *      `@prc/firebase`. The FCM service worker is emitted as
 *      `build/firebase-messaging-sw.js` alongside `build/browser-messaging.min.js`.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

/**
 * Registers and localizes Firebase script + script module assets.
 *
 * @package PRC\Platform\Firebase
 */
class Assets {
	/**
	 * The script module handle for the modern @prc/firebase ES module.
	 *
	 * @var string
	 */
	const MODULE_HANDLE = '@prc/firebase';

	/**
	 * The classic script handle for the legacy firebase compat bundle.
	 *
	 * @var string
	 */
	const COMPAT_HANDLE = 'firebase';

	/**
	 * Script module handle for opt-in browser push / FCM helpers.
	 *
	 * @var string
	 */
	const BROWSER_MESSAGING_MODULE_HANDLE = '@prc/firebase/browser-messaging';

	/**
	 * Constructor.
	 *
	 * @param Loader|null $loader The loader instance.
	 */
	public function __construct( $loader = null ) {
		if ( null === $loader ) {
			return;
		}

		// Script module registration + client-side credentials.
		$loader->add_action( 'init', $this, 'register_script_module' );
		$loader->add_filter(
			'script_module_data_' . self::MODULE_HANDLE,
			$this,
			'filter_script_module_data'
		);

		// Legacy compat script registration + localized config globals.
		$loader->add_action( 'wp_enqueue_scripts', $this, 'register_compat_script', 0 );
		$loader->add_action( 'admin_enqueue_scripts', $this, 'register_compat_script', 0 );
		$loader->add_action( 'enqueue_block_editor_assets', $this, 'register_compat_script', 0 );
	}

	/**
	 * Register the modern @prc/firebase ES script module.
	 *
	 * @hook init
	 *
	 * @return void
	 */
	public function register_script_module(): void {
		$asset_path = plugin_dir_path( __DIR__ ) . 'build/module.min.asset.php';
		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset_file = include $asset_path;
		if ( ! is_array( $asset_file ) ) {
			return;
		}

		wp_register_script_module(
			self::MODULE_HANDLE,
			plugin_dir_url( __DIR__ ) . 'build/module.min.js',
			$asset_file['dependencies'] ?? array(),
			$asset_file['version'] ?? null
		);

		$this->register_browser_module( self::BROWSER_MESSAGING_MODULE_HANDLE, 'browser-messaging' );
	}

	/**
	 * Register the browser messaging script module.
	 *
	 * @param string $handle The handle of the script module.
	 * @param string $name The name of the script module.
	 * @return void
	 */
	private function register_browser_module( string $handle, string $name ): void {
		$asset_path = plugin_dir_path( __DIR__ ) . "build/{$name}.min.asset.php";
		if ( ! file_exists( $asset_path ) ) {
			return;
		}
		$asset_file = include $asset_path;
		if ( ! is_array( $asset_file ) ) {
			return;
		}
		wp_register_script_module(
			$handle,
			plugin_dir_url( __DIR__ ) . "build/{$name}.min.js",
			array_values(
				array_unique(
					array_merge(
						$asset_file['dependencies'] ?? array(),
						array( self::MODULE_HANDLE )
					) 
				) 
			),
			$asset_file['version'] ?? null
		);
	}

	/**
	 * Register the legacy `firebase` compat script and localize its config globals.
	 *
	 * @hook wp_enqueue_scripts (priority 0)
	 * @hook admin_enqueue_scripts (priority 0)
	 *
	 * @return void
	 */
	public function register_compat_script(): void {
		$asset_path = plugin_dir_path( __DIR__ ) . 'build/compat/index.asset.php';
		if ( file_exists( $asset_path ) ) {
			$asset_file = include $asset_path;
			if ( is_array( $asset_file ) ) {
				$registered = wp_register_script(
					self::COMPAT_HANDLE,
					plugin_dir_url( __DIR__ ) . 'build/compat/index.js',
					$asset_file['dependencies'] ?? array(),
					$asset_file['version'] ?? null,
					true
				);

				if ( $registered ) {
					$this->localize_firebase( self::COMPAT_HANDLE );
				}
			}
		}
	}

	/**
	 * Get the Firebase credentials for the given environment.
	 *
	 * @param string $environment The environment to get the credentials for.
	 * @return array|false The credentials or false if the credentials are not defined.
	 */
	private function get_keys( $environment ) {
		if (
			( ! defined( 'PRC_PLATFORM_FIREBASE_KEY' ) && ! defined( 'PRC_PLATFORM_FIREBASE_KEY__DEV' ) ) || 
			( ! defined( 'PRC_PLATFORM_FIREBASE_AUTH_DOMAIN' ) && ! defined( 'PRC_PLATFORM_FIREBASE_AUTH_DOMAIN__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_AUTH_DB' ) && ! defined( 'PRC_PLATFORM_FIREBASE_AUTH_DB__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_INTERACTIVES_DB' ) && ! defined( 'PRC_PLATFORM_FIREBASE_INTERACTIVES_DB__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_PROJECT_ID' ) && ! defined( 'PRC_PLATFORM_FIREBASE_PROJECT_ID__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_STORAGE_BUCKET' ) && ! defined( 'PRC_PLATFORM_FIREBASE_STORAGE_BUCKET__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_MESSAGING_SENDER_ID' ) && ! defined( 'PRC_PLATFORM_FIREBASE_MESSAGING_SENDER_ID__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_APP_ID' ) && ! defined( 'PRC_PLATFORM_FIREBASE_APP_ID__DEV' ) ) ||
			( ! defined( 'PRC_PLATFORM_FIREBASE_VAPID_KEY' ) && ! defined( 'PRC_PLATFORM_FIREBASE_VAPID_KEY__DEV' ) ) 
		) {
			return false;
		}
		// Force production credentials; flip back to `wp_get_environment_type()`
		// to point local dev at staging Firebase data.
		$keys = array(
			'apiKey'            => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_KEY : \PRC_PLATFORM_FIREBASE_KEY__DEV,
			'authDomain'        => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_AUTH_DOMAIN : \PRC_PLATFORM_FIREBASE_AUTH_DOMAIN__DEV,
			'databaseURL'       => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_AUTH_DB : \PRC_PLATFORM_FIREBASE_AUTH_DB__DEV,
			'projectId'         => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_PROJECT_ID : \PRC_PLATFORM_FIREBASE_PROJECT_ID__DEV,
			'storageBucket'     => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_STORAGE_BUCKET : \PRC_PLATFORM_FIREBASE_STORAGE_BUCKET__DEV,
			'messagingSenderId' => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_MESSAGING_SENDER_ID : \PRC_PLATFORM_FIREBASE_MESSAGING_SENDER_ID__DEV,
			'appId'             => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_APP_ID : \PRC_PLATFORM_FIREBASE_APP_ID__DEV,
			'interactivesDb'    => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_INTERACTIVES_DB : \PRC_PLATFORM_FIREBASE_INTERACTIVES_DB__DEV,
			'vapidKey'          => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_VAPID_KEY : \PRC_PLATFORM_FIREBASE_VAPID_KEY__DEV,
			'messagingSwUrl'    => plugin_dir_url( __DIR__ ) . 'build/firebase-messaging-sw.js',
		);
		return $keys;
	}

	/**
	 * Inject client-side Firebase credentials into the @prc/firebase
	 * script module's data payload.
	 *
	 * Read by `loadFirebaseConfig()` in `src/index.js` from the
	 * `wp-script-module-data-@prc/firebase` inline JSON element.
	 * `databaseTargets` maps each {@see Database_Registry} name whose URL is
	 * set to its `url` and path `prefix`, for `getDatabaseTarget()`.
	 * `writesFrozen` is {@see Write_Freeze::is_on()}, for `isWritesFrozen()`.
	 *
	 * @since 1.0.0
	 * @param array $data The data to localize.
	 * @return array
	 */
	public function filter_script_module_data( $data ) {
		$environment = wp_get_environment_type();
		$keys        = $this->get_keys( $environment );
		if ( ! $keys ) {
			return $data;
		}

		$registry = Database_Registry::from_wordpress();
		$targets  = array();
		foreach ( $registry->get_urls() as $name => $url ) {
			$targets[ $name ] = array(
				'url'    => $url,
				'prefix' => $registry->get_path_prefix( $name ),
			);
		}

		$data['apiKey']                     = $keys['apiKey'];
		$data['authDomain']                 = $keys['authDomain'];
		$data['databaseURL']                = $keys['databaseURL'];
		$data['projectId']                  = $keys['projectId'];
		$data['storageBucket']              = $keys['storageBucket'];
		$data['messagingSenderId']          = $keys['messagingSenderId'];
		$data['appId']                      = $keys['appId'];
		$data['swConfig']['vapidKey']       = $keys['vapidKey'];
		$data['swConfig']['messagingSwUrl'] = $keys['messagingSwUrl'];
		$data['databaseTargets']            = (object) $targets;
		$data['writesFrozen']               = Write_Freeze::is_on();

		return Emulator::filter_client_config( $data );
	}

	/**
	 * Localize Firebase config globals onto a registered script handle.
	 *
	 * Provides:
	 *   - `prcFirebaseConfig`             — main app credentials
	 *   - `prcFirebaseInteractivesConfig` — interactives database, read by
	 *     `src/compat/index.js`. Once the interactive-features URL is set,
	 *     `databaseURL` is that URL and `pathPrefix` is `{blogId}/`. While
	 *     it is unset, `databaseURL` is the legacy interactives URL and
	 *     `pathPrefix` is omitted.
	 *
	 * Moved verbatim from
	 * `prc-shared/includes/scripts/class-scripts.php::localize_firebase()`.
	 *
	 * @param string $script_slug The script handle to localize onto.
	 * @return void
	 */
	public function localize_firebase( string $script_slug ): void {
		$environment = wp_get_environment_type();
		$keys        = $this->get_keys( $environment );
		if ( ! $keys ) {
			return;
		}

		wp_localize_script(
			$script_slug,
			'prcFirebaseConfig',
			$keys
		);
		wp_localize_script(
			$script_slug,
			'prcFirebaseInteractivesConfig',
			$this->interactives_client_config( $keys['apiKey'], $keys['projectId'] )
		);
	}

	/**
	 * Config for `window.interactivesDb`.
	 *
	 * `pathPrefix` is present only after the interactive-features URL is set,
	 * so an unset constant localizes the same object as before.
	 *
	 * @param string $api_key    Web API key for this environment.
	 * @param string $project_id Firebase project id for this environment.
	 * @return array<string, string>
	 */
	private function interactives_client_config( string $api_key, string $project_id ): array {
		$registry = Database_Registry::from_wordpress();
		$name     = Database_Registry::INTERACTIVE_FEATURES;
		$primary  = $registry->get_url( $name );
		if ( is_wp_error( $primary ) ) {
			$environment = wp_get_environment_type();
			return array(
				'apiKey'      => $api_key,
				'databaseURL' => 'production' === $environment ? \PRC_PLATFORM_FIREBASE_INTERACTIVES_DB : \PRC_PLATFORM_FIREBASE_INTERACTIVES_DB__DEV,
				'projectId'   => $project_id,
			);
		}

		return array(
			'apiKey'      => $api_key,
			'databaseURL' => $primary,
			'projectId'   => $project_id,
			'pathPrefix'  => $registry->get_path_prefix( $name ),
		);
	}
}
