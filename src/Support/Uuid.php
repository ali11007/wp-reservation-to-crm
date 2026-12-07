<?php
/**
 * RFC-4122 network-byte-order UUID conversion, validation, and ordering helpers.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

use InvalidArgumentException;

/**
 * Converts between canonical UUID strings and BINARY(16) network-byte-order representations.
 */
final class Uuid {

	/**
	 * Byte length of a binary UUID column (BINARY(16)).
	 *
	 * @var int
	 */
	public const BINARY_LENGTH = 16;

	/**
	 * Character length of a canonical hyphenated UUID string.
	 *
	 * @var int
	 */
	public const STRING_LENGTH = 36;

	/**
	 * Generates a cryptographically random RFC-4122 version 4 UUID string.
	 *
	 * @return string Canonical lowercase 8-4-4-4-12 UUID string.
	 */
	public static function generate_v4(): string {
		return self::from_binary( self::generate_v4_binary() );
	}

	/**
	 * Generates a cryptographically random RFC-4122 version 4 UUID in 16-byte network byte order.
	 *
	 * @return string 16-byte binary UUID.
	 */
	public static function generate_v4_binary(): string {
		$bytes    = random_bytes( self::BINARY_LENGTH );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 ); // Version 4.
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 ); // RFC-4122 variant 10xx.

		return $bytes;
	}

	/**
	 * Checks whether a string matches the canonical hyphenated UUID format (8-4-4-4-12 hex).
	 *
	 * @param string $uuid Candidate UUID string.
	 * @return bool
	 */
	public static function is_valid( string $uuid ): bool {
		return 1 === preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
			$uuid
		);
	}

	/**
	 * Checks whether a string is a 16-byte binary UUID.
	 *
	 * @param string $binary Candidate binary UUID.
	 * @return bool
	 */
	public static function is_valid_binary( string $binary ): bool {
		return self::BINARY_LENGTH === strlen( $binary );
	}

	/**
	 * Normalizes a valid UUID string to canonical lowercase format.
	 *
	 * @param string $uuid Candidate UUID string.
	 * @return string Lowercase canonical UUID string.
	 * @throws InvalidArgumentException When the UUID string is malformed.
	 */
	public static function normalize( string $uuid ): string {
		return self::from_binary( self::to_binary( $uuid ) );
	}

	/**
	 * Converts a canonical UUID string to 16-byte RFC-4122 network-byte-order binary.
	 *
	 * @param string $uuid Canonical UUID string.
	 * @return string 16-byte binary string.
	 * @throws InvalidArgumentException When the UUID string is malformed.
	 */
	public static function to_binary( string $uuid ): string {
		if ( ! self::is_valid( $uuid ) ) {
			throw new InvalidArgumentException( 'Invalid canonical UUID string.' );
		}

		$hex    = str_replace( '-', '', strtolower( $uuid ) );
		$binary = hex2bin( $hex );

		if ( false === $binary || self::BINARY_LENGTH !== strlen( $binary ) ) {
			throw new InvalidArgumentException( 'Failed to decode UUID hex representation.' );
		}

		return $binary;
	}

	/**
	 * Converts a 16-byte RFC-4122 network-byte-order binary string to canonical lowercase UUID string.
	 *
	 * @param string $binary 16-byte binary UUID.
	 * @return string Canonical lowercase UUID string.
	 * @throws InvalidArgumentException When the binary value is not exactly 16 bytes.
	 */
	public static function from_binary( string $binary ): string {
		if ( ! self::is_valid_binary( $binary ) ) {
			throw new InvalidArgumentException( 'Binary UUID must be exactly 16 bytes.' );
		}

		$hex = bin2hex( $binary );

		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
	}

	/**
	 * Compares two 16-byte binary UUIDs in unsigned byte order matching MySQL BINARY(16) sorting.
	 *
	 * @param string $left  First 16-byte binary UUID.
	 * @param string $right Second 16-byte binary UUID.
	 * @return int Negative if left < right, zero if equal, positive if left > right.
	 * @throws InvalidArgumentException When either operand is not 16 bytes.
	 */
	public static function compare_binary( string $left, string $right ): int {
		if ( ! self::is_valid_binary( $left ) || ! self::is_valid_binary( $right ) ) {
			throw new InvalidArgumentException( 'Binary UUID comparison requires 16-byte values.' );
		}

		return strcmp( $left, $right );
	}

	/**
	 * Deduplicates and sorts 16-byte binary UUIDs in ascending binary order for deadlock-free multi-row locks.
	 *
	 * @param string[] $binary_uuids List of 16-byte binary UUIDs.
	 * @return string[] Unique binary UUIDs sorted ascending by byte value.
	 * @throws InvalidArgumentException When any element is not a 16-byte binary UUID.
	 */
	public static function sort_binary( array $binary_uuids ): array {
		$unique = [];

		foreach ( $binary_uuids as $binary ) {
			if ( ! is_string( $binary ) || ! self::is_valid_binary( $binary ) ) {
				throw new InvalidArgumentException( 'Every slot/entity binary UUID must be a 16-byte string.' );
			}

			$unique[ $binary ] = $binary;
		}

		$sorted = array_values( $unique );
		usort( $sorted, 'strcmp' );

		return $sorted;
	}
}
