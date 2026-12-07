<?php
/**
 * Immutable revision-impact request emitted when a service-doctor assignment changes (IMP-013 / CAL).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Support\Uuid;

/**
 * Carries affected service/doctor IDs and calendar revision transition metadata for downstream hold invalidation.
 */
final class AssignmentRevisionImpactRequest {

	/**
	 * Impact reason when a service-doctor assignment is removed.
	 *
	 * @var string
	 */
	public const REASON_ASSIGNMENT_REMOVED = 'assignment_removed';

	/**
	 * 16-byte binary service UUID.
	 *
	 * @var string
	 */
	private string $service_id_binary;

	/**
	 * Canonical hyphenated service UUID string.
	 *
	 * @var string
	 */
	private string $service_id;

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
	 * Impact reason identifier.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Doctor calendar revision prior to this assignment change.
	 *
	 * @var int
	 */
	private int $previous_doctor_revision;

	/**
	 * Doctor calendar revision after increment inside the same transaction.
	 *
	 * @var int
	 */
	private int $new_doctor_revision;

	/**
	 * Global scheduling revision active during the transaction.
	 *
	 * @var int
	 */
	private int $scheduling_revision;

	/**
	 * Constructor.
	 *
	 * @param string $service_id_binary        16-byte binary service UUID.
	 * @param string $doctor_id_binary         16-byte binary doctor UUID.
	 * @param string $reason                   Impact reason constant.
	 * @param int    $previous_doctor_revision Previous calendar revision.
	 * @param int    $new_doctor_revision      Incremented calendar revision.
	 * @param int    $scheduling_revision      Global scheduling revision.
	 * @throws CatalogValidationException When UUIDs or revision numbers are invalid.
	 */
	public function __construct(
		string $service_id_binary,
		string $doctor_id_binary,
		string $reason,
		int $previous_doctor_revision,
		int $new_doctor_revision,
		int $scheduling_revision
	) {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) || ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Service and doctor IDs must be 16-byte binary UUIDs.' );
		}

		if ( $previous_doctor_revision < 1 || $new_doctor_revision < $previous_doctor_revision || $scheduling_revision < 1 ) {
			throw new CatalogValidationException( 'Invalid revision numbers for assignment impact request.' );
		}

		$this->service_id_binary        = $service_id_binary;
		$this->service_id               = Uuid::from_binary( $service_id_binary );
		$this->doctor_id_binary         = $doctor_id_binary;
		$this->doctor_id                = Uuid::from_binary( $doctor_id_binary );
		$this->reason                   = $reason;
		$this->previous_doctor_revision = $previous_doctor_revision;
		$this->new_doctor_revision      = $new_doctor_revision;
		$this->scheduling_revision      = $scheduling_revision;
	}

	/**
	 * Returns 16-byte binary service UUID.
	 *
	 * @return string
	 */
	public function service_id_binary(): string {
		return $this->service_id_binary;
	}

	/**
	 * Returns canonical service UUID string.
	 *
	 * @return string
	 */
	public function service_id(): string {
		return $this->service_id;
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
	 * Returns canonical doctor UUID string.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns impact reason identifier.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Returns doctor calendar revision before increment.
	 *
	 * @return int
	 */
	public function previous_doctor_revision(): int {
		return $this->previous_doctor_revision;
	}

	/**
	 * Returns doctor calendar revision after increment.
	 *
	 * @return int
	 */
	public function new_doctor_revision(): int {
		return $this->new_doctor_revision;
	}

	/**
	 * Returns global scheduling revision.
	 *
	 * @return int
	 */
	public function scheduling_revision(): int {
		return $this->scheduling_revision;
	}
}
