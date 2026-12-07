<?php
/**
 * Immutable invalidation plan specifying target binary slot IDs, durable actions, and optional pre-lock doctor revisions (IMP-019).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates validated, deduplicated, ascending-sorted slot invalidation actions.
 */
final class InvalidationPlan {

	/**
	 * Deletes active holds on configurable slots while keeping durable slot state untouched (e.g., deactivation / assignment removal).
	 *
	 * @var string
	 */
	public const ACTION_DELETE_HOLD_ONLY = 'delete_hold_only';

	/**
	 * Deletes active holds and durably transitions configurable available slots to unavailable (enabled = 0).
	 *
	 * @var string
	 */
	public const ACTION_DISABLE = 'disable';

	/**
	 * Deletes active holds and deletes unbooked configurable slots from mc_doctor_slots (never deletes terminal/locked rows).
	 *
	 * @var string
	 */
	public const ACTION_UNCONFIGURE = 'unconfigure';

	/**
	 * Supported administrative invalidation actions.
	 *
	 * @var string[]
	 */
	public const SUPPORTED_ACTIONS = [
		self::ACTION_DELETE_HOLD_ONLY,
		self::ACTION_DISABLE,
		self::ACTION_UNCONFIGURE,
	];

	/**
	 * Per-slot actions keyed by 16-byte binary slot_id sorted in ascending binary order.
	 *
	 * @var array<string, string>
	 */
	private array $slot_actions;

	/**
	 * Optional sorted unique 16-byte binary doctor UUIDs whose mc_calendar_revisions rows must be locked before slots.
	 *
	 * @var string[]
	 */
	private array $doctor_ids_for_revision_lock;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $slot_actions                 Map of 16-byte binary slot_id => self::ACTION_*.
	 * @param string[]              $doctor_ids_for_revision_lock Optional binary doctor UUIDs to lock before slots.
	 * @throws SlotStateException When slot IDs, actions, or doctor IDs are invalid.
	 */
	public function __construct( array $slot_actions, array $doctor_ids_for_revision_lock = [] ) {
		foreach ( $slot_actions as $slot_id_binary => $action ) {
			if ( ! is_string( $slot_id_binary ) || ! Uuid::is_valid_binary( $slot_id_binary ) ) {
				throw new SlotStateException( 'Invalidation plan slot IDs must be 16-byte binary UUIDs.' );
			}

			if ( ! is_string( $action ) || ! in_array( $action, self::SUPPORTED_ACTIONS, true ) ) {
				throw new SlotStateException( 'Unsupported administrative slot invalidation action.' );
			}
		}

		try {
			$sorted_slot_ids   = Uuid::sort_binary( array_keys( $slot_actions ) );
			$sorted_doctor_ids = Uuid::sort_binary( $doctor_ids_for_revision_lock );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$ordered = [];
		foreach ( $sorted_slot_ids as $slot_id_binary ) {
			$ordered[ $slot_id_binary ] = $slot_actions[ $slot_id_binary ];
		}

		$this->slot_actions                 = $ordered;
		$this->doctor_ids_for_revision_lock = $sorted_doctor_ids;
	}

	/**
	 * Builds a uniform hold-deletion-only plan for the given binary slot UUIDs.
	 *
	 * @param string[] $slot_ids_binary              Target 16-byte binary slot UUIDs.
	 * @param string[] $doctor_ids_for_revision_lock Optional doctor UUIDs to lock before slots.
	 * @return self
	 */
	public static function delete_holds_only( array $slot_ids_binary, array $doctor_ids_for_revision_lock = [] ): self {
		return self::uniform( $slot_ids_binary, self::ACTION_DELETE_HOLD_ONLY, $doctor_ids_for_revision_lock );
	}

	/**
	 * Builds a uniform durable-disable plan (deletes holds and sets configurable slots unavailable).
	 *
	 * @param string[] $slot_ids_binary              Target 16-byte binary slot UUIDs.
	 * @param string[] $doctor_ids_for_revision_lock Optional doctor UUIDs to lock before slots.
	 * @return self
	 */
	public static function disable_slots( array $slot_ids_binary, array $doctor_ids_for_revision_lock = [] ): self {
		return self::uniform( $slot_ids_binary, self::ACTION_DISABLE, $doctor_ids_for_revision_lock );
	}

	/**
	 * Builds a uniform unconfigure plan (deletes holds and deletes non-terminal slots; preserves terminal/in-progress slots).
	 *
	 * @param string[] $slot_ids_binary              Target 16-byte binary slot UUIDs.
	 * @param string[] $doctor_ids_for_revision_lock Optional doctor UUIDs to lock before slots.
	 * @return self
	 */
	public static function unconfigure_slots( array $slot_ids_binary, array $doctor_ids_for_revision_lock = [] ): self {
		return self::uniform( $slot_ids_binary, self::ACTION_UNCONFIGURE, $doctor_ids_for_revision_lock );
	}

	/**
	 * Returns sorted binary slot IDs targeted by this plan.
	 *
	 * @return string[]
	 */
	public function slot_ids_binary(): array {
		return array_keys( $this->slot_actions );
	}

	/**
	 * Returns map of ascending binary slot_id => action constant.
	 *
	 * @return array<string, string>
	 */
	public function slot_actions(): array {
		return $this->slot_actions;
	}

	/**
	 * Returns the planned action for one binary slot_id, or null if excluded.
	 *
	 * @param string $slot_id_binary 16-byte binary slot UUID.
	 * @return string|null
	 */
	public function action_for( string $slot_id_binary ): ?string {
		return $this->slot_actions[ $slot_id_binary ] ?? null;
	}

	/**
	 * Returns deduplicated ascending-sorted binary doctor UUIDs for pre-slot revision locking.
	 *
	 * @return string[]
	 */
	public function doctor_ids_for_revision_lock(): array {
		return $this->doctor_ids_for_revision_lock;
	}

	/**
	 * Builds a uniform plan deduplicating identical slot IDs.
	 *
	 * @param string[] $slot_ids_binary              16-byte binary slot UUIDs.
	 * @param string   $action                       Action constant.
	 * @param string[] $doctor_ids_for_revision_lock Optional doctor UUIDs to lock before slots.
	 * @return self
	 * @throws SlotStateException When any slot ID is not a string binary UUID.
	 */
	private static function uniform( array $slot_ids_binary, string $action, array $doctor_ids_for_revision_lock ): self {
		$map = [];
		foreach ( $slot_ids_binary as $slot_id_binary ) {
			if ( ! is_string( $slot_id_binary ) ) {
				throw new SlotStateException( 'Invalidation plan slot IDs must be 16-byte binary strings.' );
			}
			$map[ $slot_id_binary ] = $action;
		}

		return new self( $map, $doctor_ids_for_revision_lock );
	}
}
