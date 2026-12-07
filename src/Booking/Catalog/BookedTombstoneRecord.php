<?php
/**
 * Immutable terminal tombstone DTO persisted for future booked/needs_review_locked slots after doctor deletion (BR-020 / DB / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one immutable mc_booked_tombstones display marker without customer or CRM data.
 */
final class BookedTombstoneRecord {

	/**
	 * 16-byte binary tombstone UUID.
	 *
	 * @var string
	 */
	private string $tombstone_id_binary;

	/**
	 * Canonical hyphenated tombstone UUID string.
	 *
	 * @var string
	 */
	private string $tombstone_id;

	/**
	 * 16-byte binary deleted slot UUID.
	 *
	 * @var string
	 */
	private string $slot_id_binary;

	/**
	 * Canonical hyphenated deleted slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Optional 16-byte binary deleted doctor UUID.
	 *
	 * @var string|null
	 */
	private ?string $doctor_id_binary;

	/**
	 * Optional canonical doctor UUID string.
	 *
	 * @var string|null
	 */
	private ?string $doctor_id;

	/**
	 * Optional 16-byte binary service UUID.
	 *
	 * @var string|null
	 */
	private ?string $service_id_binary;

	/**
	 * Optional canonical service UUID string.
	 *
	 * @var string|null
	 */
	private ?string $service_id;

	/**
	 * Immutable three-locale deleted doctor names.
	 *
	 * @var LocalizedNameSet
	 */
	private LocalizedNameSet $doctor_names;

	/**
	 * Optional immutable three-locale service names.
	 *
	 * @var LocalizedNameSet|null
	 */
	private ?LocalizedNameSet $service_names;

	/**
	 * Slot UTC start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Slot UTC end instant (tombstone retention boundary).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Terminal state ('booked' or 'needs_review_locked').
	 *
	 * @var string
	 */
	private string $terminal_state;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * Constructor.
	 *
	 * @param string                $tombstone_id_binary 16-byte binary tombstone UUID.
	 * @param string                $slot_id_binary      16-byte binary slot UUID.
	 * @param string|null           $doctor_id_binary    Optional 16-byte binary doctor UUID.
	 * @param string|null           $service_id_binary   Optional 16-byte binary service UUID.
	 * @param LocalizedNameSet      $doctor_names        Immutable 3-locale doctor names.
	 * @param LocalizedNameSet|null $service_names       Optional 3-locale service names.
	 * @param DateTimeImmutable     $starts_at_utc       Slot UTC start instant.
	 * @param DateTimeImmutable     $ends_at_utc         Slot UTC end instant.
	 * @param string                $terminal_state      Terminal state ('booked' or 'needs_review_locked').
	 * @param DateTimeImmutable     $created_at          UTC creation instant.
	 * @throws CatalogValidationException When UUIDs, terminal state, or UTC bounds are invalid.
	 */
	public function __construct(
		string $tombstone_id_binary,
		string $slot_id_binary,
		?string $doctor_id_binary,
		?string $service_id_binary,
		LocalizedNameSet $doctor_names,
		?LocalizedNameSet $service_names,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $terminal_state,
		DateTimeImmutable $created_at
	) {
		if ( ! Uuid::is_valid_binary( $tombstone_id_binary ) || ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new CatalogValidationException( 'Tombstone and slot IDs must be 16-byte binary UUIDs.' );
		}

		if ( null !== $doctor_id_binary && ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Tombstone doctor ID must be null or a 16-byte binary UUID.' );
		}

		if ( null !== $service_id_binary && ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Tombstone service ID must be null or a 16-byte binary UUID.' );
		}

		if ( ! SlotState::is_terminal_tombstone_state( $terminal_state ) ) {
			throw new CatalogValidationException( 'Tombstone terminal_state must be booked or needs_review_locked.' );
		}

		$utc        = new DateTimeZone( 'UTC' );
		$starts_utc = $starts_at_utc->setTimezone( $utc );
		$ends_utc   = $ends_at_utc->setTimezone( $utc );
		if ( $ends_utc <= $starts_utc ) {
			throw new CatalogValidationException( 'Tombstone ends_at_utc must be strictly after starts_at_utc.' );
		}

		$this->tombstone_id_binary = $tombstone_id_binary;
		$this->tombstone_id        = Uuid::from_binary( $tombstone_id_binary );
		$this->slot_id_binary      = $slot_id_binary;
		$this->slot_id             = Uuid::from_binary( $slot_id_binary );
		$this->doctor_id_binary    = $doctor_id_binary;
		$this->doctor_id           = null !== $doctor_id_binary ? Uuid::from_binary( $doctor_id_binary ) : null;
		$this->service_id_binary   = $service_id_binary;
		$this->service_id          = null !== $service_id_binary ? Uuid::from_binary( $service_id_binary ) : null;
		$this->doctor_names        = $doctor_names;
		$this->service_names       = $service_names;
		$this->starts_at_utc       = $starts_utc;
		$this->ends_at_utc         = $ends_utc;
		$this->terminal_state      = $terminal_state;
		$this->created_at          = $created_at->setTimezone( $utc );
	}

	/**
	 * Hydrates an immutable BookedTombstoneRecord from a raw database row.
	 *
	 * @param array<string, mixed> $row Raw mc_booked_tombstones row.
	 * @return self
	 * @throws CatalogValidationException When required columns are missing or forbidden fields appear.
	 */
	public static function from_row( array $row ): self {
		try {
			DoctorSlotRepository::assert_no_customer_or_crm_fields( $row );
		} catch ( \Throwable $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		foreach ( [ 'tombstone_id', 'slot_id', 'doctor_name_fa', 'doctor_name_ar', 'doctor_name_en', 'starts_at_utc', 'ends_at_utc', 'terminal_state', 'created_at' ] as $required ) {
			if ( ! isset( $row[ $required ] ) || ! is_string( $row[ $required ] ) ) {
				throw new CatalogValidationException( 'Malformed tombstone row: missing required field.' );
			}
		}

		$doctor_names = LocalizedNameSet::from_array(
			[
				'fa' => $row['doctor_name_fa'],
				'ar' => $row['doctor_name_ar'],
				'en' => $row['doctor_name_en'],
			]
		);

		$service_names = null;
		$has_any_svc   = isset( $row['service_name_fa'] ) || isset( $row['service_name_ar'] ) || isset( $row['service_name_en'] );
		if ( $has_any_svc ) {
			$service_names = LocalizedNameSet::from_array(
				[
					'fa' => $row['service_name_fa'] ?? '',
					'ar' => $row['service_name_ar'] ?? '',
					'en' => $row['service_name_en'] ?? '',
				]
			);
		}

		$doctor_id_binary  = isset( $row['doctor_id'] ) && is_string( $row['doctor_id'] ) ? $row['doctor_id'] : null;
		$service_id_binary = isset( $row['service_id'] ) && is_string( $row['service_id'] ) ? $row['service_id'] : null;

		try {
			$starts_utc = InstantCodec::parse_db_utc( $row['starts_at_utc'] );
			$ends_utc   = InstantCodec::parse_db_utc( $row['ends_at_utc'] );
			$created    = InstantCodec::parse_db_utc( $row['created_at'] );
		} catch ( InvalidArgumentException | \Throwable $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( 'Invalid UTC timestamp in tombstone row.', 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return new self(
			$row['tombstone_id'],
			$row['slot_id'],
			$doctor_id_binary,
			$service_id_binary,
			$doctor_names,
			$service_names,
			$starts_utc,
			$ends_utc,
			$row['terminal_state'],
			$created
		);
	}

	/**
	 * Returns 16-byte binary tombstone UUID.
	 *
	 * @return string
	 */
	public function tombstone_id_binary(): string {
		return $this->tombstone_id_binary;
	}

	/**
	 * Returns canonical tombstone UUID string.
	 *
	 * @return string
	 */
	public function tombstone_id(): string {
		return $this->tombstone_id;
	}

	/**
	 * Returns 16-byte binary deleted slot UUID.
	 *
	 * @return string
	 */
	public function slot_id_binary(): string {
		return $this->slot_id_binary;
	}

	/**
	 * Returns canonical deleted slot UUID string.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns optional 16-byte binary doctor UUID.
	 *
	 * @return string|null
	 */
	public function doctor_id_binary(): ?string {
		return $this->doctor_id_binary;
	}

	/**
	 * Returns optional canonical doctor UUID string.
	 *
	 * @return string|null
	 */
	public function doctor_id(): ?string {
		return $this->doctor_id;
	}

	/**
	 * Returns optional 16-byte binary service UUID.
	 *
	 * @return string|null
	 */
	public function service_id_binary(): ?string {
		return $this->service_id_binary;
	}

	/**
	 * Returns optional canonical service UUID string.
	 *
	 * @return string|null
	 */
	public function service_id(): ?string {
		return $this->service_id;
	}

	/**
	 * Returns immutable three-locale doctor names.
	 *
	 * @return LocalizedNameSet
	 */
	public function doctor_names(): LocalizedNameSet {
		return $this->doctor_names;
	}

	/**
	 * Returns optional immutable three-locale service names.
	 *
	 * @return LocalizedNameSet|null
	 */
	public function service_names(): ?LocalizedNameSet {
		return $this->service_names;
	}

	/**
	 * Returns slot UTC start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns slot UTC end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns terminal state ('booked' or 'needs_review_locked').
	 *
	 * @return string
	 */
	public function terminal_state(): string {
		return $this->terminal_state;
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
	 * Returns whether the tombstone's slot end time has passed at the given UTC instant.
	 *
	 * @param DateTimeImmutable $utc_now Authoritative UTC instant.
	 * @return bool
	 */
	public function is_expired_at( DateTimeImmutable $utc_now ): bool {
		return $this->ends_at_utc <= $utc_now->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Serializes tombstone for safe administrator display without customer or CRM data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'tombstone_id'   => $this->tombstone_id,
			'slot_id'        => $this->slot_id,
			'doctor_id'      => $this->doctor_id,
			'service_id'     => $this->service_id,
			'doctor_names'   => $this->doctor_names->to_array(),
			'service_names'  => null !== $this->service_names ? $this->service_names->to_array() : null,
			'starts_at_utc'  => InstantCodec::format_api_utc( $this->starts_at_utc ),
			'ends_at_utc'    => InstantCodec::format_api_utc( $this->ends_at_utc ),
			'terminal_state' => $this->terminal_state,
			'created_at_utc' => InstantCodec::format_api_utc( $this->created_at ),
		];
	}
}
