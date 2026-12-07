<?php
/**
 * Non-sensitive administrator impact warning DTO for doctor/service deactivation, deletion, and assignment removal (BR-005/020 / AC-007 / SEC-006 / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Summarizes future booked/locked/unbooked slots, active holds, tombstones, and notification responsibility without customer data.
 */
final class CatalogImpactWarning {

	/**
	 * Operation constants.
	 */
	public const OP_DOCTOR_DEACTIVATE        = 'doctor_deactivate';
	public const OP_DOCTOR_DELETE            = 'doctor_delete';
	public const OP_SERVICE_DEACTIVATE       = 'service_deactivate';
	public const OP_SERVICE_DELETE           = 'service_delete';
	public const OP_ASSIGNMENT_REMOVE        = 'assignment_remove';
	public const OP_SERVICE_ASSIGNMENTS_SYNC = 'service_assignments_sync';

	/**
	 * Blocking reason when active booking commit leases prevent doctor deletion.
	 *
	 * @var string
	 */
	public const BLOCK_BOOKING_IN_PROGRESS = 'booking_in_progress_active';

	/**
	 * Operation identifier.
	 *
	 * @var string
	 */
	private string $operation;

	/**
	 * Whether explicit administrator confirmation is required before executing the operation.
	 *
	 * @var bool
	 */
	private bool $requires_confirmation;

	/**
	 * Whether the operation can proceed once confirmed.
	 *
	 * @var bool
	 */
	private bool $can_proceed;

	/**
	 * Optional machine blocking reason when can_proceed is false.
	 *
	 * @var string|null
	 */
	private ?string $blocking_reason;

	/**
	 * Canonical target doctor or service UUID string.
	 *
	 * @var string
	 */
	private string $target_id;

	/**
	 * Canonical UUID strings of affected doctors.
	 *
	 * @var string[]
	 */
	private array $affected_doctor_ids;

	/**
	 * Count of active unexpired holds that will be invalidated.
	 *
	 * @var int
	 */
	private int $active_holds_to_invalidate_count;

	/**
	 * Count of future booked slots affected or exposed on target doctor(s).
	 *
	 * @var int
	 */
	private int $future_booked_slots_count;

	/**
	 * Count of future needs_review_locked slots on target doctor(s).
	 *
	 * @var int
	 */
	private int $future_needs_review_slots_count;

	/**
	 * Count of future booking_in_progress slots on target doctor(s).
	 *
	 * @var int
	 */
	private int $future_in_progress_slots_count;

	/**
	 * Count of future unbooked (available/unavailable) slots on target doctor(s).
	 *
	 * @var int
	 */
	private int $future_unbooked_slots_count;

	/**
	 * Count of immutable terminal tombstones that will be created on deletion.
	 *
	 * @var int
	 */
	private int $tombstones_to_create_count;

	/**
	 * Count of related assignments (assigned services for a doctor, or affected doctors for a service/sync).
	 *
	 * @var int
	 */
	private int $assigned_related_count;

	/**
	 * Whether administrators are responsible for notifying affected customers (future booked or needs-review slots exist).
	 *
	 * @var bool
	 */
	private bool $admin_notification_responsibility;

	/**
	 * Constructor.
	 *
	 * @param string      $operation                         Operation constant.
	 * @param bool        $requires_confirmation             Confirmation required flag.
	 * @param bool        $can_proceed                       Whether operation is allowed to proceed.
	 * @param string|null $blocking_reason                   Blocking reason when can_proceed is false.
	 * @param string      $target_id                         Canonical target UUID string.
	 * @param string[]    $affected_doctor_ids               Canonical affected doctor UUID strings.
	 * @param int         $active_holds_to_invalidate_count  Active unexpired holds count.
	 * @param int         $future_booked_slots_count         Future booked slots count.
	 * @param int         $future_needs_review_slots_count   Future needs_review_locked slots count.
	 * @param int         $future_in_progress_slots_count    Future booking_in_progress slots count.
	 * @param int         $future_unbooked_slots_count       Future unbooked configurable slots count.
	 * @param int         $tombstones_to_create_count        Tombstones to create count.
	 * @param int         $assigned_related_count            Related assignments/doctors count.
	 * @param bool        $admin_notification_responsibility Customer notification responsibility flag.
	 */
	public function __construct(
		string $operation,
		bool $requires_confirmation,
		bool $can_proceed,
		?string $blocking_reason,
		string $target_id,
		array $affected_doctor_ids,
		int $active_holds_to_invalidate_count,
		int $future_booked_slots_count,
		int $future_needs_review_slots_count,
		int $future_in_progress_slots_count,
		int $future_unbooked_slots_count,
		int $tombstones_to_create_count,
		int $assigned_related_count,
		bool $admin_notification_responsibility
	) {
		$this->operation                         = $operation;
		$this->requires_confirmation             = $requires_confirmation;
		$this->can_proceed                       = $can_proceed;
		$this->blocking_reason                   = $blocking_reason;
		$this->target_id                         = $target_id;
		$this->affected_doctor_ids               = array_values( $affected_doctor_ids );
		$this->active_holds_to_invalidate_count  = $active_holds_to_invalidate_count;
		$this->future_booked_slots_count         = $future_booked_slots_count;
		$this->future_needs_review_slots_count   = $future_needs_review_slots_count;
		$this->future_in_progress_slots_count    = $future_in_progress_slots_count;
		$this->future_unbooked_slots_count       = $future_unbooked_slots_count;
		$this->tombstones_to_create_count        = $tombstones_to_create_count;
		$this->assigned_related_count            = $assigned_related_count;
		$this->admin_notification_responsibility = $admin_notification_responsibility;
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
	 * Returns whether explicit admin confirmation is required.
	 *
	 * @return bool
	 */
	public function requires_confirmation(): bool {
		return $this->requires_confirmation;
	}

	/**
	 * Returns whether the operation can proceed once confirmed.
	 *
	 * @return bool
	 */
	public function can_proceed(): bool {
		return $this->can_proceed;
	}

	/**
	 * Returns optional machine blocking reason.
	 *
	 * @return string|null
	 */
	public function blocking_reason(): ?string {
		return $this->blocking_reason;
	}

	/**
	 * Returns canonical target entity UUID string.
	 *
	 * @return string
	 */
	public function target_id(): string {
		return $this->target_id;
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
	 * Returns active unexpired hold count that will be invalidated.
	 *
	 * @return int
	 */
	public function active_holds_to_invalidate_count(): int {
		return $this->active_holds_to_invalidate_count;
	}

	/**
	 * Returns future booked slot count.
	 *
	 * @return int
	 */
	public function future_booked_slots_count(): int {
		return $this->future_booked_slots_count;
	}

	/**
	 * Returns future needs_review_locked slot count.
	 *
	 * @return int
	 */
	public function future_needs_review_slots_count(): int {
		return $this->future_needs_review_slots_count;
	}

	/**
	 * Returns future booking_in_progress slot count.
	 *
	 * @return int
	 */
	public function future_in_progress_slots_count(): int {
		return $this->future_in_progress_slots_count;
	}

	/**
	 * Returns future unbooked configurable slot count.
	 *
	 * @return int
	 */
	public function future_unbooked_slots_count(): int {
		return $this->future_unbooked_slots_count;
	}

	/**
	 * Returns number of immutable terminal tombstones to create on deletion.
	 *
	 * @return int
	 */
	public function tombstones_to_create_count(): int {
		return $this->tombstones_to_create_count;
	}

	/**
	 * Returns count of related assignments or affected doctors.
	 *
	 * @return int
	 */
	public function assigned_related_count(): int {
		return $this->assigned_related_count;
	}

	/**
	 * Returns whether administrators must handle customer notification for future terminal bookings.
	 *
	 * @return bool
	 */
	public function admin_notification_responsibility(): bool {
		return $this->admin_notification_responsibility;
	}

	/**
	 * Returns a non-sensitive warning summary for administrator confirmation without customer or CRM details.
	 *
	 * @return string
	 */
	public function warning_message(): string {
		if ( ! $this->can_proceed ) {
			return sprintf(
				'Cannot delete doctor while %d booking commit lease(s) are in progress. Retry after active commits complete or recover.',
				$this->future_in_progress_slots_count
			);
		}

		if ( ! $this->requires_confirmation ) {
			return 'No catalog impact requires confirmation.';
		}

		$terminal_total = $this->future_booked_slots_count + $this->future_needs_review_slots_count;
		$notice         = $this->admin_notification_responsibility
			? ' Administrators are responsible for notifying affected customers.'
			: '';

		if ( self::OP_DOCTOR_DELETE === $this->operation ) {
			return sprintf(
				'Deleting this doctor will invalidate %d active hold(s), remove %d unbooked future slot(s), and retain %d immutable terminal tombstone(s) (%d booked, %d needs-review) until slot end time.%s Explicit confirmation is required.',
				$this->active_holds_to_invalidate_count,
				$this->future_unbooked_slots_count,
				$this->tombstones_to_create_count,
				$this->future_booked_slots_count,
				$this->future_needs_review_slots_count,
				$notice
			);
		}

		if ( self::OP_DOCTOR_DEACTIVATE === $this->operation ) {
			return sprintf(
				'Deactivating this doctor will remove public booking visibility, invalidate %d active hold(s), and preserve %d future slot(s) (%d booked, %d needs-review).%s Explicit confirmation is required.',
				$this->active_holds_to_invalidate_count,
				$this->future_unbooked_slots_count + $terminal_total,
				$this->future_booked_slots_count,
				$this->future_needs_review_slots_count,
				$notice
			);
		}

		if ( self::OP_SERVICE_DELETE === $this->operation ) {
			return sprintf(
				'Deleting this service will remove %d doctor assignment(s), invalidate %d active hold(s), and leave assigned doctors\' %d future terminal slot(s) (%d booked, %d needs-review) intact.%s Explicit confirmation is required.',
				$this->assigned_related_count,
				$this->active_holds_to_invalidate_count,
				$terminal_total,
				$this->future_booked_slots_count,
				$this->future_needs_review_slots_count,
				$notice
			);
		}

		if ( self::OP_SERVICE_DEACTIVATE === $this->operation ) {
			return sprintf(
				'Deactivating this service will remove public visibility across %d assigned doctor(s), invalidate %d active hold(s), and preserve %d future terminal slot(s) (%d booked, %d needs-review).%s Explicit confirmation is required.',
				$this->assigned_related_count,
				$this->active_holds_to_invalidate_count,
				$terminal_total,
				$this->future_booked_slots_count,
				$this->future_needs_review_slots_count,
				$notice
			);
		}

		return sprintf(
			'Removing %d service-doctor assignment(s) will remove pair eligibility, invalidate %d active hold(s), and preserve other-service slots (%d future booked, %d needs-review).%s Explicit confirmation is required.',
			$this->assigned_related_count,
			$this->active_holds_to_invalidate_count,
			$this->future_booked_slots_count,
			$this->future_needs_review_slots_count,
			$notice
		);
	}

	/**
	 * Serializes non-sensitive impact counts and warning summary for admin controllers/UI.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'operation'                         => $this->operation,
			'requires_confirmation'             => $this->requires_confirmation,
			'can_proceed'                       => $this->can_proceed,
			'blocking_reason'                   => $this->blocking_reason,
			'target_id'                         => $this->target_id,
			'affected_doctor_ids'               => $this->affected_doctor_ids,
			'active_holds_to_invalidate_count'  => $this->active_holds_to_invalidate_count,
			'future_booked_slots_count'         => $this->future_booked_slots_count,
			'future_needs_review_slots_count'   => $this->future_needs_review_slots_count,
			'future_in_progress_slots_count'    => $this->future_in_progress_slots_count,
			'future_unbooked_slots_count'       => $this->future_unbooked_slots_count,
			'tombstones_to_create_count'        => $this->tombstones_to_create_count,
			'assigned_related_count'            => $this->assigned_related_count,
			'admin_notification_responsibility' => $this->admin_notification_responsibility,
			'warning_message'                   => $this->warning_message(),
		];
	}
}
