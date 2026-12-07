<?php
/**
 * Immutable capacity-hold entity matching mc_slot_holds (opaque hashes only; zero customer fields).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one active lease row in mc_slot_holds without exposing raw context or token secrets.
 */
final class SlotHoldRecord {

	/**
	 * 16-byte binary slot UUID.
	 *
	 * @var string
	 */
	private string $slot_id_binary;

	/**
	 * Canonical hyphenated slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * 32-byte binary HMAC/SHA-256 hash of browser/form context secret.
	 *
	 * @var string
	 */
	private string $context_hash;

	/**
	 * 32-byte binary SHA-256 hash of opaque hold token.
	 *
	 * @var string
	 */
	private string $hold_token_hash;

	/**
	 * Explicit UTC issuance instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $issued_at;

	/**
	 * Explicit UTC expiration instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at;

	/**
	 * Constructor.
	 *
	 * @param string            $slot_id_binary  16-byte binary slot UUID.
	 * @param string            $context_hash    32-byte binary context hash.
	 * @param string            $hold_token_hash 32-byte binary hold-token hash.
	 * @param DateTimeImmutable $issued_at       UTC issuance timestamp.
	 * @param DateTimeImmutable $expires_at      UTC expiration timestamp.
	 * @throws SlotStateException When binary identifiers have invalid lengths.
	 */
	public function __construct(
		string $slot_id_binary,
		string $context_hash,
		string $hold_token_hash,
		DateTimeImmutable $issued_at,
		DateTimeImmutable $expires_at
	) {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new SlotStateException( 'Hold slot_id must be a 16-byte binary UUID.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			throw new SlotStateException( 'Hold context_hash must be a 32-byte binary hash.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $hold_token_hash ) ) {
			throw new SlotStateException( 'Hold token hash must be a 32-byte binary hash.' );
		}

		$utc                   = new DateTimeZone( 'UTC' );
		$this->slot_id_binary  = $slot_id_binary;
		$this->slot_id         = Uuid::from_binary( $slot_id_binary );
		$this->context_hash    = $context_hash;
		$this->hold_token_hash = $hold_token_hash;
		$this->issued_at       = $issued_at->setTimezone( $utc );
		$this->expires_at      = $expires_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a SlotHoldRecord from an associative mc_slot_holds database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws SlotStateException When required columns are missing or invalid.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'slot_id', 'context_hash', 'hold_token_hash', 'issued_at', 'expires_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new SlotStateException( sprintf( 'Missing required mc_slot_holds column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return new self(
			(string) $row['slot_id'],
			(string) $row['context_hash'],
			(string) $row['hold_token_hash'],
			InstantCodec::parse_db_utc( (string) $row['issued_at'] ),
			InstantCodec::parse_db_utc( (string) $row['expires_at'] )
		);
	}

	/**
	 * Returns 16-byte binary slot UUID.
	 *
	 * @return string
	 */
	public function slot_id_binary(): string {
		return $this->slot_id_binary;
	}

	/**
	 * Returns canonical hyphenated slot UUID string.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns 32-byte binary context hash.
	 *
	 * @return string
	 */
	public function context_hash(): string {
		return $this->context_hash;
	}

	/**
	 * Returns 32-byte binary hold-token hash.
	 *
	 * @return string
	 */
	public function hold_token_hash(): string {
		return $this->hold_token_hash;
	}

	/**
	 * Returns explicit UTC issuance instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function issued_at(): DateTimeImmutable {
		return $this->issued_at;
	}

	/**
	 * Returns explicit UTC expiration instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function expires_at(): DateTimeImmutable {
		return $this->expires_at;
	}
}
