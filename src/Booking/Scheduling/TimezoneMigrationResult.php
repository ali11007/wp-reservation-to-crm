<?php
/**
 * Immutable result of confirmed UTC-preserving timezone migration (TZ §4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Reports mirror/revision updates, reprojected slot counts, preserved terminals, invalidated holds, and deleted drafts.
 */
final class TimezoneMigrationResult {

	/**
	 * Prior mirror IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $previous_timezone;

	/**
	 * New mirror IANA timezone identifier matching WordPress.
	 *
	 * @var string
	 */
	private string $new_timezone;

	/**
	 * Global scheduling revision before migration.
	 *
	 * @var int
	 */
	private int $previous_scheduling_revision;

	/**
	 * Global scheduling revision after migration.
	 *
	 * @var int
	 */
	private int $new_scheduling_revision;

	/**
	 * Total future slot rows inspected/migrated.
	 *
	 * @var int
	 */
	private int $migrated_slot_count;

	/**
	 * Number of future slot rows whose local_date/local_start_time projections changed.
	 *
	 * @var int
	 */
	private int $reprojected_slot_count;

	/**
	 * Number of terminal future rows (booked + needs_review_locked) preserved unchanged in state and UTC instants.
	 *
	 * @var int
	 */
	private int $preserved_terminal_slot_count;

	/**
	 * Number of hold rows deleted inside the migration transaction.
	 *
	 * @var int
	 */
	private int $invalidated_hold_count;

	/**
	 * Number of private calendar draft rows deleted inside the migration transaction.
	 *
	 * @var int
	 */
	private int $deleted_draft_count;

	/**
	 * Canonical UUID strings of doctors whose calendar revision incremented once.
	 *
	 * @var string[]
	 */
	private array $affected_doctor_ids;

	/**
	 * Persisted updated global scheduling settings record.
	 *
	 * @var SchedulingSettingsRecord
	 */
	private SchedulingSettingsRecord $updated_settings;

	/**
	 * Constructor.
	 *
	 * @param string                   $previous_timezone             Previous mirror timezone.
	 * @param string                   $new_timezone                  New mirror timezone.
	 * @param int                      $previous_scheduling_revision  Prior scheduling revision.
	 * @param int                      $new_scheduling_revision       New scheduling revision.
	 * @param int                      $migrated_slot_count           Total future slots inspected.
	 * @param int                      $reprojected_slot_count        Slots with updated local columns.
	 * @param int                      $preserved_terminal_slot_count Preserved booked/locked slot count.
	 * @param int                      $invalidated_hold_count        Deleted hold count.
	 * @param int                      $deleted_draft_count           Deleted draft count.
	 * @param string[]                 $affected_doctor_ids           Canonical affected doctor UUIDs.
	 * @param SchedulingSettingsRecord $updated_settings              Updated settings record.
	 */
	public function __construct(
		string $previous_timezone,
		string $new_timezone,
		int $previous_scheduling_revision,
		int $new_scheduling_revision,
		int $migrated_slot_count,
		int $reprojected_slot_count,
		int $preserved_terminal_slot_count,
		int $invalidated_hold_count,
		int $deleted_draft_count,
		array $affected_doctor_ids,
		SchedulingSettingsRecord $updated_settings
	) {
		$this->previous_timezone             = $previous_timezone;
		$this->new_timezone                  = $new_timezone;
		$this->previous_scheduling_revision  = $previous_scheduling_revision;
		$this->new_scheduling_revision       = $new_scheduling_revision;
		$this->migrated_slot_count           = $migrated_slot_count;
		$this->reprojected_slot_count        = $reprojected_slot_count;
		$this->preserved_terminal_slot_count = $preserved_terminal_slot_count;
		$this->invalidated_hold_count        = $invalidated_hold_count;
		$this->deleted_draft_count           = $deleted_draft_count;
		$this->affected_doctor_ids           = array_values( $affected_doctor_ids );
		$this->updated_settings              = $updated_settings;
	}

	/**
	 * Returns prior mirror IANA timezone.
	 *
	 * @return string
	 */
	public function previous_timezone(): string {
		return $this->previous_timezone;
	}

	/**
	 * Returns new mirror IANA timezone.
	 *
	 * @return string
	 */
	public function new_timezone(): string {
		return $this->new_timezone;
	}

	/**
	 * Returns prior global scheduling revision.
	 *
	 * @return int
	 */
	public function previous_scheduling_revision(): int {
		return $this->previous_scheduling_revision;
	}

	/**
	 * Returns new global scheduling revision.
	 *
	 * @return int
	 */
	public function new_scheduling_revision(): int {
		return $this->new_scheduling_revision;
	}

	/**
	 * Returns total future slots processed.
	 *
	 * @return int
	 */
	public function migrated_slot_count(): int {
		return $this->migrated_slot_count;
	}

	/**
	 * Returns count of slots whose local projection updated.
	 *
	 * @return int
	 */
	public function reprojected_slot_count(): int {
		return $this->reprojected_slot_count;
	}

	/**
	 * Returns count of preserved terminal (booked/needs_review_locked) future slots.
	 *
	 * @return int
	 */
	public function preserved_terminal_slot_count(): int {
		return $this->preserved_terminal_slot_count;
	}

	/**
	 * Returns count of invalidated hold rows.
	 *
	 * @return int
	 */
	public function invalidated_hold_count(): int {
		return $this->invalidated_hold_count;
	}

	/**
	 * Returns count of deleted draft rows.
	 *
	 * @return int
	 */
	public function deleted_draft_count(): int {
		return $this->deleted_draft_count;
	}

	/**
	 * Returns canonical UUIDs of affected doctors whose revisions incremented once.
	 *
	 * @return string[]
	 */
	public function affected_doctor_ids(): array {
		return $this->affected_doctor_ids;
	}

	/**
	 * Returns updated scheduling settings record.
	 *
	 * @return SchedulingSettingsRecord
	 */
	public function updated_settings(): SchedulingSettingsRecord {
		return $this->updated_settings;
	}

	/**
	 * Serializes a safe migration outcome summary.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'previous_timezone'             => $this->previous_timezone,
			'new_timezone'                  => $this->new_timezone,
			'previous_scheduling_revision'  => $this->previous_scheduling_revision,
			'new_scheduling_revision'       => $this->new_scheduling_revision,
			'migrated_slot_count'           => $this->migrated_slot_count,
			'reprojected_slot_count'        => $this->reprojected_slot_count,
			'preserved_terminal_slot_count' => $this->preserved_terminal_slot_count,
			'invalidated_hold_count'        => $this->invalidated_hold_count,
			'deleted_draft_count'           => $this->deleted_draft_count,
			'affected_doctor_ids'           => $this->affected_doctor_ids,
			'preserves_utc_instants'        => true,
			'crm_notice'                    => TimezoneMigrationPreview::CRM_OWNERSHIP_NOTICE,
		];
	}
}
