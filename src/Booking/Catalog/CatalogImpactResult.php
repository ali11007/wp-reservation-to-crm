<?php
/**
 * Immutable outcome DTO returned after executing a confirmed catalog impact operation (IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Reports exact invalidation counts, tombstone counts, affected doctors, and updated entities without customer data.
 */
final class CatalogImpactResult {

	/**
	 * Executed operation identifier.
	 *
	 * @var string
	 */
	private string $operation;

	/**
	 * Whether state changed (false for idempotent no-ops).
	 *
	 * @var bool
	 */
	private bool $mutated;

	/**
	 * Impact warning snapshot evaluated prior to execution.
	 *
	 * @var CatalogImpactWarning
	 */
	private CatalogImpactWarning $warning;

	/**
	 * Number of holds invalidated during execution.
	 *
	 * @var int
	 */
	private int $holds_invalidated_count;

	/**
	 * Number of unbooked configurable slots removed (doctor deletion).
	 *
	 * @var int
	 */
	private int $unbooked_slots_removed_count;

	/**
	 * Number of immutable terminal tombstones created (doctor deletion).
	 *
	 * @var int
	 */
	private int $tombstones_created_count;

	/**
	 * Canonical UUID strings of doctors whose holds/revisions/slots were affected.
	 *
	 * @var string[]
	 */
	private array $affected_doctor_ids;

	/**
	 * Updated doctor record when operation targeted a doctor (null on deletion or non-doctor ops).
	 *
	 * @var DoctorRecord|null
	 */
	private ?DoctorRecord $doctor;

	/**
	 * Updated service record when operation targeted a service (null on deletion or non-service ops).
	 *
	 * @var ServiceRecord|null
	 */
	private ?ServiceRecord $service;

	/**
	 * Canonical UUID strings of doctors added during assignment sync.
	 *
	 * @var string[]
	 */
	private array $added_doctor_ids;

	/**
	 * Canonical UUID strings of doctors removed during assignment removal/sync.
	 *
	 * @var string[]
	 */
	private array $removed_doctor_ids;

	/**
	 * Constructor.
	 *
	 * @param string               $operation                    Operation identifier.
	 * @param bool                 $mutated                      Mutation occurred flag.
	 * @param CatalogImpactWarning $warning                      Non-sensitive warning summary.
	 * @param int                  $holds_invalidated_count      Deleted holds count.
	 * @param int                  $unbooked_slots_removed_count Deleted unbooked slots count.
	 * @param int                  $tombstones_created_count     Created tombstones count.
	 * @param string[]             $affected_doctor_ids          Canonical affected doctor UUIDs.
	 * @param DoctorRecord|null    $doctor                       Optional updated doctor record.
	 * @param ServiceRecord|null   $service                      Optional updated service record.
	 * @param string[]             $added_doctor_ids             Added doctor UUIDs (sync).
	 * @param string[]             $removed_doctor_ids           Removed doctor UUIDs (unassign/sync).
	 */
	public function __construct(
		string $operation,
		bool $mutated,
		CatalogImpactWarning $warning,
		int $holds_invalidated_count,
		int $unbooked_slots_removed_count,
		int $tombstones_created_count,
		array $affected_doctor_ids,
		?DoctorRecord $doctor = null,
		?ServiceRecord $service = null,
		array $added_doctor_ids = [],
		array $removed_doctor_ids = []
	) {
		$this->operation                    = $operation;
		$this->mutated                      = $mutated;
		$this->warning                      = $warning;
		$this->holds_invalidated_count      = $holds_invalidated_count;
		$this->unbooked_slots_removed_count = $unbooked_slots_removed_count;
		$this->tombstones_created_count     = $tombstones_created_count;
		$this->affected_doctor_ids          = array_values( array_unique( $affected_doctor_ids ) );
		$this->doctor                       = $doctor;
		$this->service                      = $service;
		$this->added_doctor_ids             = array_values( $added_doctor_ids );
		$this->removed_doctor_ids           = array_values( $removed_doctor_ids );
	}

	/**
	 * Returns operation identifier.
	 *
	 * @return string
	 */
	public function operation(): string {
		return $this->operation;
	}

	/**
	 * Returns whether any mutation occurred.
	 *
	 * @return bool
	 */
	public function mutated(): bool {
		return $this->mutated;
	}

	/**
	 * Returns impact warning snapshot.
	 *
	 * @return CatalogImpactWarning
	 */
	public function warning(): CatalogImpactWarning {
		return $this->warning;
	}

	/**
	 * Returns number of invalidated holds.
	 *
	 * @return int
	 */
	public function holds_invalidated_count(): int {
		return $this->holds_invalidated_count;
	}

	/**
	 * Returns number of unbooked slots removed.
	 *
	 * @return int
	 */
	public function unbooked_slots_removed_count(): int {
		return $this->unbooked_slots_removed_count;
	}

	/**
	 * Returns number of immutable terminal tombstones created.
	 *
	 * @return int
	 */
	public function tombstones_created_count(): int {
		return $this->tombstones_created_count;
	}

	/**
	 * Returns canonical UUID strings of affected doctors.
	 *
	 * @return string[]
	 */
	public function affected_doctor_ids(): array {
		return $this->affected_doctor_ids;
	}

	/**
	 * Returns optional updated doctor record.
	 *
	 * @return DoctorRecord|null
	 */
	public function doctor(): ?DoctorRecord {
		return $this->doctor;
	}

	/**
	 * Returns optional updated service record.
	 *
	 * @return ServiceRecord|null
	 */
	public function service(): ?ServiceRecord {
		return $this->service;
	}

	/**
	 * Returns added doctor UUID strings.
	 *
	 * @return string[]
	 */
	public function added_doctor_ids(): array {
		return $this->added_doctor_ids;
	}

	/**
	 * Returns removed doctor UUID strings.
	 *
	 * @return string[]
	 */
	public function removed_doctor_ids(): array {
		return $this->removed_doctor_ids;
	}

	/**
	 * Serializes non-sensitive outcome summary for admin controllers/UI.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'operation'                    => $this->operation,
			'mutated'                      => $this->mutated,
			'holds_invalidated_count'      => $this->holds_invalidated_count,
			'unbooked_slots_removed_count' => $this->unbooked_slots_removed_count,
			'tombstones_created_count'     => $this->tombstones_created_count,
			'affected_doctor_ids'          => $this->affected_doctor_ids,
			'added_doctor_ids'             => $this->added_doctor_ids,
			'removed_doctor_ids'           => $this->removed_doctor_ids,
			'warning'                      => $this->warning->to_array(),
		];
	}
}
