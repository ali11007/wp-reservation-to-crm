<?php
/**
 * Immutable verified opaque browser/form context value object.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;

/**
 * Holds the derived BINARY(32) context_hash without exposing or retaining the raw cookie secret.
 */
final class FormContext {

	/**
	 * 32-byte binary HMAC-SHA256 context digest (for mc_hold_contexts / mc_slot_holds).
	 *
	 * @var string
	 */
	private string $context_hash;

	/**
	 * Lowercase 64-character hex representation of context_hash.
	 *
	 * @var string
	 */
	private string $context_hash_hex;

	/**
	 * Whether a new opaque context cookie was minted during the current flow.
	 *
	 * @var bool
	 */
	private bool $is_newly_issued;

	/**
	 * Constructor.
	 *
	 * @param string $context_hash    32-byte binary context_hash.
	 * @param bool   $is_newly_issued Whether this context was freshly minted.
	 * @throws InvalidArgumentException When context_hash is not exactly 32 binary bytes.
	 */
	public function __construct( string $context_hash, bool $is_newly_issued = false ) {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			throw new InvalidArgumentException( 'Context hash must be exactly 32 binary bytes.' );
		}

		$this->context_hash     = $context_hash;
		$this->context_hash_hex = bin2hex( $context_hash );
		$this->is_newly_issued  = $is_newly_issued;
	}

	/**
	 * Returns the 32-byte binary context_hash for BINARY(32) storage and cryptographic binding.
	 *
	 * @return string
	 */
	public function context_hash(): string {
		return $this->context_hash;
	}

	/**
	 * Returns the 64-character lowercase hexadecimal context_hash.
	 *
	 * @return string
	 */
	public function context_hash_hex(): string {
		return $this->context_hash_hex;
	}

	/**
	 * Returns whether this context was newly minted rather than verified from an existing cookie.
	 *
	 * @return bool
	 */
	public function is_newly_issued(): bool {
		return $this->is_newly_issued;
	}
}
