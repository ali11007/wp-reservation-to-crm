<?php
/**
 * Reusable calendar-revision increment coordinator using DoctorRepository inside an active transaction (IMP-010 / IMP-019).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Support\Uuid;

/**
 * Increments mc_calendar_revisions.revision once per affected (or explicitly targeted) doctor inside the active transaction.
 */
final class DoctorRevisionIncrementCoordinator implements RevisionUpdateCoordinatorInterface {

	/**
	 * Doctor repository managing mc_calendar_revisions.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Optional acting WordPress admin user ID recorded on updated_by_user_id.
	 *
	 * @var int|null
	 */
	private ?int $updated_by_user_id;

	/**
	 * Whether to skip incrementing revisions when no hold or slot state changed.
	 *
	 * @var bool
	 */
	private bool $only_when_mutated;

	/**
	 * Optional explicit binary doctor IDs to increment (defaults to $result->affected_doctor_ids() when empty).
	 *
	 * @var string[]
	 */
	private array $explicit_doctor_ids;

	/**
	 * Constructor.
	 *
	 * @param DoctorRepository $doctors             Doctor repository.
	 * @param int|null         $updated_by_user_id  Optional acting WP admin user ID.
	 * @param bool             $only_when_mutated   Skip revision bumps on zero-mutation no-ops.
	 * @param string[]         $explicit_doctor_ids Optional explicit binary doctor UUID list.
	 * @throws SlotStateException When explicit doctor IDs are not valid 16-byte binary UUIDs.
	 */
	public function __construct(
		DoctorRepository $doctors,
		?int $updated_by_user_id = null,
		bool $only_when_mutated = true,
		array $explicit_doctor_ids = []
	) {
		try {
			$sorted = Uuid::sort_binary( $explicit_doctor_ids );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->doctors             = $doctors;
		$this->updated_by_user_id  = $updated_by_user_id;
		$this->only_when_mutated   = $only_when_mutated;
		$this->explicit_doctor_ids = $sorted;
	}

	/**
	 * Increments mc_calendar_revisions.revision in deterministic ascending doctor_id order inside the active transaction.
	 *
	 * @param InvalidationResult $result Invalidation outcome.
	 * @return void
	 */
	public function coordinate_revisions( InvalidationResult $result ): void {
		if ( $this->only_when_mutated && ! $result->has_mutations() ) {
			return;
		}

		$target_doctors = [] !== $this->explicit_doctor_ids
			? $this->explicit_doctor_ids
			: $result->affected_doctor_ids();

		foreach ( $target_doctors as $doctor_id_binary ) {
			$this->doctors->increment_calendar_revision( $doctor_id_binary, $this->updated_by_user_id );
		}
	}
}
