<?php
/**
 * Authoritative DoctorSlot persisted state machine and transition validator (STATE / DB / HOLD).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

/**
 * Enforces the five persisted DoctorSlot states, rejects derived-only states, and prohibits terminal reopening.
 */
final class SlotState {

	/**
	 * Persisted available state (must also have enabled=1 to be selectable).
	 *
	 * @var string
	 */
	public const AVAILABLE = 'available';

	/**
	 * Persisted durable unavailable state.
	 *
	 * @var string
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Persisted external-commit lease state before Didar HTTP calls.
	 *
	 * @var string
	 */
	public const BOOKING_IN_PROGRESS = 'booking_in_progress';

	/**
	 * Persisted terminal confirmed-Deal state.
	 *
	 * @var string
	 */
	public const BOOKED = 'booked';

	/**
	 * Persisted locked state requiring out-of-band CRM investigation and admin finalization.
	 *
	 * @var string
	 */
	public const NEEDS_REVIEW_LOCKED = 'needs_review_locked';

	/**
	 * Derived-only effective state when an unexpired SlotHold exists (never persisted).
	 *
	 * @var string
	 */
	public const DERIVED_HELD = 'held';

	/**
	 * Derived-only effective state when no DoctorSlot row exists (never persisted).
	 *
	 * @var string
	 */
	public const DERIVED_UNCONFIGURED = 'unconfigured';

	/**
	 * Exact persisted ENUM values defined in mc_doctor_slots.
	 *
	 * @var string[]
	 */
	public const PERSISTED_STATES = [
		self::AVAILABLE,
		self::UNAVAILABLE,
		self::BOOKING_IN_PROGRESS,
		self::BOOKED,
		self::NEEDS_REVIEW_LOCKED,
	];

	/**
	 * Derived-only states forbidden in mc_doctor_slots persistence.
	 *
	 * @var string[]
	 */
	public const DERIVED_ONLY_STATES = [
		self::DERIVED_HELD,
		self::DERIVED_UNCONFIGURED,
	];

	/**
	 * Transition actor: revision-checked administrator calendar / global scheduling / invalidation.
	 *
	 * @var string
	 */
	public const ACTOR_CALENDAR_ADMIN = 'calendar_admin';

	/**
	 * Transition actor: public booking worker holding an exact commit lease.
	 *
	 * @var string
	 */
	public const ACTOR_BOOKING_WORKER = 'booking_worker';

	/**
	 * Transition actor: expired commit-lease recovery job.
	 *
	 * @var string
	 */
	public const ACTOR_RECOVERY = 'recovery';

	/**
	 * Transition actor: authorized administrator needs-review finalization workflow.
	 *
	 * @var string
	 */
	public const ACTOR_INCIDENT_FINALIZATION = 'incident_finalization';

	/**
	 * Checks whether a state value is one of the exact five persisted mc_doctor_slots states.
	 *
	 * @param string $state Candidate state string.
	 * @return bool
	 */
	public static function is_persisted_state( string $state ): bool {
		return in_array( $state, self::PERSISTED_STATES, true );
	}

	/**
	 * Checks whether a state value is a derived-only effective state ('held' or 'unconfigured').
	 *
	 * @param string $state Candidate state string.
	 * @return bool
	 */
	public static function is_derived_only_state( string $state ): bool {
		return in_array( $state, self::DERIVED_ONLY_STATES, true );
	}

	/**
	 * Requires a persisted state value, explicitly rejecting derived-only or unknown values.
	 *
	 * @param string $state Candidate state string.
	 * @return string Validated persisted state.
	 * @throws SlotStateException When state is derived-only or unknown.
	 */
	public static function assert_persisted_state( string $state ): string {
		if ( self::is_derived_only_state( $state ) ) {
			throw new SlotStateException(
				sprintf(
					'State "%s" is derived-only and cannot be persisted on mc_doctor_slots.',
					$state // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed derived-state constant.
				)
			);
		}

		if ( ! self::is_persisted_state( $state ) ) {
			throw new SlotStateException( 'Invalid persisted slot state.' );
		}

		return $state;
	}

	/**
	 * Returns whether a persisted state is terminal or commit-locked (cannot be reopened or deleted early).
	 *
	 * @param string $state Persisted state.
	 * @return bool
	 */
	public static function is_terminal_or_locked( string $state ): bool {
		return in_array(
			$state,
			[
				self::BOOKING_IN_PROGRESS,
				self::BOOKED,
				self::NEEDS_REVIEW_LOCKED,
			],
			true
		);
	}

	/**
	 * Returns whether a persisted state is a finalized/locked terminal state preserved in tombstones.
	 *
	 * @param string $state Persisted state.
	 * @return bool
	 */
	public static function is_terminal_tombstone_state( string $state ): bool {
		return in_array( $state, [ self::BOOKED, self::NEEDS_REVIEW_LOCKED ], true );
	}

	/**
	 * Checks whether a state transition is permitted for the specified actor per slot-state-machine.md.
	 *
	 * @param string $from_state Current persisted state.
	 * @param string $to_state   Target persisted state.
	 * @param string $actor      Transition actor constant.
	 * @return bool
	 */
	public static function can_transition( string $from_state, string $to_state, string $actor ): bool {
		if ( ! self::is_persisted_state( $from_state ) || ! self::is_persisted_state( $to_state ) ) {
			return false;
		}

		// Confirmed booked rows are strictly terminal until past-slot cleanup after ends_at_utc.
		if ( self::BOOKED === $from_state ) {
			return false;
		}

		if ( self::NEEDS_REVIEW_LOCKED === $from_state ) {
			return self::ACTOR_INCIDENT_FINALIZATION === $actor
				&& in_array( $to_state, [ self::BOOKED, self::UNAVAILABLE ], true );
		}

		if ( self::BOOKING_IN_PROGRESS === $from_state ) {
			if ( self::ACTOR_BOOKING_WORKER === $actor ) {
				return in_array( $to_state, [ self::BOOKED, self::AVAILABLE ], true );
			}

			if ( self::ACTOR_RECOVERY === $actor ) {
				return self::NEEDS_REVIEW_LOCKED === $to_state;
			}

			return false;
		}

		if ( self::AVAILABLE === $from_state ) {
			if ( self::ACTOR_CALENDAR_ADMIN === $actor ) {
				return in_array( $to_state, [ self::AVAILABLE, self::UNAVAILABLE ], true );
			}

			if ( self::ACTOR_BOOKING_WORKER === $actor ) {
				return self::BOOKING_IN_PROGRESS === $to_state;
			}

			return false;
		}

		if ( self::UNAVAILABLE === $from_state ) {
			return self::ACTOR_CALENDAR_ADMIN === $actor
				&& in_array( $to_state, [ self::AVAILABLE, self::UNAVAILABLE ], true );
		}

		return false;
	}

	/**
	 * Asserts that a state transition is permitted for the given actor, throwing SlotStateException otherwise.
	 *
	 * @param string $from_state Current persisted state.
	 * @param string $to_state   Target persisted state.
	 * @param string $actor      Transition actor constant.
	 * @return void
	 * @throws SlotStateException When transition or actor is forbidden.
	 */
	public static function assert_transition_allowed( string $from_state, string $to_state, string $actor ): void {
		self::assert_persisted_state( $from_state );
		self::assert_persisted_state( $to_state );

		if ( self::can_transition( $from_state, $to_state, $actor ) ) {
			return;
		}

		if ( self::BOOKED === $from_state ) {
			throw new SlotStateException( 'Terminal booked slot cannot transition or reopen.' );
		}

		if ( self::NEEDS_REVIEW_LOCKED === $from_state ) {
			throw new SlotStateException( 'A needs_review_locked slot may only be finalized to booked or unavailable by incident finalization.' );
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed state/actor constants in internal domain exception.
		throw new SlotStateException(
			sprintf(
				'Forbidden slot transition from "%s" to "%s" for actor "%s".',
				$from_state,
				$to_state,
				$actor
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}
