<?php
/**
 * Immutable lease-serialization entity matching mc_hold_contexts (no raw browser secret or customer data).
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
 * Represents one row in mc_hold_contexts serializing a browser/form context's single active hold.
 */
final class HoldContextRecord {

	/**
	 * 32-byte binary HMAC/SHA-256 context digest.
	 *
	 * @var string
	 */
	private string $context_hash;

	/**
	 * Optional 16-byte binary UUID of the context's pointed slot, or null.
	 *
	 * @var string|null
	 */
	private ?string $current_slot_id_binary;

	/**
	 * Canonical hyphenated UUID of the pointed slot, or null.
	 *
	 * @var string|null
	 */
	private ?string $current_slot_id;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * UTC update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param string            $context_hash           32-byte binary context_hash.
	 * @param string|null       $current_slot_id_binary 16-byte binary slot UUID or null.
	 * @param DateTimeImmutable $created_at             UTC creation instant.
	 * @param DateTimeImmutable $updated_at             UTC update instant.
	 * @throws SlotStateException When context_hash or current_slot_id has invalid binary length.
	 */
	public function __construct(
		string $context_hash,
		?string $current_slot_id_binary,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			throw new SlotStateException( 'Hold context_hash must be a 32-byte binary hash.' );
		}

		if ( null !== $current_slot_id_binary && ! Uuid::is_valid_binary( $current_slot_id_binary ) ) {
			throw new SlotStateException( 'Hold context current_slot_id must be a 16-byte binary UUID or null.' );
		}

		$utc                          = new DateTimeZone( 'UTC' );
		$this->context_hash           = $context_hash;
		$this->current_slot_id_binary = $current_slot_id_binary;
		$this->current_slot_id        = null !== $current_slot_id_binary ? Uuid::from_binary( $current_slot_id_binary ) : null;
		$this->created_at             = $created_at->setTimezone( $utc );
		$this->updated_at             = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a HoldContextRecord from an associative mc_hold_contexts database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws SlotStateException When required columns are missing.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'context_hash', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new SlotStateException( sprintf( 'Missing required mc_hold_contexts column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$current_slot = null;
		if ( isset( $row['current_slot_id'] ) && is_string( $row['current_slot_id'] ) && '' !== $row['current_slot_id'] ) {
			$current_slot = $row['current_slot_id'];
		}

		return new self(
			(string) $row['context_hash'],
			$current_slot,
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
		);
	}

	/**
	 * Returns 32-byte binary context_hash.
	 *
	 * @return string
	 */
	public function context_hash(): string {
		return $this->context_hash;
	}

	/**
	 * Returns 16-byte binary pointed slot UUID, or null.
	 *
	 * @return string|null
	 */
	public function current_slot_id_binary(): ?string {
		return $this->current_slot_id_binary;
	}

	/**
	 * Returns canonical hyphenated pointed slot UUID string, or null.
	 *
	 * @return string|null
	 */
	public function current_slot_id(): ?string {
		return $this->current_slot_id;
	}

	/**
	 * Returns UTC creation instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}
}
