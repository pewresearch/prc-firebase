<?php
/**
 * A resolved Realtime Database handle and the path prefix to use with it.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use Kreait\Firebase\Contract\Database;

/**
 * Returned by {@see \PRC\Platform\Firebase::get_database_target()}.
 */
final readonly class Database_Target {
	/**
	 * Constructor.
	 *
	 * @param Database $db        Realtime Database handle.
	 * @param string   $prefix    Path prefix: `{blogId}/` or `''`.
	 * @param string   $scope     Object-cache namespace for this database and prefix.
	 * @param bool     $is_legacy Whether this is the legacy source used before the name's URL is set.
	 */
	public function __construct(
		public Database $db,
		public string $prefix,
		public string $scope,
		public bool $is_legacy
	) {}

	/**
	 * Prefix a path relative to this name's data root.
	 *
	 * @param string $relative Path such as `quiz/123/groups`.
	 * @return string
	 */
	public function path( string $relative ): string {
		return $this->prefix . $relative;
	}
}
