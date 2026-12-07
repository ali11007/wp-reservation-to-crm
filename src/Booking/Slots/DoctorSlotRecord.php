<?php
/**
 * Immutable capacity-row entity matching mc_doctor_slots without any customer, Person, or Deal fields.
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one persisted row in mc_doctor_slots (capacity one, no customer/CRM data).
 */
final class DoctorSlotRecord {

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
	 * 16-byte binary doctor UUID.
	 *
	 * @var string
	 */
	private string $doctor_id_binary;

	/**
	 * Canonical hyphenated doctor UUID string.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Derived Gregorian local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * Derived SQL local start time (HH:mm:ss).
	 *
	 * @var string
	 */
	private string $local_start_time;

	/**
	 * Authoritative UTC start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Authoritative UTC end instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Persisted state enum value (SlotState::PERSISTED_STATES).
	 *
	 * @var string
	 */
	private string $state;

	/**
	 * Whether slot is enabled in administrator calendar.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * 32-byte binary commit token SHA-256 hash when booking_in_progress, otherwise null.
	 *
	 * @var string|null
	 */
	private ?string $commit_token_hash;

	/**
	 * UTC commit-lease start timestamp when booking_in_progress, otherwise null.
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $commit_started_at;

	/**
	 * UTC commit-lease expiry timestamp when booking_in_progress, otherwise null.
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $commit_expires_at;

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
	 * @param string                 $slot_id_binary    16-byte binary slot UUID.
	 * @param string                 $doctor_id_binary  16-byte binary doctor UUID.
	 * @param string                 $local_date        Gregorian YYYY-MM-DD local date.
	 * @param string                 $local_start_time  24-hour HH:mm:ss local start time.
	 * @param DateTimeImmutable      $starts_at_utc     UTC start instant.
	 * @param DateTimeImmutable      $ends_at_utc       UTC end instant.
	 * @param string                 $state             Persisted state enum value.
	 * @param bool                   $enabled           Enabled flag.
	 * @param string|null            $commit_token_hash 32-byte binary commit token hash or null.
	 * @param DateTimeImmutable|null $commit_started_at Commit start UTC or null.
	 * @param DateTimeImmutable|null $commit_expires_at Commit expiry UTC or null.
	 * @param DateTimeImmutable      $created_at        Created UTC instant.
	 * @param DateTimeImmutable      $updated_at        Updated UTC instant.
	 * @throws SlotStateException When UUID, state, time ordering, or commit-lease invariants fail.
	 */
	public function __construct(
		string $slot_id_binary,
		string $doctor_id_binary,
		string $local_date,
		string $local_start_time,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $state,
		bool $enabled,
		?string $commit_token_hash,
		?DateTimeImmutable $commit_started_at,
		?DateTimeImmutable $commit_expires_at,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) || ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new SlotStateException( 'Slot and doctor IDs must be 16-byte binary UUIDs.' );
		}

		SlotState::assert_persisted_state( $state );

		$parsed_date = LocalDateTimeProjector::parse_local_date( $local_date );
		$parsed_time = LocalDateTimeProjector::parse_local_time( $local_start_time, false );

		$utc       = new DateTimeZone( 'UTC' );
		$start_utc = $starts_at_utc->setTimezone( $utc );
		$end_utc   = $ends_at_utc->setTimezone( $utc );

		if ( $end_utc <= $start_utc ) {
			throw new SlotStateException( 'Slot ends_at_utc must be strictly later than starts_at_utc.' );
		}

		if ( SlotState::BOOKING_IN_PROGRESS === $state ) {
			if (
				null === $commit_token_hash
				|| Crypto::DIGEST_BINARY_LENGTH !== strlen( $commit_token_hash )
				|| null === $commit_started_at
				|| null === $commit_expires_at
			) {
				throw new SlotStateException( 'A booking_in_progress slot requires a 32-byte commit token hash and commit timestamps.' );
			}
		} elseif ( null !== $commit_token_hash || null !== $commit_started_at || null !== $commit_expires_at ) {
			throw new SlotStateException( 'Commit lease fields may be populated only when state is booking_in_progress.' );
		}

		$this->slot_id_binary    = $slot_id_binary;
		$this->slot_id           = Uuid::from_binary( $slot_id_binary );
		$this->doctor_id_binary  = $doctor_id_binary;
		$this->doctor_id         = Uuid::from_binary( $doctor_id_binary );
		$this->local_date        = $parsed_date['formatted'];
		$this->local_start_time  = $parsed_time['formatted_hms'];
		$this->starts_at_utc     = $start_utc;
		$this->ends_at_utc       = $end_utc;
		$this->state             = $state;
		$this->enabled           = $enabled;
		$this->commit_token_hash = $commit_token_hash;
		$this->commit_started_at = null !== $commit_started_at ? $commit_started_at->setTimezone( $utc ) : null;
		$this->commit_expires_at = null !== $commit_expires_at ? $commit_expires_at->setTimezone( $utc ) : null;
		$this->created_at        = $created_at->setTimezone( $utc );
		$this->updated_at        = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a DoctorSlotRecord from an associative database row.
	 *
	 * @param array<string, mixed> $row Associative row from mc_doctor_slots.
	 * @return self
	 * @throws SlotStateException When required columns are missing or malformed.
	 */
	public static function from_row( array $row ): self {
		$required = [
			'slot_id',
			'doctor_id',
			'local_date',
			'local_start_time',
			'starts_at_utc',
			'ends_at_utc',
			'state',
			'enabled',
			'created_at',
			'updated_at',
		];

		foreach ( $required as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				throw new SlotStateException(
					sprintf(
						'Missing required mc_doctor_slots column "%s".',
						$col // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column name.
					)
				);
			}
		}

		$commit_hash    = isset( $row['commit_token_hash'] ) && is_string( $row['commit_token_hash'] ) && '' !== $row['commit_token_hash']
			? $row['commit_token_hash']
			: null;
		$commit_started = isset( $row['commit_started_at'] ) && is_string( $row['commit_started_at'] ) && '' !== $row['commit_started_at']
			? InstantCodec::parse_db_utc( $row['commit_started_at'] )
			: null;
		$commit_expires = isset( $row['commit_expires_at'] ) && is_string( $row['commit_expires_at'] ) && '' !== $row['commit_expires_at']
			? InstantCodec::parse_db_utc( $row['commit_expires_at'] )
			: null;

		return new self(
			(string) $row['slot_id'],
			(string) $row['doctor_id'],
			(string) $row['local_date'],
			(string) $row['local_start_time'],
			InstantCodec::parse_db_utc( (string) $row['starts_at_utc'] ),
			InstantCodec::parse_db_utc( (string) $row['ends_at_utc'] ),
			(string) $row['state'],
			1 === (int) $row['enabled'],
			$commit_hash,
			$commit_started,
			$commit_expires,
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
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
	 * Returns 16-byte binary doctor UUID.
	 *
	 * @return string
	 */
	public function doctor_id_binary(): string {
		return $this->doctor_id_binary;
	}

	/**
	 * Returns canonical hyphenated doctor UUID string.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns derived Gregorian local date (YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns derived SQL local start time (HH:mm:ss).
	 *
	 * @return string
	 */
	public function local_start_time(): string {
		return $this->local_start_time;
	}

	/**
	 * Returns UTC start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns UTC end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns persisted state value.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Returns whether the slot row is enabled.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns 32-byte binary commit token hash, or null.
	 *
	 * @return string|null
	 */
	public function commit_token_hash(): ?string {
		return $this->commit_token_hash;
	}

	/**
	 * Returns UTC commit start timestamp, or null.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function commit_started_at(): ?DateTimeImmutable {
		return $this->commit_started_at;
	}

	/**
	 * Returns UTC commit expiry timestamp, or null.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function commit_expires_at(): ?DateTimeImmutable {
		return $this->commit_expires_at;
	}

	/**
	 * Returns UTC creation timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Returns whether this slot is in a terminal or commit-locked state.
	 *
	 * @return bool
	 */
	public function is_terminal_or_locked(): bool {
		return SlotState::is_terminal_or_locked( $this->state );
	}

	/**
	 * Returns whether this slot is immediately selectable if no unexpired SlotHold exists.
	 *
	 * @param DateTimeImmutable $utc_now Reference UTC instant.
	 * @return bool
	 */
	public function is_selectable_without_hold( DateTimeImmutable $utc_now ): bool {
		$utc = $utc_now->setTimezone( new DateTimeZone( 'UTC' ) );

		return SlotState::AVAILABLE === $this->state
			&& $this->enabled
			&& $this->starts_at_utc > $utc;
	}
}
