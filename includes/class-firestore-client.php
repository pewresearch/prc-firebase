<?php
/**
 * Firestore REST client for the PRC Platform.
 *
 * VIP PHP has no gRPC extension, so `google/cloud-firestore` and Kreait's
 * `createFirestore()` cannot run there. This client calls the Firestore v1
 * REST API with Guzzle, using an OAuth access token that `google/auth` mints
 * from the platform service account.
 *
 * @package PRC\Platform
 * @since   1.4.0
 */

namespace PRC\Platform;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use PRC\Platform\Firebase\Firestore_Codec;
use WP_Error;

/**
 * Reads and writes documents in one named Firestore database.
 *
 * Get an instance with `$firebase->get_firestore( 'profiles' )`. Every method
 * returns a `WP_Error` on failure. Error codes are `firestore_` plus the
 * lowercased Firestore status (`firestore_already_exists`,
 * `firestore_not_found`, `firestore_failed_precondition`, …), or
 * `firestore_http_error`, `firestore_unreachable`, `firestore_token`,
 * `firestore_invalid_path`, `firestore_invalid_write`,
 * `firestore_invalid_query`, `firestore_decode`. Error data carries
 * `http_status` and `firestore_status`, never a REST `status`, so an upstream
 * 403 does not become the reader's 403.
 *
 * Paths are relative to the database's documents root, for example
 * `users/{uid}` or `users/{uid}/subscriptions/{subId}`. Field values are plain
 * PHP values; {@see Firestore_Codec} converts them.
 *
 * Data shapes:
 *
 * - Document: what reads return.
 *   `array{ path: string, id: string, fields: array<string, mixed>, create_time: string, update_time: string }`
 * - Precondition: `array{ exists?: bool, update_time?: string }`, at most one
 *   key. `exists => false` means "create only"; `exists => true` means "the
 *   document must already exist". `update_time` is a document's `update_time`
 *   as read: the write fails with {@see ERROR_FAILED_PRECONDITION} when the
 *   document changed or was deleted since that read.
 * - Write: one of `update` or `delete` (a document path), plus the
 *   precondition keys.
 *   `array{ update?: string, delete?: string, fields?: array<string, mixed>, mask?: list<string>, server_timestamps?: list<string>, exists?: bool, update_time?: string }`
 *   Without `mask`, `update` replaces the whole document. With `mask`, only
 *   the listed field paths change; a listed path missing from `fields` is
 *   deleted. `server_timestamps` lists field paths set to the commit time
 *   (`REQUEST_TIME`).
 * - Query: `array{ collection: string, parent?: string, all_descendants?: bool,
 *   where?: list<array{0: string, 1: string, 2: mixed}>,
 *   order_by?: list<array{0: string, 1?: string}>, limit?: int, offset?: int }`.
 *   `all_descendants => true` with no `parent` is a collection-group query.
 *   `where` conditions are ANDed.
 */
final class Firestore_Client {
	public const SCOPE = 'https://www.googleapis.com/auth/datastore';

	public const TOKEN_CACHE_GROUP = 'prc_firebase';

	public const TOKEN_CACHE_TTL = 50 * 60;

	public const ERROR_ALREADY_EXISTS = 'firestore_already_exists';

	public const ERROR_NOT_FOUND = 'firestore_not_found';

	public const ERROR_FAILED_PRECONDITION = 'firestore_failed_precondition';

	private const API_HOST = 'https://firestore.googleapis.com';

	private const EMULATOR_TOKEN = 'owner';

	private const OPERATORS = array(
		'=='                 => 'EQUAL',
		'!='                 => 'NOT_EQUAL',
		'<'                  => 'LESS_THAN',
		'<='                 => 'LESS_THAN_OR_EQUAL',
		'>'                  => 'GREATER_THAN',
		'>='                 => 'GREATER_THAN_OR_EQUAL',
		'in'                 => 'IN',
		'not-in'             => 'NOT_IN',
		'array-contains'     => 'ARRAY_CONTAINS',
		'array-contains-any' => 'ARRAY_CONTAINS_ANY',
	);

	/**
	 * Decoded service account key.
	 *
	 * @var array<string, mixed>
	 */
	private $service_account;

	/**
	 * Google Cloud project ID, from the service account.
	 *
	 * @var string
	 */
	private $project_id;

	/**
	 * Firestore database ID.
	 *
	 * @var string
	 */
	private $database_id;

	/**
	 * Emulator `host:port`, or empty for the production API.
	 *
	 * @var string
	 */
	private $emulator_host;

	/**
	 * HTTP client for Firestore and the token endpoint.
	 *
	 * @var ClientInterface
	 */
	private $http;

	/**
	 * Access token for this request, once read or minted.
	 *
	 * @var string|null
	 */
	private $token = null;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $service_account Decoded service account key. `project_id` is required; `client_email` and `private_key` are needed unless `emulator_host` is set.
	 * @param string               $database_id     Firestore database ID.
	 * @param array<string, mixed> $options         `timeout` and `connect_timeout` (seconds), `emulator_host` (`host:port`).
	 * @param ClientInterface|null $http            HTTP client. Defaults to Guzzle with the given timeouts.
	 */
	public function __construct(
		#[\SensitiveParameter] array $service_account,
		string $database_id,
		array $options = array(),
		?ClientInterface $http = null
	) {
		$this->service_account = $service_account;
		$this->project_id      = is_string( $service_account['project_id'] ?? null ) ? $service_account['project_id'] : '';
		$this->database_id     = $database_id;
		$this->emulator_host   = is_string( $options['emulator_host'] ?? null ) ? trim( $options['emulator_host'] ) : '';
		$this->http            = $http ?? new Client( array_intersect_key( $options, array_flip( array( 'timeout', 'connect_timeout' ) ) ) );
	}

	/**
	 * Keep the key and token out of var_dump() and print_r().
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array(
			'project_id'    => $this->project_id,
			'database_id'   => $this->database_id,
			'emulator_host' => $this->emulator_host,
		);
	}

	/**
	 * Google Cloud project ID.
	 *
	 * @return string
	 */
	public function get_project_id(): string {
		return $this->project_id;
	}

	/**
	 * Firestore database ID.
	 *
	 * @return string
	 */
	public function get_database_id(): string {
		return $this->database_id;
	}

	/**
	 * Read one document.
	 *
	 * Uses batchGet, which reports a missing document explicitly. A plain GET
	 * returns the same 404 for a missing document and a missing database.
	 *
	 * @param string $path Document path.
	 * @return array|null|WP_Error Document, null when it does not exist, or WP_Error.
	 */
	public function get( string $path ) {
		$path = self::document_path( $path );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$documents = $this->batch_get( array( $path ) );
		return is_wp_error( $documents ) ? $documents : $documents[ $path ];
	}

	/**
	 * Read several documents in one request.
	 *
	 * @param string[] $paths Document paths.
	 * @return array<string, array|null>|WP_Error Path => document (null when missing), in request order.
	 */
	public function batch_get( array $paths ) {
		$names = array();
		foreach ( $paths as $path ) {
			$path = self::document_path( (string) $path );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			$names[ $this->document_name( $path ) ] = $path;
		}
		if ( empty( $names ) ) {
			return array();
		}

		$response = $this->request( ':batchGet', array( 'documents' => array_keys( $names ) ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$documents = array_fill_keys( array_values( $names ), null );
		foreach ( $response as $result ) {
			if ( ! isset( $result['found'] ) ) {
				continue;
			}
			$document = $this->decode_document( $result['found'] );
			if ( is_wp_error( $document ) ) {
				return $document;
			}
			$documents[ $document['path'] ] = $document;
		}

		return $documents;
	}

	/**
	 * Create a document. Fails with {@see ERROR_ALREADY_EXISTS} when it exists.
	 *
	 * @param string               $path              Document path.
	 * @param array<string, mixed> $fields            Field values.
	 * @param string[]             $server_timestamps Field paths to set to the commit time.
	 * @return array|WP_Error Commit result, see {@see commit()}.
	 */
	public function create( string $path, array $fields, array $server_timestamps = array() ) {
		return $this->commit(
			array(
				array(
					'update'            => $path,
					'fields'            => $fields,
					'server_timestamps' => $server_timestamps,
					'exists'            => false,
				),
			)
		);
	}

	/**
	 * Apply writes atomically: all succeed or none do.
	 *
	 * @param list<array<string, mixed>> $writes Writes (see the class docblock).
	 * @return array|WP_Error `array{ commit_time: string, write_results: list<array{ update_time: string|null, transform_results: list<mixed> }> }`.
	 */
	public function commit( array $writes ) {
		if ( empty( $writes ) ) {
			return new WP_Error( 'firestore_invalid_write', 'commit() needs at least one write.' );
		}

		$encoded = array();
		foreach ( $writes as $write ) {
			$item = $this->encode_write( (array) $write );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$encoded[] = $item;
		}

		$response = $this->request( ':commit', array( 'writes' => $encoded ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$results = array();
		try {
			foreach ( $response['writeResults'] ?? array() as $result ) {
				$results[] = array(
					'update_time'       => $result['updateTime'] ?? null,
					'transform_results' => array_map( array( Firestore_Codec::class, 'decode' ), $result['transformResults'] ?? array() ),
				);
			}
		} catch ( \Exception $e ) {
			return new WP_Error( 'firestore_decode', $e->getMessage() );
		}

		return array(
			'commit_time'   => (string) ( $response['commitTime'] ?? '' ),
			'write_results' => $results,
		);
	}

	/**
	 * Run a structured query.
	 *
	 * @param array<string, mixed> $query Query (see the class docblock).
	 * @return list<array>|WP_Error Matching documents.
	 */
	public function run_query( array $query ) {
		$structured = self::structured_query( $query );
		if ( is_wp_error( $structured ) ) {
			return $structured;
		}

		$suffix = ':runQuery';
		$parent = (string) ( $query['parent'] ?? '' );
		if ( '' !== $parent ) {
			$parent = self::document_path( $parent );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$suffix = '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $parent ) ) ) . $suffix;
		}

		$response = $this->request( $suffix, array( 'structuredQuery' => $structured ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$documents = array();
		foreach ( $response as $result ) {
			if ( ! isset( $result['document'] ) ) {
				continue;
			}
			$document = $this->decode_document( $result['document'] );
			if ( is_wp_error( $document ) ) {
				return $document;
			}
			$documents[] = $document;
		}

		return $documents;
	}

	/**
	 * Count the documents a query matches, through `:runAggregationQuery`.
	 *
	 * Firestore bills one read per 1,000 index entries counted, so this is far
	 * cheaper than reading the documents. `limit` and `offset` are ignored: a
	 * count covers every match. `order_by` is ignored too, unless `$ordered` is
	 * true.
	 *
	 * Without an order, live Firestore serves a count from an index that ends
	 * in the document name. A list's composite index ends in its sort field, so
	 * a count of the same filters fails with FAILED_PRECONDITION. Pass
	 * `$ordered` to keep the sort, and the list's index serves the count. The
	 * emulator accepts either. A document without the sort field is not counted,
	 * as it is not listed.
	 *
	 * @param array<string, mixed> $query   Query (see the class docblock).
	 * @param bool                 $ordered Keep `order_by` in the count.
	 * @return int|WP_Error
	 */
	public function count( array $query, bool $ordered = false ) {
		unset( $query['limit'], $query['offset'] );
		if ( ! $ordered ) {
			unset( $query['order_by'] );
		}
		$structured = self::structured_query( $query );
		if ( is_wp_error( $structured ) ) {
			return $structured;
		}

		$suffix = ':runAggregationQuery';
		$parent = (string) ( $query['parent'] ?? '' );
		if ( '' !== $parent ) {
			$parent = self::document_path( $parent );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$suffix = '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $parent ) ) ) . $suffix;
		}

		$response = $this->request(
			$suffix,
			array(
				'structuredAggregationQuery' => array(
					'structuredQuery' => $structured,
					'aggregations'    => array(
						array(
							'alias' => 'total',
							'count' => new \stdClass(),
						),
					),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		foreach ( $response as $result ) {
			$value = $result['result']['aggregateFields']['total']['integerValue'] ?? null;
			if ( null !== $value ) {
				return (int) $value;
			}
		}
		return new WP_Error( 'firestore_decode', 'The aggregation response had no count.' );
	}

	/**
	 * Validate and normalize a document path (an even number of non-empty segments).
	 *
	 * @param string $path Document path.
	 * @return string|WP_Error
	 */
	private static function document_path( string $path ) {
		$path     = trim( $path, '/' );
		$segments = explode( '/', $path );
		if ( '' === $path || 0 !== count( $segments ) % 2 || in_array( '', $segments, true ) ) {
			return new WP_Error( 'firestore_invalid_path', sprintf( 'Not a Firestore document path: "%s".', $path ) );
		}
		return $path;
	}

	/**
	 * Full resource name of the database.
	 *
	 * @return string
	 */
	private function database_name(): string {
		return 'projects/' . $this->project_id . '/databases/' . $this->database_id;
	}

	/**
	 * Full resource name of a document.
	 *
	 * @param string $path Normalized document path.
	 * @return string
	 */
	private function document_name( string $path ): string {
		return $this->database_name() . '/documents/' . $path;
	}

	/**
	 * Convert one Write to the REST shape.
	 *
	 * @param array<string, mixed> $write Write.
	 * @return array<string, mixed>|WP_Error
	 */
	private function encode_write( array $write ) {
		$is_update = isset( $write['update'] );
		if ( isset( $write['delete'] ) === $is_update ) {
			return new WP_Error( 'firestore_invalid_write', 'A write needs exactly one of "update" or "delete".' );
		}

		$path = self::document_path( (string) ( $is_update ? $write['update'] : $write['delete'] ) );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$encoded = array();
		if ( $is_update ) {
			try {
				$fields = Firestore_Codec::encode_fields( $write['fields'] ?? array() );
			} catch ( \InvalidArgumentException $e ) {
				return new WP_Error( 'firestore_invalid_write', $e->getMessage() );
			}
			$encoded['update'] = array(
				'name'   => $this->document_name( $path ),
				'fields' => $fields,
			);
			if ( isset( $write['mask'] ) ) {
				$encoded['updateMask'] = array( 'fieldPaths' => array_values( (array) $write['mask'] ) );
			}
			foreach ( (array) ( $write['server_timestamps'] ?? array() ) as $field_path ) {
				$encoded['updateTransforms'][] = array(
					'fieldPath'        => (string) $field_path,
					'setToServerValue' => 'REQUEST_TIME',
				);
			}
		} else {
			$encoded['delete'] = $this->document_name( $path );
		}

		if ( array_key_exists( 'update_time', $write ) ) {
			if ( isset( $write['exists'] ) || ! is_string( $write['update_time'] ) || '' === $write['update_time'] ) {
				return new WP_Error( 'firestore_invalid_write', 'Invalid precondition: a write takes "exists", or "update_time" as a non-empty string.' );
			}
			$encoded['currentDocument'] = array( 'updateTime' => $write['update_time'] );
		} elseif ( isset( $write['exists'] ) ) {
			$encoded['currentDocument'] = array( 'exists' => (bool) $write['exists'] );
		}

		return $encoded;
	}

	/**
	 * Convert a Query to a REST `structuredQuery`.
	 *
	 * @param array<string, mixed> $query Query.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function structured_query( array $query ) {
		$collection = is_string( $query['collection'] ?? null ) ? $query['collection'] : '';
		if ( '' === $collection || str_contains( $collection, '/' ) ) {
			return new WP_Error( 'firestore_invalid_query', 'A query needs a collection ID.' );
		}

		$structured = array(
			'from' => array(
				array(
					'collectionId'   => $collection,
					'allDescendants' => ! empty( $query['all_descendants'] ),
				),
			),
		);

		$filters = array();
		foreach ( (array) ( $query['where'] ?? array() ) as $condition ) {
			$filter = self::encode_filter( $condition );
			if ( is_wp_error( $filter ) ) {
				return $filter;
			}
			$filters[] = $filter;
		}
		if ( 1 === count( $filters ) ) {
			$structured['where'] = $filters[0];
		} elseif ( count( $filters ) > 1 ) {
			$structured['where'] = array(
				'compositeFilter' => array(
					'op'      => 'AND',
					'filters' => $filters,
				),
			);
		}

		foreach ( (array) ( $query['order_by'] ?? array() ) as $order ) {
			$order                   = array_values( (array) $order );
			$descending              = in_array( strtolower( (string) ( $order[1] ?? '' ) ), array( 'desc', 'descending' ), true );
			$structured['orderBy'][] = array(
				'field'     => array( 'fieldPath' => (string) $order[0] ),
				'direction' => $descending ? 'DESCENDING' : 'ASCENDING',
			);
		}

		if ( isset( $query['limit'] ) ) {
			$structured['limit'] = (int) $query['limit'];
		}
		if ( isset( $query['offset'] ) ) {
			$structured['offset'] = (int) $query['offset'];
		}

		return $structured;
	}

	/**
	 * Convert one `array( field, operator, value )` condition to a REST filter.
	 *
	 * @param mixed $condition Condition.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function encode_filter( $condition ) {
		if ( ! is_array( $condition ) || 3 !== count( $condition ) ) {
			return new WP_Error( 'firestore_invalid_query', 'A where condition is array( field, operator, value ).' );
		}

		list( $field, $operator, $value ) = array_values( $condition );

		$op = self::OPERATORS[ $operator ] ?? ( in_array( $operator, self::OPERATORS, true ) ? $operator : null );
		if ( null === $op ) {
			return new WP_Error( 'firestore_invalid_query', sprintf( 'Unsupported query operator: %s.', (string) $operator ) );
		}

		// Firestore compares null only through IS_NULL / IS_NOT_NULL.
		if ( null === $value && in_array( $op, array( 'EQUAL', 'NOT_EQUAL' ), true ) ) {
			return array(
				'unaryFilter' => array(
					'op'    => 'EQUAL' === $op ? 'IS_NULL' : 'IS_NOT_NULL',
					'field' => array( 'fieldPath' => (string) $field ),
				),
			);
		}

		try {
			$encoded = Firestore_Codec::encode( $value );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'firestore_invalid_query', $e->getMessage() );
		}

		return array(
			'fieldFilter' => array(
				'field' => array( 'fieldPath' => (string) $field ),
				'op'    => $op,
				'value' => $encoded,
			),
		);
	}

	/**
	 * Convert a REST Document to a Document.
	 *
	 * @param array<string, mixed> $document REST document.
	 * @return array|WP_Error
	 */
	private function decode_document( array $document ) {
		$prefix = $this->database_name() . '/documents/';
		$name   = (string) ( $document['name'] ?? '' );
		$path   = str_starts_with( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : $name;

		try {
			$fields = Firestore_Codec::decode_fields( $document['fields'] ?? array() );
		} catch ( \Exception $e ) {
			return new WP_Error( 'firestore_decode', $e->getMessage() );
		}

		$segments = explode( '/', $path );

		return array(
			'path'        => $path,
			'id'          => (string) end( $segments ),
			'fields'      => $fields,
			'create_time' => (string) ( $document['createTime'] ?? '' ),
			'update_time' => (string) ( $document['updateTime'] ?? '' ),
		);
	}

	/**
	 * POST a JSON body to a documents endpoint and decode the JSON response.
	 *
	 * Retries once with a fresh token on 401, in case a cached token was revoked.
	 *
	 * @param string               $suffix Path after `.../documents` (for example `:commit`).
	 * @param array<string, mixed> $body   Request body.
	 * @param bool                 $retry  Whether a 401 may retry.
	 * @return array|WP_Error Decoded response.
	 */
	private function request( string $suffix, array $body, bool $retry = true ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$json = wp_json_encode( $body );
		if ( false === $json ) {
			return new WP_Error( 'firestore_invalid_write', 'The request could not be encoded as JSON.' );
		}

		$host = '' === $this->emulator_host ? self::API_HOST : 'http://' . $this->emulator_host;

		try {
			$response = $this->http->request(
				'POST',
				$host . '/v1/' . $this->database_name() . '/documents' . $suffix,
				array(
					'headers'     => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
					),
					'body'        => $json,
					'http_errors' => false,
				)
			);
		} catch ( GuzzleException $e ) {
			return new WP_Error( 'firestore_unreachable', $this->redact( 'Firestore request failed: ' . $e->getMessage() ) );
		}

		$status = $response->getStatusCode();
		if ( 401 === $status && $retry && '' === $this->emulator_host ) {
			$this->forget_token();
			return $this->request( $suffix, $body, false );
		}

		$decoded = json_decode( (string) $response->getBody(), true );
		$error   = self::find_error( $decoded );
		if ( $status >= 200 && $status < 300 && is_array( $decoded ) && null === $error ) {
			return $decoded;
		}

		$firestore_status = is_string( $error['status'] ?? null ) && preg_match( '/^[A-Z_]+$/', $error['status'] ) ? $error['status'] : '';
		$message          = is_string( $error['message'] ?? null ) && '' !== $error['message']
			? $error['message']
			: sprintf( 'Firestore returned HTTP %d.', $status );

		return new WP_Error(
			'' === $firestore_status ? 'firestore_http_error' : 'firestore_' . strtolower( $firestore_status ),
			$this->redact( $message ),
			array(
				'http_status'      => $status,
				'firestore_status' => $firestore_status,
			)
		);
	}

	/**
	 * Find a Google API error object. Streaming methods (batchGet, runQuery)
	 * wrap it in a list.
	 *
	 * @param mixed $decoded Decoded response body.
	 * @return array<string, mixed>|null
	 */
	private static function find_error( $decoded ): ?array {
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		if ( is_array( $decoded['error'] ?? null ) ) {
			return $decoded['error'];
		}
		foreach ( array_is_list( $decoded ) ? $decoded : array() as $item ) {
			if ( is_array( $item['error'] ?? null ) ) {
				return $item['error'];
			}
		}
		return null;
	}

	/**
	 * Return an access token: from memory, the object cache, or minted.
	 *
	 * @return string|WP_Error
	 */
	private function access_token() {
		if ( '' !== $this->emulator_host ) {
			return self::EMULATOR_TOKEN;
		}
		if ( null !== $this->token ) {
			return $this->token;
		}

		$cached = wp_cache_get( $this->token_cache_key(), self::TOKEN_CACHE_GROUP );
		if ( is_string( $cached ) && '' !== $cached ) {
			$this->token = $cached;
			return $cached;
		}

		try {
			$credentials = new ServiceAccountCredentials( self::SCOPE, $this->service_account );
			// `false` turns off google/auth's request logger, which could log the token response.
			$response = $credentials->fetchAuthToken( HttpHandlerFactory::build( $this->http, false ) );
		} catch ( \Throwable $e ) {
			// Exception text can quote the token endpoint response, so only the class is reported.
			return new WP_Error( 'firestore_token', sprintf( 'Could not mint a Firestore access token (%s).', get_class( $e ) ) );
		}

		$token = is_string( $response['access_token'] ?? null ) ? $response['access_token'] : '';
		if ( '' === $token ) {
			return new WP_Error( 'firestore_token', 'The token endpoint returned no access token.' );
		}

		$ttl = self::TOKEN_CACHE_TTL;
		if ( isset( $response['expires_in'] ) ) {
			$ttl = min( $ttl, (int) $response['expires_in'] - 60 );
		}
		if ( $ttl >= 300 ) {
			wp_cache_set( $this->token_cache_key(), $token, self::TOKEN_CACHE_GROUP, $ttl ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- 300 s to TOKEN_CACHE_TTL, never past the token's expiry.
		}

		$this->token = $token;
		return $token;
	}

	/**
	 * Drop the token from memory and the object cache.
	 *
	 * @return void
	 */
	private function forget_token(): void {
		$this->token = null;
		wp_cache_delete( $this->token_cache_key(), self::TOKEN_CACHE_GROUP );
	}

	/**
	 * One cache entry per service account key and scope.
	 *
	 * @return string
	 */
	private function token_cache_key(): string {
		$client_email = is_string( $this->service_account['client_email'] ?? null ) ? $this->service_account['client_email'] : '';
		$key_id       = is_string( $this->service_account['private_key_id'] ?? null ) ? $this->service_account['private_key_id'] : '';
		return 'firestore_token_' . md5( $client_email . '|' . $key_id . '|' . self::SCOPE );
	}

	/**
	 * Remove the current access token from a message.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private function redact( string $message ): string {
		if ( null === $this->token || '' === $this->token ) {
			return $message;
		}
		return str_replace( $this->token, '[redacted]', $message );
	}
}
