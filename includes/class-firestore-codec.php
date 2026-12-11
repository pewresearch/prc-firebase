<?php
/**
 * Firestore typed-value codec.
 *
 * The Firestore REST API wraps every field value in a typed object
 * (`{"stringValue": "a"}`, `{"integerValue": "1"}`, …). This is the one place
 * that converts between those objects and plain PHP values.
 *
 * @package PRC\Platform\Firebase
 */

namespace PRC\Platform\Firebase;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;
use UnexpectedValueException;

/**
 * Encodes PHP values to Firestore `Value` objects and decodes them back.
 *
 * | PHP                          | Firestore                    |
 * | ---------------------------- | ---------------------------- |
 * | `null`                       | `nullValue`                  |
 * | `bool`                       | `booleanValue`               |
 * | `int`                        | `integerValue` (JSON string) |
 * | `float`                      | `doubleValue`                |
 * | `string`                     | `stringValue`                |
 * | `DateTimeInterface`          | `timestampValue` (UTC)       |
 * | list array                   | `arrayValue`                 |
 * | associative array, stdClass  | `mapValue`                   |
 *
 * Timestamps decode to `DateTimeImmutable` in UTC, truncated to microseconds.
 * An empty PHP array encodes as an empty `arrayValue`; pass `new stdClass()`
 * for an empty map.
 */
final class Firestore_Codec {
	private const TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.u\Z';

	/**
	 * Encode a map of PHP values as Firestore document `fields`.
	 *
	 * @param array<string, mixed>|stdClass $fields Field name => value.
	 * @return array<string, array<string, mixed>>|stdClass `stdClass` when empty, so it encodes as a JSON object.
	 */
	public static function encode_fields( $fields ) {
		$encoded = array();
		foreach ( (array) $fields as $name => $value ) {
			$encoded[ (string) $name ] = self::encode( $value );
		}
		return empty( $encoded ) ? new stdClass() : $encoded;
	}

	/**
	 * Decode Firestore document `fields` to a map of PHP values.
	 *
	 * @param array<string, array<string, mixed>> $fields Encoded fields.
	 * @return array<string, mixed>
	 * @throws UnexpectedValueException When a value has an unsupported type.
	 */
	public static function decode_fields( array $fields ): array {
		$decoded = array();
		foreach ( $fields as $name => $value ) {
			$decoded[ $name ] = self::decode( $value );
		}
		return $decoded;
	}

	/**
	 * Encode one PHP value as a Firestore `Value`.
	 *
	 * @param mixed $value PHP value.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When the value has no Firestore type.
	 */
	public static function encode( $value ): array {
		if ( null === $value ) {
			return array( 'nullValue' => null );
		}
		if ( is_bool( $value ) ) {
			return array( 'booleanValue' => $value );
		}
		if ( is_int( $value ) ) {
			return array( 'integerValue' => (string) $value );
		}
		if ( is_float( $value ) ) {
			return array( 'doubleValue' => self::encode_double( $value ) );
		}
		if ( is_string( $value ) ) {
			return array( 'stringValue' => $value );
		}
		if ( $value instanceof DateTimeInterface ) {
			$utc = DateTimeImmutable::createFromInterface( $value )->setTimezone( new DateTimeZone( 'UTC' ) );
			return array( 'timestampValue' => $utc->format( self::TIMESTAMP_FORMAT ) );
		}
		if ( is_array( $value ) && array_is_list( $value ) ) {
			if ( empty( $value ) ) {
				return array( 'arrayValue' => new stdClass() );
			}
			return array( 'arrayValue' => array( 'values' => array_map( array( self::class, 'encode' ), $value ) ) );
		}
		if ( is_array( $value ) || $value instanceof stdClass ) {
			$fields = self::encode_fields( $value );
			return array( 'mapValue' => $fields instanceof stdClass ? $fields : array( 'fields' => $fields ) );
		}

		throw new InvalidArgumentException(
			sprintf( 'Firestore cannot store a value of type %s.', get_debug_type( $value ) )
		);
	}

	/**
	 * Decode one Firestore `Value` to a PHP value.
	 *
	 * @param array<string, mixed> $value Firestore value object.
	 * @return mixed
	 * @throws UnexpectedValueException When the value has an unsupported type.
	 */
	public static function decode( array $value ) {
		$type = array_key_first( $value );
		$raw  = null === $type ? null : $value[ $type ];

		return match ( $type ) {
			'nullValue'      => null,
			'booleanValue'   => (bool) $raw,
			'integerValue'   => (int) $raw,
			'doubleValue'    => self::decode_double( $raw ),
			'stringValue'    => (string) $raw,
			'timestampValue' => ( new DateTimeImmutable( (string) $raw ) )->setTimezone( new DateTimeZone( 'UTC' ) ),
			'arrayValue'     => array_map( array( self::class, 'decode' ), $raw['values'] ?? array() ),
			'mapValue'       => self::decode_fields( $raw['fields'] ?? array() ),
			default          => throw new UnexpectedValueException(
				sprintf( 'Unsupported Firestore value type: %s.', is_string( $type ) ? $type : 'none' )
			),
		};
	}

	/**
	 * JSON has no NaN or infinity, so proto3 JSON spells them as strings.
	 *
	 * @param float $value Value.
	 * @return float|string
	 */
	private static function encode_double( float $value ) {
		if ( is_nan( $value ) ) {
			return 'NaN';
		}
		if ( is_infinite( $value ) ) {
			return $value > 0 ? 'Infinity' : '-Infinity';
		}
		return $value;
	}

	/**
	 * Inverse of {@see encode_double()}.
	 *
	 * @param mixed $raw JSON number or proto3 special string.
	 * @return float
	 */
	private static function decode_double( $raw ): float {
		return match ( $raw ) {
			'NaN'       => NAN,
			'Infinity'  => INF,
			'-Infinity' => -INF,
			default     => (float) $raw,
		};
	}
}
