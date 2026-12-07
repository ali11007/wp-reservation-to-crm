<?php
/**
 * Unit tests for UUID binary/string conversion and cryptographic token/hash/HMAC helpers.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Uuid;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-003 UUID and cryptographic test vectors.
 */
final class UuidAndCryptoTest extends TestCase {

	/**
	 * Verifies RFC-4122 UUID string/binary conversion against deterministic byte vectors.
	 */
	public function test_uuid_string_and_binary_unit_vectors(): void {
		// RFC-4122 Appendix B DNS namespace UUID in network byte order (big-endian).
		$canonical_upper = '6BA7B810-9DAD-11D1-80B4-00C04FD430C8';
		$canonical_lower = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
		$expected_binary = hex2bin( '6ba7b8109dad11d180b400c04fd430c8' );

		$this->assertIsString( $expected_binary );
		$this->assertSame( 16, strlen( $expected_binary ) );
		$this->assertTrue( Uuid::is_valid( $canonical_upper ) );
		$this->assertTrue( Uuid::is_valid( $canonical_lower ) );
		$this->assertTrue( Uuid::is_valid_binary( $expected_binary ) );

		$this->assertSame( $expected_binary, Uuid::to_binary( $canonical_upper ) );
		$this->assertSame( $expected_binary, Uuid::to_binary( $canonical_lower ) );
		$this->assertSame( $canonical_lower, Uuid::from_binary( $expected_binary ) );
		$this->assertSame( $canonical_lower, Uuid::normalize( $canonical_upper ) );
	}

	/**
	 * Verifies generated v4 UUIDs comply with RFC-4122 version/variant bits and round-trip.
	 */
	public function test_uuid_v4_generation_and_binary_sorting(): void {
		$uuid   = Uuid::generate_v4();
		$binary = Uuid::to_binary( $uuid );

		$this->assertTrue( Uuid::is_valid( $uuid ) );
		$this->assertSame( 16, strlen( $binary ) );
		$this->assertSame( 0x40, ord( $binary[6] ) & 0xf0 );
		$this->assertSame( 0x80, ord( $binary[8] ) & 0xc0 );
		$this->assertSame( $uuid, Uuid::from_binary( $binary ) );

		$low  = Uuid::to_binary( '00000000-0000-0000-0000-000000000001' );
		$mid  = Uuid::to_binary( '7fffffff-ffff-4fff-8fff-ffffffffffff' );
		$high = Uuid::to_binary( '80000000-0000-4000-8000-000000000000' );

		$this->assertLessThan( 0, Uuid::compare_binary( $mid, $high ) );
		$this->assertSame(
			[ $low, $mid, $high ],
			Uuid::sort_binary( [ $high, $low, $mid, $low ] )
		);
	}

	/**
	 * Verifies invalid UUID strings and non-16-byte binaries throw InvalidArgumentException.
	 */
	public function test_uuid_rejects_malformed_inputs(): void {
		$this->assertFalse( Uuid::is_valid( '6ba7b8109dad11d180b400c04fd430c8' ) );
		$this->assertFalse( Uuid::is_valid( 'not-a-uuid' ) );
		$this->assertFalse( Uuid::is_valid_binary( 'short' ) );

		try {
			Uuid::to_binary( 'invalid-uuid' );
			$this->fail( 'Expected InvalidArgumentException for malformed UUID.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		Uuid::from_binary( str_repeat( "\x00", 15 ) );
	}

	/**
	 * Verifies SHA-256 and HMAC-SHA256 helpers against standard NIST/RFC-4231 test vectors.
	 */
	public function test_sha256_and_hmac_unit_vectors(): void {
		// NIST SHA-256 test vector for "abc".
		$expected_sha256_hex = 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad';
		$expected_sha256_bin = hex2bin( $expected_sha256_hex );

		$this->assertIsString( $expected_sha256_bin );
		$this->assertSame( 32, strlen( $expected_sha256_bin ) );
		$this->assertSame( $expected_sha256_bin, Crypto::hash_token( 'abc' ) );
		$this->assertSame( $expected_sha256_hex, Crypto::hash_token_hex( 'abc' ) );
		$this->assertTrue( Crypto::verify_token_hash( 'abc', $expected_sha256_bin ) );
		$this->assertFalse( Crypto::verify_token_hash( 'abd', $expected_sha256_bin ) );
		$this->assertFalse( Crypto::verify_token_hash( '', $expected_sha256_bin ) );
		$this->assertFalse( Crypto::verify_token_hash( 'abc', 'short' ) );

		// RFC 4231 Test Case 2 ("Jefe" / "what do ya want for nothing?").
		$expected_hmac_hex = '5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843';
		$expected_hmac_bin = hex2bin( $expected_hmac_hex );

		$this->assertIsString( $expected_hmac_bin );
		$this->assertSame( $expected_hmac_bin, Crypto::hmac_sha256( 'what do ya want for nothing?', 'Jefe' ) );
		$this->assertSame( $expected_hmac_hex, Crypto::hmac_sha256_hex( 'what do ya want for nothing?', 'Jefe' ) );
		$this->assertTrue( Crypto::verify_hmac( 'what do ya want for nothing?', 'Jefe', $expected_hmac_bin ) );
		$this->assertFalse( Crypto::verify_hmac( 'what do ya want for nothing?', 'wrong', $expected_hmac_bin ) );
	}

	/**
	 * Verifies token generation and context_hash derivation never expose raw tokens as hashes.
	 */
	public function test_token_generation_and_context_hash_derivation(): void {
		$token_a = Crypto::generate_token();
		$token_b = Crypto::generate_token();

		$this->assertSame( 64, strlen( $token_a ) );
		$this->assertTrue( ctype_xdigit( $token_a ) );
		$this->assertNotSame( $token_a, $token_b );

		$secret       = 'unit-test-hmac-secret';
		$context_hash = Crypto::derive_context_hash( $token_a, $secret );

		$this->assertSame( 32, strlen( $context_hash ) );
		$this->assertNotSame( $token_a, $context_hash );
		$this->assertTrue( Crypto::verify_hmac( $token_a, $secret, $context_hash ) );
		$this->assertTrue( Crypto::equals( 'abc', 'abc' ) );
		$this->assertFalse( Crypto::equals( 'abc', 'def' ) );
		$this->assertSame( 'override-secret', Crypto::resolve_site_hmac_secret( 'override-secret' ) );
	}

	/**
	 * Verifies empty token/secret and low-entropy token requests fail loudly.
	 */
	public function test_crypto_rejects_empty_or_weak_inputs(): void {
		try {
			Crypto::generate_token( 8 );
			$this->fail( 'Expected InvalidArgumentException for <16-byte token entropy.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		try {
			Crypto::hash_token( '' );
			$this->fail( 'Expected InvalidArgumentException for empty raw token.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		try {
			Crypto::hmac_sha256( 'payload', '' );
			$this->fail( 'Expected InvalidArgumentException for empty HMAC secret.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		if ( ! function_exists( 'wp_salt' ) && ! defined( 'AUTH_KEY' ) ) {
			$this->expectException( RuntimeException::class );
			Crypto::resolve_site_hmac_secret();
		}
	}
}
