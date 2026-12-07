<?php
/**
 * Cryptographic random token, SHA-256 hash, and HMAC-SHA256 helpers.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Provides CSPRNG token generation, BINARY(32) SHA-256/HMAC hashing, and constant-time comparisons.
 */
final class Crypto {

	/**
	 * Default raw random byte count for opaque tokens (256 bits).
	 *
	 * @var int
	 */
	public const DEFAULT_TOKEN_BYTES = 32;

	/**
	 * Exact byte length of SHA-256 and HMAC-SHA256 digests stored in BINARY(32) columns.
	 *
	 * @var int
	 */
	public const DIGEST_BINARY_LENGTH = 32;

	/**
	 * Generates cryptographically secure random bytes.
	 *
	 * @param int $length Number of random bytes (must be positive).
	 * @return string Raw binary bytes.
	 * @throws InvalidArgumentException When length is not positive.
	 */
	public static function random_bytes( int $length = self::DEFAULT_TOKEN_BYTES ): string {
		if ( $length < 1 ) {
			throw new InvalidArgumentException( 'Random byte length must be at least 1.' );
		}

		return random_bytes( $length );
	}

	/**
	 * Generates an opaque lowercase hexadecimal cryptographic token.
	 *
	 * @param int $byte_length Number of random entropy bytes (minimum 16).
	 * @return string Opaque hex token (never persist raw tokens in storage/logs).
	 * @throws InvalidArgumentException When byte_length is below 16.
	 */
	public static function generate_token( int $byte_length = self::DEFAULT_TOKEN_BYTES ): string {
		if ( $byte_length < 16 ) {
			throw new InvalidArgumentException( 'Token entropy must be at least 16 bytes (128 bits).' );
		}

		return bin2hex( self::random_bytes( $byte_length ) );
	}

	/**
	 * Hashes a raw token into its 32-byte binary SHA-256 digest for BINARY(32) persistence.
	 *
	 * @param string $raw_token Non-empty raw opaque token.
	 * @return string 32-byte binary SHA-256 digest.
	 * @throws InvalidArgumentException When raw_token is empty.
	 */
	public static function hash_token( string $raw_token ): string {
		if ( '' === $raw_token ) {
			throw new InvalidArgumentException( 'Raw token cannot be empty when computing SHA-256 hash.' );
		}

		return hash( 'sha256', $raw_token, true );
	}

	/**
	 * Hashes a raw token into a 64-character lowercase hexadecimal SHA-256 digest.
	 *
	 * @param string $raw_token Non-empty raw opaque token.
	 * @return string 64-character hex digest.
	 * @throws InvalidArgumentException When raw_token is empty.
	 */
	public static function hash_token_hex( string $raw_token ): string {
		return bin2hex( self::hash_token( $raw_token ) );
	}

	/**
	 * Verifies a presented raw token against a persisted 32-byte binary SHA-256 hash in constant time.
	 *
	 * @param string $raw_token            Presented raw token.
	 * @param string $expected_binary_hash Persisted 32-byte binary digest.
	 * @return bool
	 */
	public static function verify_token_hash( string $raw_token, string $expected_binary_hash ): bool {
		if ( '' === $raw_token || self::DIGEST_BINARY_LENGTH !== strlen( $expected_binary_hash ) ) {
			return false;
		}

		return hash_equals( $expected_binary_hash, self::hash_token( $raw_token ) );
	}

	/**
	 * Computes a 32-byte binary HMAC-SHA256 digest.
	 *
	 * @param string $data   Non-empty input payload.
	 * @param string $secret Non-empty HMAC secret key.
	 * @return string 32-byte binary HMAC-SHA256 digest.
	 * @throws InvalidArgumentException When data or secret is empty.
	 */
	public static function hmac_sha256( string $data, string $secret ): string {
		if ( '' === $data ) {
			throw new InvalidArgumentException( 'HMAC input data cannot be empty.' );
		}

		if ( '' === $secret ) {
			throw new InvalidArgumentException( 'HMAC secret key cannot be empty.' );
		}

		return hash_hmac( 'sha256', $data, $secret, true );
	}

	/**
	 * Computes a 64-character lowercase hexadecimal HMAC-SHA256 digest.
	 *
	 * @param string $data   Non-empty input payload.
	 * @param string $secret Non-empty HMAC secret key.
	 * @return string 64-character hex HMAC-SHA256 digest.
	 * @throws InvalidArgumentException When data or secret is empty.
	 */
	public static function hmac_sha256_hex( string $data, string $secret ): string {
		return bin2hex( self::hmac_sha256( $data, $secret ) );
	}

	/**
	 * Verifies a 32-byte binary HMAC-SHA256 digest in constant time.
	 *
	 * @param string $data                 Input payload.
	 * @param string $secret               HMAC secret key.
	 * @param string $expected_binary_hmac Expected 32-byte binary HMAC digest.
	 * @return bool
	 */
	public static function verify_hmac( string $data, string $secret, string $expected_binary_hmac ): bool {
		if ( '' === $data || '' === $secret || self::DIGEST_BINARY_LENGTH !== strlen( $expected_binary_hmac ) ) {
			return false;
		}

		return hash_equals( $expected_binary_hmac, self::hmac_sha256( $data, $secret ) );
	}

	/**
	 * Derives the BINARY(32) context_hash from a raw browser/form context secret without persisting the raw value.
	 *
	 * @param string $raw_context Non-empty raw opaque context secret.
	 * @param string $secret      Non-empty site/plugin HMAC secret.
	 * @return string 32-byte binary context_hash.
	 * @throws InvalidArgumentException When raw_context or secret is empty.
	 */
	public static function derive_context_hash( string $raw_context, string $secret ): string {
		return self::hmac_sha256( $raw_context, $secret );
	}

	/**
	 * Constant-time string comparison wrapper.
	 *
	 * @param string $known         Expected string.
	 * @param string $user_supplied Untrusted string.
	 * @return bool
	 */
	public static function equals( string $known, string $user_supplied ): bool {
		return hash_equals( $known, $user_supplied );
	}

	/**
	 * Resolves the site HMAC secret from an explicit override, WordPress wp_salt('auth'), or AUTH_KEY.
	 *
	 * @param string|null $override Optional explicit secret override.
	 * @return string Non-empty HMAC secret.
	 * @throws RuntimeException When no non-empty secret can be resolved.
	 */
	public static function resolve_site_hmac_secret( ?string $override = null ): string {
		if ( null !== $override && '' !== $override ) {
			return $override;
		}

		if ( function_exists( 'wp_salt' ) ) {
			$salt = (string) wp_salt( 'auth' );
			if ( '' !== $salt ) {
				return $salt;
			}
		}

		if ( defined( 'AUTH_KEY' ) && is_string( AUTH_KEY ) && '' !== AUTH_KEY ) {
			return AUTH_KEY;
		}

		throw new RuntimeException( 'Site HMAC secret is unavailable.' );
	}
}
