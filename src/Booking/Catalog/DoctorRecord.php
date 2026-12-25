<?php
/**
 * Immutable Doctor domain entity matching mc_doctors.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one persisted doctor configuration record.
 */
final class DoctorRecord {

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
	 * Explicit three-locale doctor names.
	 *
	 * @var LocalizedNameSet
	 */
	private LocalizedNameSet $names;

	/**
	 * Whether the doctor is active and eligible for new bookings.
	 *
	 * @var bool
	 */
	private bool $is_active;

	/**
	 * Optional WordPress media attachment ID for doctor thumbnail.
	 *
	 * @var int|null
	 */
	private ?int $thumbnail_id;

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
	 * @param string            $doctor_id_binary 16-byte binary UUID.
	 * @param LocalizedNameSet  $names            Explicit localized names.
	 * @param bool              $is_active        Active status.
	 * @param DateTimeImmutable $created_at       UTC creation instant.
	 * @param DateTimeImmutable $updated_at       UTC update instant.
	 * @param int|null          $thumbnail_id     Optional WordPress image attachment ID.
	 * @throws CatalogValidationException When doctor_id_binary is not 16 bytes or thumbnail_id is invalid.
	 */
	public function __construct(
		string $doctor_id_binary,
		LocalizedNameSet $names,
		bool $is_active,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at,
		?int $thumbnail_id = null
	) {
		if ( ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Doctor ID must be a 16-byte binary UUID.' );
		}

		if ( null !== $thumbnail_id && $thumbnail_id < 1 ) {
			throw new CatalogValidationException( 'Doctor thumbnail attachment ID must be a positive integer.' );
		}

		$utc                    = new DateTimeZone( 'UTC' );
		$this->doctor_id_binary = $doctor_id_binary;
		$this->doctor_id        = Uuid::from_binary( $doctor_id_binary );
		$this->names            = $names;
		$this->is_active        = $is_active;
		$this->thumbnail_id     = $thumbnail_id;
		$this->created_at       = $created_at->setTimezone( $utc );
		$this->updated_at       = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a DoctorRecord from a mc_doctors associative database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws CatalogValidationException When required columns are missing or malformed.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'doctor_id', 'name_fa', 'name_ar', 'name_en', 'is_active', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new CatalogValidationException( sprintf( 'Missing required mc_doctors column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$thumbnail_id = array_key_exists( 'thumbnail_id', $row ) && null !== $row['thumbnail_id'] ? (int) $row['thumbnail_id'] : null;

		return new self(
			(string) $row['doctor_id'],
			new LocalizedNameSet(
				(string) $row['name_fa'],
				(string) $row['name_ar'],
				(string) $row['name_en']
			),
			1 === (int) $row['is_active'],
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] ),
			$thumbnail_id
		);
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
	 * Returns explicit three-locale names.
	 *
	 * @return LocalizedNameSet
	 */
	public function names(): LocalizedNameSet {
		return $this->names;
	}

	/**
	 * Returns whether the doctor is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->is_active;
	}

	/**
	 * Returns optional WordPress image attachment ID for the doctor thumbnail.
	 *
	 * @return int|null
	 */
	public function thumbnail_id(): ?int {
		return $this->thumbnail_id;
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
}
