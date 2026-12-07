<?php
/**
 * Non-sensitive timezone migration preview summarizing classifications, projection changes, holds, drafts, and Didar notice (TZ §4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\Time\TimezoneGateState;

/**
 * Provides administrator preview details before confirming UTC-preserving timezone migration without exposing customer data.
 */
final class TimezoneMigrationPreview {

	/**
	 * Standard non-migration notice for Didar CRM per TZ §4.
	 *
	 * @var string
	 */
	public const CRM_OWNERSHIP_NOTICE = 'Slot availability remains WordPress-owned; Didar receives no schedule migration.';

	/**
	 * Whether a WordPress vs. mirror mismatch is active.
	 *
	 * @var bool
	 */
	private bool $mismatch_active;

	/**
	 * Evaluated timezone gate state.
	 *
	 * @var TimezoneGateState
	 */
	private TimezoneGateState $gate_state;

	/**
	 * Stored mirror IANA timezone.
	 *
	 * @var string
	 */
	private string $current_mirror_timezone;

	/**
	 * Validated target WordPress IANA timezone.
	 *
	 * @var string
	 */
	private string $target_wp_timezone;

	/**
	 * Current global scheduling revision.
	 *
	 * @var int
	 */
	private int $scheduling_revision;

	/**
	 * Whether maintenance mode is currently active.
	 *
	 * @var bool
	 */
	private bool $maintenance_mode_active;

	/**
	 * Whether confirmed migration is currently eligible to run.
	 *
	 * @var bool
	 */
	private bool $can_migrate;

	/**
	 * Whether active booking_in_progress rows currently block migration.
	 *
	 * @var bool
	 */
	private bool $blocked_by_in_progress;

	/**
	 * Machine-safe blocking reasons when can_migrate is false.
	 *
	 * @var string[]
	 */
	private array $blocking_reasons;

	/**
	 * Total future rows classified.
	 *
	 * @var int
	 */
	private int $total_future_slots;

	/**
	 * Future slots in 'available' state.
	 *
	 * @var int
	 */
	private int $available_count;

	/**
	 * Future slots in 'unavailable' state.
	 *
	 * @var int
	 */
	private int $unavailable_count;

	/**
	 * Future slots with unexpired active holds.
	 *
	 * @var int
	 */
	private int $active_hold_count;

	/**
	 * Future slots with expired hold rows.
	 *
	 * @var int
	 */
	private int $expired_hold_count;

	/**
	 * Future slots in 'booking_in_progress' state.
	 *
	 * @var int
	 */
	private int $booking_in_progress_count;

	/**
	 * Future slots in 'booked' state.
	 *
	 * @var int
	 */
	private int $booked_count;

	/**
	 * Future slots in 'needs_review_locked' state.
	 *
	 * @var int
	 */
	private int $needs_review_locked_count;

	/**
	 * Total private calendar drafts that migration will invalidate/delete.
	 *
	 * @var int
	 */
	private int $draft_count;

	/**
	 * Unexpired active calendar drafts count.
	 *
	 * @var int
	 */
	private int $active_draft_count;

	/**
	 * Every classified future slot.
	 *
	 * @var TimezoneMigrationSlotPreviewItem[]
	 */
	private array $all_future_slots;

	/**
	 * Future slots whose local date or time changes under the target timezone.
	 *
	 * @var TimezoneMigrationSlotPreviewItem[]
	 */
	private array $changed_projections;

	/**
	 * Future slots whose new projection is off-grid, outside the 30-day horizon, or on a DST transition.
	 *
	 * @var TimezoneMigrationSlotPreviewItem[]
	 */
	private array $off_grid_or_out_of_horizon_slots;

	/**
	 * Separated terminal slots (booked and needs_review_locked).
	 *
	 * @var TimezoneMigrationSlotPreviewItem[]
	 */
	private array $terminal_slots;

	/**
	 * Separated booking_in_progress slots blocking migration.
	 *
	 * @var TimezoneMigrationSlotPreviewItem[]
	 */
	private array $in_progress_slots;

	/**
	 * Human-readable impact/consequence summary for administrator confirmation.
	 *
	 * @var string
	 */
	private string $warning_summary;

	/**
	 * Constructor.
	 *
	 * @param bool                               $mismatch_active                    Mismatch active flag.
	 * @param TimezoneGateState                  $gate_state                         Gate evaluation state.
	 * @param string                             $current_mirror_timezone            Current mirror timezone.
	 * @param string                             $target_wp_timezone                 Target WP timezone.
	 * @param int                                $scheduling_revision                Current global scheduling revision.
	 * @param bool                               $maintenance_mode_active            Current maintenance mode state.
	 * @param bool                               $can_migrate                        Whether migration can proceed.
	 * @param bool                               $blocked_by_in_progress             Whether booking_in_progress blocks migration.
	 * @param string[]                           $blocking_reasons                   Machine-safe blocking codes.
	 * @param int                                $total_future_slots                 Total future slot rows.
	 * @param int                                $available_count                    Available slot count.
	 * @param int                                $unavailable_count                  Unavailable slot count.
	 * @param int                                $active_hold_count                  Unexpired active hold count.
	 * @param int                                $expired_hold_count                 Expired hold row count.
	 * @param int                                $booking_in_progress_count          In-progress slot count.
	 * @param int                                $booked_count                       Booked slot count.
	 * @param int                                $needs_review_locked_count          Needs-review-locked slot count.
	 * @param int                                $draft_count                        Total draft rows to delete.
	 * @param int                                $active_draft_count                 Unexpired active draft count.
	 * @param TimezoneMigrationSlotPreviewItem[] $all_future_slots                   All future slot items.
	 * @param TimezoneMigrationSlotPreviewItem[] $changed_projections                Slots with changed local date/time.
	 * @param TimezoneMigrationSlotPreviewItem[] $off_grid_or_out_of_horizon_slots  Off-grid/horizon/DST slots.
	 * @param TimezoneMigrationSlotPreviewItem[] $terminal_slots                     Terminal booked/locked rows.
	 * @param TimezoneMigrationSlotPreviewItem[] $in_progress_slots                  Active commit-lease rows.
	 * @param string                             $warning_summary                    Non-sensitive confirmation summary.
	 */
	public function __construct(
		bool $mismatch_active,
		TimezoneGateState $gate_state,
		string $current_mirror_timezone,
		string $target_wp_timezone,
		int $scheduling_revision,
		bool $maintenance_mode_active,
		bool $can_migrate,
		bool $blocked_by_in_progress,
		array $blocking_reasons,
		int $total_future_slots,
		int $available_count,
		int $unavailable_count,
		int $active_hold_count,
		int $expired_hold_count,
		int $booking_in_progress_count,
		int $booked_count,
		int $needs_review_locked_count,
		int $draft_count,
		int $active_draft_count,
		array $all_future_slots,
		array $changed_projections,
		array $off_grid_or_out_of_horizon_slots,
		array $terminal_slots,
		array $in_progress_slots,
		string $warning_summary
	) {
		$this->mismatch_active                  = $mismatch_active;
		$this->gate_state                       = $gate_state;
		$this->current_mirror_timezone          = $current_mirror_timezone;
		$this->target_wp_timezone               = $target_wp_timezone;
		$this->scheduling_revision              = $scheduling_revision;
		$this->maintenance_mode_active          = $maintenance_mode_active;
		$this->can_migrate                      = $can_migrate;
		$this->blocked_by_in_progress           = $blocked_by_in_progress;
		$this->blocking_reasons                 = array_values( $blocking_reasons );
		$this->total_future_slots               = $total_future_slots;
		$this->available_count                  = $available_count;
		$this->unavailable_count                = $unavailable_count;
		$this->active_hold_count                = $active_hold_count;
		$this->expired_hold_count               = $expired_hold_count;
		$this->booking_in_progress_count        = $booking_in_progress_count;
		$this->booked_count                     = $booked_count;
		$this->needs_review_locked_count        = $needs_review_locked_count;
		$this->draft_count                      = $draft_count;
		$this->active_draft_count               = $active_draft_count;
		$this->all_future_slots                 = array_values( $all_future_slots );
		$this->changed_projections              = array_values( $changed_projections );
		$this->off_grid_or_out_of_horizon_slots = array_values( $off_grid_or_out_of_horizon_slots );
		$this->terminal_slots                   = array_values( $terminal_slots );
		$this->in_progress_slots                = array_values( $in_progress_slots );
		$this->warning_summary                  = $warning_summary;
	}

	/**
	 * Returns whether WordPress timezone mismatches the mirror.
	 *
	 * @return bool
	 */
	public function mismatch_active(): bool {
		return $this->mismatch_active;
	}

	/**
	 * Returns evaluated gate state.
	 *
	 * @return TimezoneGateState
	 */
	public function gate_state(): TimezoneGateState {
		return $this->gate_state;
	}

	/**
	 * Returns stored mirror timezone identifier.
	 *
	 * @return string
	 */
	public function current_mirror_timezone(): string {
		return $this->current_mirror_timezone;
	}

	/**
	 * Returns validated target WordPress timezone identifier.
	 *
	 * @return string
	 */
	public function target_wp_timezone(): string {
		return $this->target_wp_timezone;
	}

	/**
	 * Returns current global scheduling revision.
	 *
	 * @return int
	 */
	public function scheduling_revision(): int {
		return $this->scheduling_revision;
	}

	/**
	 * Returns whether scheduling maintenance mode is currently active.
	 *
	 * @return bool
	 */
	public function maintenance_mode_active(): bool {
		return $this->maintenance_mode_active;
	}

	/**
	 * Returns whether confirmed migration may proceed.
	 *
	 * @return bool
	 */
	public function can_migrate(): bool {
		return $this->can_migrate;
	}

	/**
	 * Returns whether active booking_in_progress leases block migration.
	 *
	 * @return bool
	 */
	public function blocked_by_in_progress(): bool {
		return $this->blocked_by_in_progress;
	}

	/**
	 * Returns machine-safe blocking reason codes.
	 *
	 * @return string[]
	 */
	public function blocking_reasons(): array {
		return $this->blocking_reasons;
	}

	/**
	 * Returns total future slots classified.
	 *
	 * @return int
	 */
	public function total_future_slots(): int {
		return $this->total_future_slots;
	}

	/**
	 * Returns count of future slots in 'available' state.
	 *
	 * @return int
	 */
	public function available_count(): int {
		return $this->available_count;
	}

	/**
	 * Returns count of future slots in 'unavailable' state.
	 *
	 * @return int
	 */
	public function unavailable_count(): int {
		return $this->unavailable_count;
	}

	/**
	 * Returns count of future slots with unexpired active holds.
	 *
	 * @return int
	 */
	public function active_hold_count(): int {
		return $this->active_hold_count;
	}

	/**
	 * Returns count of future slots with expired hold rows.
	 *
	 * @return int
	 */
	public function expired_hold_count(): int {
		return $this->expired_hold_count;
	}

	/**
	 * Returns count of future slots in 'booking_in_progress' state.
	 *
	 * @return int
	 */
	public function booking_in_progress_count(): int {
		return $this->booking_in_progress_count;
	}

	/**
	 * Returns count of future slots in 'booked' state.
	 *
	 * @return int
	 */
	public function booked_count(): int {
		return $this->booked_count;
	}

	/**
	 * Returns count of future slots in 'needs_review_locked' state.
	 *
	 * @return int
	 */
	public function needs_review_locked_count(): int {
		return $this->needs_review_locked_count;
	}

	/**
	 * Returns total draft rows that migration will delete/invalidate.
	 *
	 * @return int
	 */
	public function draft_count(): int {
		return $this->draft_count;
	}

	/**
	 * Returns count of unexpired active drafts.
	 *
	 * @return int
	 */
	public function active_draft_count(): int {
		return $this->active_draft_count;
	}

	/**
	 * Returns all classified future slot items.
	 *
	 * @return TimezoneMigrationSlotPreviewItem[]
	 */
	public function all_future_slots(): array {
		return $this->all_future_slots;
	}

	/**
	 * Returns future slots whose local date/time changes.
	 *
	 * @return TimezoneMigrationSlotPreviewItem[]
	 */
	public function changed_projections(): array {
		return $this->changed_projections;
	}

	/**
	 * Returns future slots whose target projection is off-grid, outside the 30-day horizon, or on a DST transition.
	 *
	 * @return TimezoneMigrationSlotPreviewItem[]
	 */
	public function off_grid_or_out_of_horizon_slots(): array {
		return $this->off_grid_or_out_of_horizon_slots;
	}

	/**
	 * Returns separated terminal rows (booked and needs_review_locked).
	 *
	 * @return TimezoneMigrationSlotPreviewItem[]
	 */
	public function terminal_slots(): array {
		return $this->terminal_slots;
	}

	/**
	 * Returns separated booking_in_progress rows.
	 *
	 * @return TimezoneMigrationSlotPreviewItem[]
	 */
	public function in_progress_slots(): array {
		return $this->in_progress_slots;
	}

	/**
	 * Returns whether active holds will be invalidated during migration.
	 *
	 * @return bool
	 */
	public function will_invalidate_active_holds(): bool {
		return $this->active_hold_count > 0;
	}

	/**
	 * Returns whether calendar drafts will be deleted during migration.
	 *
	 * @return bool
	 */
	public function will_delete_drafts(): bool {
		return $this->draft_count > 0;
	}

	/**
	 * Returns confirmation summary message.
	 *
	 * @return string
	 */
	public function warning_summary(): string {
		return $this->warning_summary;
	}

	/**
	 * Serializes a safe preview payload without customer, CRM, or hold/draft secret fields.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$map_items = static fn ( array $items ): array => array_map(
			static fn ( TimezoneMigrationSlotPreviewItem $item ): array => $item->to_array(),
			$items
		);

		return [
			'mismatch_active'                  => $this->mismatch_active,
			'gate_state'                       => $this->gate_state->to_diagnostic_array(),
			'current_mirror_timezone'          => $this->current_mirror_timezone,
			'target_wp_timezone'               => $this->target_wp_timezone,
			'scheduling_revision'              => $this->scheduling_revision,
			'maintenance_mode_active'          => $this->maintenance_mode_active,
			'can_migrate'                      => $this->can_migrate,
			'blocked_by_in_progress'           => $this->blocked_by_in_progress,
			'blocking_reasons'                 => $this->blocking_reasons,
			'preserves_utc_instants'           => true,
			'will_invalidate_active_holds'     => $this->will_invalidate_active_holds(),
			'will_delete_drafts'               => $this->will_delete_drafts(),
			'crm_notice'                       => self::CRM_OWNERSHIP_NOTICE,
			'warning_summary'                  => $this->warning_summary,
			'counts'                           => [
				'total_future_slots'  => $this->total_future_slots,
				'available'           => $this->available_count,
				'unavailable'         => $this->unavailable_count,
				'held'                => $this->active_hold_count,
				'active_holds'        => $this->active_hold_count,
				'expired_holds'       => $this->expired_hold_count,
				'booking_in_progress' => $this->booking_in_progress_count,
				'booked'              => $this->booked_count,
				'needs_review_locked' => $this->needs_review_locked_count,
				'drafts'              => $this->draft_count,
				'active_drafts'       => $this->active_draft_count,
			],
			'changed_projections'              => $map_items( $this->changed_projections ),
			'off_grid_or_out_of_horizon_slots' => $map_items( $this->off_grid_or_out_of_horizon_slots ),
			'terminal_slots'                   => $map_items( $this->terminal_slots ),
			'in_progress_slots'                => $map_items( $this->in_progress_slots ),
		];
	}
}
