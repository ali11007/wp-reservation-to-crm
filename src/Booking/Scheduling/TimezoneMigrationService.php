<?php
/**
 * Timezone mismatch gate evaluator, non-sensitive preview builder, and controlled UTC-preserving migration service (TZ §4 / BR-017 / ADR-005 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneGateState;
use MahanClinic\Booking\Support\Uuid;
use Throwable;

/**
 * Detects direct WordPress timezone changes, blocks scheduling on mismatch, previews impact, and executes atomic UTC-preserving migration.
 */
final class TimezoneMigrationService {

	/**
	 * Queryable connection for non-locking preview reads and DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Global scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Doctor slot repository.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Slot hold repository.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Private calendar draft repository.
	 *
	 * @var CalendarDraftRepository
	 */
	private CalendarDraftRepository $drafts;

	/**
	 * Shared administrative slot invalidator (IMP-019).
	 *
	 * @var AdministrativeSlotInvalidator
	 */
	private AdministrativeSlotInvalidator $invalidator;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Authoritative WordPress IANA timezone mirror guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Scheduling maintenance mode option store.
	 *
	 * @var SchedulingMaintenanceStore
	 */
	private SchedulingMaintenanceStore $maintenance_store;

	/**
	 * Optional acting WordPress admin user ID provider.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Optional authoritative UTC now provider for deterministic unit/TZ testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection               Active queryable connection.
	 * @param SchedulingSettingsRepository         $settings                 Scheduling settings repository.
	 * @param DoctorSlotRepository                 $slots                    Slot repository.
	 * @param SlotHoldRepository                   $holds                    Hold repository.
	 * @param CalendarDraftRepository              $drafts                   Draft repository.
	 * @param AdministrativeSlotInvalidator        $invalidator              Shared slot invalidator.
	 * @param TransactionRunner                    $transactions             Transaction runner.
	 * @param CapabilityGuard                      $capability_guard         Capability guard.
	 * @param TimezoneAuthority                    $timezone_authority       WordPress timezone authority.
	 * @param SchedulingMaintenanceStore|null      $maintenance_store        Optional maintenance mode store.
	 * @param callable|null                        $current_user_id_provider Optional current WP user ID provider.
	 * @param callable|null                        $utc_now_provider         Optional UTC now provider.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		SchedulingSettingsRepository $settings,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		CalendarDraftRepository $drafts,
		AdministrativeSlotInvalidator $invalidator,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		TimezoneAuthority $timezone_authority,
		?SchedulingMaintenanceStore $maintenance_store = null,
		?callable $current_user_id_provider = null,
		?callable $utc_now_provider = null
	) {
		$this->connection               = $connection;
		$this->settings                 = $settings;
		$this->slots                    = $slots;
		$this->holds                    = $holds;
		$this->drafts                   = $drafts;
		$this->invalidator              = $invalidator;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->timezone_authority       = $timezone_authority;
		$this->maintenance_store        = $maintenance_store ?? new SchedulingMaintenanceStore();
		$this->current_user_id_provider = $current_user_id_provider;
		$this->utc_now_provider         = $utc_now_provider;
	}

	/**
	 * Evaluates overall scheduling readiness combining initialization, WordPress timezone/mirror gate, and maintenance mode.
	 *
	 * @return SchedulingGateStatus
	 */
	public function evaluate_scheduling_gate(): SchedulingGateStatus {
		$settings    = $this->settings->get();
		$mirror_tz   = null !== $settings ? $settings->site_timezone() : null;
		$tz_gate     = $this->timezone_authority->evaluate_gate( $mirror_tz );
		$maintenance = $this->maintenance_store->is_maintenance_mode() || $this->timezone_authority->is_maintenance_mode();

		if ( null === $settings ) {
			$code = $tz_gate->is_healthy() || TimezoneGateState::REASON_MIRROR_MISSING === $tz_gate->reason()
				? SchedulingGateStatus::CODE_UNINITIALIZED
				: $tz_gate->status_code();

			return new SchedulingGateStatus( false, $code, $maintenance, $tz_gate );
		}

		if ( ! $tz_gate->is_healthy() ) {
			return new SchedulingGateStatus( false, $tz_gate->status_code(), $maintenance, $tz_gate );
		}

		if ( $maintenance ) {
			return new SchedulingGateStatus( false, SchedulingGateStatus::CODE_MAINTENANCE, true, $tz_gate );
		}

		return new SchedulingGateStatus( true, SchedulingGateStatus::CODE_OK, false, $tz_gate );
	}

	/**
	 * Builds a non-sensitive preview of future slots, active/expired holds, drafts, and old/new projections (TZ §4).
	 *
	 * Never mutates data and never exposes customer, CRM, hold-secret, or draft-selection details.
	 *
	 * @return TimezoneMigrationPreview
	 * @throws TimezoneMigrationException When unauthorized or global scheduling settings are uninitialized.
	 */
	public function preview_migration(): TimezoneMigrationPreview {
		$this->assert_admin_authorized();

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw TimezoneMigrationException::scheduling_uninitialized();
		}

		$gate      = $this->timezone_authority->evaluate_gate( $settings->site_timezone() );
		$target_tz = $gate->timezone();
		if ( null === $target_tz ) {
			$target_tz = $this->timezone_authority->require_configured_timezone();
		}

		$utc_now        = $this->capture_utc_now( $this->connection );
		$target_horizon = LocalHorizon::from_utc_now( $utc_now, $target_tz );
		$future_slots   = $this->slots->find_all_future_slots();

		$slot_ids = [];
		foreach ( $future_slots as $slot ) {
			$slot_ids[] = $slot->slot_id_binary();
		}

		$hold_expiries      = $this->holds->find_hold_expiries_by_slot_ids( $slot_ids );
		$draft_count        = $this->drafts->count_all();
		$active_draft_count = $this->drafts->count_unexpired();
		$maintenance_active = $this->maintenance_store->is_maintenance_mode() || $this->timezone_authority->is_maintenance_mode();

		return $this->assemble_preview(
			$settings,
			$gate,
			$target_tz,
			$target_horizon,
			$utc_now,
			$future_slots,
			$hold_expiries,
			$draft_count,
			$active_draft_count,
			$maintenance_active
		);
	}

	/**
	 * Executes explicit confirmed UTC-preserving timezone migration inside one atomic transaction with maintenance mode.
	 *
	 * Lock order inside transaction: mc_scheduling_settings -> mc_calendar_revisions (asc doctor_id) ->
	 * mc_doctor_slots (asc slot_id) -> mc_slot_holds (asc slot_id) -> mc_calendar_drafts. Never locks mc_hold_contexts.
	 *
	 * @param bool     $confirm_migration            Must be true after administrator preview review.
	 * @param int|null $expected_scheduling_revision Optional CAS check against mc_scheduling_settings.revision.
	 * @return TimezoneMigrationResult
	 * @throws TimezoneMigrationException When unauthorized, unconfirmed, non-mismatched, blocked by booking_in_progress, CAS conflicts, or write fails.
	 * @throws Throwable                  Re-throws any transaction or validation failure after restoring maintenance mode and rolling back.
	 */
	public function migrate_timezone(
		bool $confirm_migration = false,
		?int $expected_scheduling_revision = null
	): TimezoneMigrationResult {
		$this->assert_admin_authorized();
		$actor_id = $this->resolve_actor_user_id();

		$pre_settings = $this->settings->get();
		if ( null === $pre_settings ) {
			throw TimezoneMigrationException::scheduling_uninitialized();
		}

		$pre_gate = $this->timezone_authority->evaluate_gate( $pre_settings->site_timezone() );
		if ( null === $pre_gate->timezone() ) {
			$this->timezone_authority->require_configured_timezone();
		}

		if ( TimezoneGateState::REASON_MIRROR_MISMATCH !== $pre_gate->reason() ) {
			throw TimezoneMigrationException::no_mismatch();
		}

		if ( ! $confirm_migration ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive preview object attached.
			throw TimezoneMigrationException::confirmation_required( $this->preview_migration() );
		}

		$previous_maintenance = $this->maintenance_store->is_maintenance_mode();
		$this->maintenance_store->set_maintenance_mode( true );

		try {
			$result = $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use (
					$expected_scheduling_revision,
					$actor_id
				): TimezoneMigrationResult {
					unset( $conn );

					// 1. Lock singleton scheduling settings and re-verify mismatch + CAS under lock.
					$locked_settings = $this->settings->lock_for_update();
					if ( null === $locked_settings ) {
						throw TimezoneMigrationException::scheduling_uninitialized();
					}

					$gate      = $this->timezone_authority->evaluate_gate( $locked_settings->site_timezone() );
					$target_tz = $gate->timezone();
					if ( null === $target_tz ) {
						$target_tz = $this->timezone_authority->require_configured_timezone();
					}

					if ( TimezoneGateState::REASON_MIRROR_MISMATCH !== $gate->reason() ) {
						throw TimezoneMigrationException::no_mismatch();
					}

					if ( null !== $expected_scheduling_revision && $locked_settings->revision() !== $expected_scheduling_revision ) {
						throw TimezoneMigrationException::conflict();
					}

					// 2. Lock all live doctor calendar revisions ascending.
					$locked_revisions = $this->settings->lock_all_calendar_revisions();

					// 3. Lock all future slots ascending by slot_id.
					$future_slots = $this->slots->lock_all_future_slots();

					// 4. Refuse migration if any slot has an active booking_in_progress commit lease (TZ-20).
					$in_progress_count = 0;
					$future_slot_ids   = [];
					foreach ( $future_slots as $slot ) {
						$future_slot_ids[] = $slot->slot_id_binary();
						if ( SlotState::BOOKING_IN_PROGRESS === $slot->state() ) {
							++$in_progress_count;
						}
					}

					if ( $in_progress_count > 0 ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer slot count only.
						throw TimezoneMigrationException::blocked_by_in_progress( $in_progress_count );
					}

					// 5. Invalidate all holds on non-terminal future slots via shared invalidator without touching mc_hold_contexts.
					$invalidated_hold_count = 0;
					$affected_doctor_map    = [];
					if ( [] !== $future_slot_ids ) {
						$invalidation           = $this->invalidator->invalidate_prelocked_slots(
							$future_slots,
							InvalidationPlan::delete_holds_only( $future_slot_ids )
						);
						$invalidated_hold_count = count( $invalidation->deleted_hold_slot_ids() );
						foreach ( $invalidation->affected_doctor_ids() as $doc_id_binary ) {
							$affected_doctor_map[ $doc_id_binary ] = true;
						}
					}

					// 6. Rebuild local projections from unchanged UTC instants in the new timezone and verify every row.
					$reprojected_count        = 0;
					$preserved_terminal_count = 0;
					$expected_invariants      = [];

					foreach ( $future_slots as $slot ) {
						if ( $slot->is_terminal_or_locked() ) {
							++$preserved_terminal_count;
						}

						$projection   = LocalDateTimeProjector::project_utc_to_local( $slot->starts_at_utc(), $target_tz );
						$needs_update = $slot->local_date() !== $projection->local_date()
							|| $slot->local_start_time() !== $projection->local_start_time();

						if ( $needs_update ) {
							$updated = $this->slots->update_local_projection_preserving_utc(
								$slot,
								$projection->local_date(),
								$projection->local_start_time()
							);

							if ( ! $updated ) {
								throw TimezoneMigrationException::migration_failed(
									'Failed to update slot local projection during controlled timezone migration.'
								);
							}

							++$reprojected_count;
							$affected_doctor_map[ $slot->doctor_id_binary() ] = true;
						}

						$expected_invariants[ $slot->slot_id_binary() ] = [
							'starts_at_utc'    => InstantCodec::format_db_utc( $slot->starts_at_utc() ),
							'ends_at_utc'      => InstantCodec::format_db_utc( $slot->ends_at_utc() ),
							'state'            => $slot->state(),
							'enabled'          => $slot->enabled(),
							'local_date'       => $projection->local_date(),
							'local_start_time' => $projection->local_start_time(),
						];
					}

					if ( [] !== $expected_invariants ) {
						$this->verify_rebuilt_future_slots( $expected_invariants, $target_tz );
					}

					// 7. Invalidate/delete all calendar drafts in the same transaction (TZ-22).
					$deleted_draft_count = $this->drafts->delete_all_for_timezone_migration();

					// 8. Update timezone mirror and increment global scheduling revision once.
					$updated_settings = $this->settings->update_timezone_mirror_and_increment_revision( $target_tz->getName() );

					// 9. Increment affected doctor revisions once and sync global scheduling_revision across all live doctors.
					$affected_doctor_ids   = [];
					$unaffected_doctor_ids = [];
					foreach ( array_keys( $locked_revisions ) as $doctor_id_binary ) {
						if ( isset( $affected_doctor_map[ $doctor_id_binary ] ) ) {
							$affected_doctor_ids[] = $doctor_id_binary;
						} else {
							$unaffected_doctor_ids[] = $doctor_id_binary;
						}
					}

					$this->settings->apply_global_revision_to_calendar_revisions(
						$updated_settings->revision(),
						$affected_doctor_ids,
						$unaffected_doctor_ids,
						$actor_id
					);

					$affected_uuids = array_map(
						static fn ( string $binary ): string => Uuid::from_binary( $binary ),
						$affected_doctor_ids
					);

					return new TimezoneMigrationResult(
						$locked_settings->site_timezone(),
						$updated_settings->site_timezone(),
						$locked_settings->revision(),
						$updated_settings->revision(),
						count( $future_slots ),
						$reprojected_count,
						$preserved_terminal_count,
						$invalidated_hold_count,
						$deleted_draft_count,
						$affected_uuids,
						$updated_settings
					);
				}
			);
		} catch ( Throwable $exception ) {
			$this->restore_maintenance_mode_safely( $previous_maintenance );
			throw $exception;
		}

		// Migration committed cleanly and mirror now matches WordPress timezone; exit maintenance mode.
		$this->maintenance_store->set_maintenance_mode( false );

		return $result;
	}

	/**
	 * Verifies every future slot after projection updates inside the transaction to catch truncation or state/UTC drift before commit.
	 *
	 * @param array<string, array{starts_at_utc:string,ends_at_utc:string,state:string,enabled:bool,local_date:string,local_start_time:string}> $expected_invariants Expected invariants keyed by binary slot_id.
	 * @param DateTimeZone                                                                                                                      $target_tz           Validated target timezone.
	 * @return void
	 * @throws TimezoneMigrationException When any slot count, UTC byte, state, or rebuilt local projection mismatches.
	 */
	private function verify_rebuilt_future_slots( array $expected_invariants, DateTimeZone $target_tz ): void {
		$reloaded = $this->slots->lock_all_future_slots();
		if ( count( $reloaded ) !== count( $expected_invariants ) ) {
			throw TimezoneMigrationException::migration_failed(
				'Future slot count changed unexpectedly during timezone migration verification.'
			);
		}

		foreach ( $reloaded as $verified_slot ) {
			$slot_id = $verified_slot->slot_id_binary();
			if ( ! isset( $expected_invariants[ $slot_id ] ) ) {
				throw TimezoneMigrationException::migration_failed(
					'Unexpected future slot encountered during timezone migration verification.'
				);
			}

			$expected = $expected_invariants[ $slot_id ];

			if ( InstantCodec::format_db_utc( $verified_slot->starts_at_utc() ) !== $expected['starts_at_utc']
				|| InstantCodec::format_db_utc( $verified_slot->ends_at_utc() ) !== $expected['ends_at_utc']
				|| $verified_slot->state() !== $expected['state']
				|| $verified_slot->enabled() !== $expected['enabled']
			) {
				throw TimezoneMigrationException::migration_failed(
					'Slot UTC instant or durable state verification failed during timezone migration.'
				);
			}

			if ( $verified_slot->local_date() !== $expected['local_date']
				|| $verified_slot->local_start_time() !== $expected['local_start_time']
			) {
				throw TimezoneMigrationException::migration_failed(
					'Rebuilt local projection verification failed during timezone migration.'
				);
			}

			LocalDateTimeProjector::assert_stored_projection_matches(
				$verified_slot->starts_at_utc(),
				$verified_slot->local_date(),
				$verified_slot->local_start_time(),
				$target_tz
			);
		}
	}

	/**
	 * Builds non-sensitive TimezoneMigrationPreview from read snapshots.
	 *
	 * @param SchedulingSettingsRecord         $settings           Current settings record.
	 * @param TimezoneGateState                $gate               Evaluated timezone gate.
	 * @param DateTimeZone                     $target_tz          Validated target timezone.
	 * @param LocalHorizon                     $target_horizon     30-day horizon in target timezone.
	 * @param DateTimeImmutable                $utc_now            Captured UTC now instant.
	 * @param DoctorSlotRecord[]               $future_slots       Future slot records.
	 * @param array<string, DateTimeImmutable> $hold_expiries      Hold expiry map keyed by binary slot_id.
	 * @param int                              $draft_count        Total draft count.
	 * @param int                              $active_draft_count Unexpired draft count.
	 * @param bool                             $maintenance_active Current maintenance mode flag.
	 * @return TimezoneMigrationPreview
	 */
	private function assemble_preview(
		SchedulingSettingsRecord $settings,
		TimezoneGateState $gate,
		DateTimeZone $target_tz,
		LocalHorizon $target_horizon,
		DateTimeImmutable $utc_now,
		array $future_slots,
		array $hold_expiries,
		int $draft_count,
		int $active_draft_count,
		bool $maintenance_active
	): TimezoneMigrationPreview {
		$available_count           = 0;
		$unavailable_count         = 0;
		$active_hold_count         = 0;
		$expired_hold_count        = 0;
		$booking_in_progress_count = 0;
		$booked_count              = 0;
		$needs_review_locked_count = 0;

		$all_items         = [];
		$changed_items     = [];
		$off_grid_items    = [];
		$terminal_items    = [];
		$in_progress_items = [];

		foreach ( $future_slots as $slot ) {
			$slot_binary      = $slot->slot_id_binary();
			$has_active_hold  = false;
			$has_expired_hold = false;

			if ( isset( $hold_expiries[ $slot_binary ] ) ) {
				if ( $hold_expiries[ $slot_binary ] > $utc_now ) {
					$has_active_hold = true;
					++$active_hold_count;
				} else {
					$has_expired_hold = true;
					++$expired_hold_count;
				}
			}

			switch ( $slot->state() ) {
				case SlotState::AVAILABLE:
					++$available_count;
					break;
				case SlotState::UNAVAILABLE:
					++$unavailable_count;
					break;
				case SlotState::BOOKING_IN_PROGRESS:
					++$booking_in_progress_count;
					break;
				case SlotState::BOOKED:
					++$booked_count;
					break;
				case SlotState::NEEDS_REVIEW_LOCKED:
					++$needs_review_locked_count;
					break;
			}

			$old_date           = $slot->local_date();
			$old_hm             = substr( $slot->local_start_time(), 0, 5 );
			$new_projection     = LocalDateTimeProjector::project_utc_to_local( $slot->starts_at_utc(), $target_tz );
			$new_date           = $new_projection->local_date();
			$new_hm             = $new_projection->local_time_hm();
			$projection_changed = ( $old_date !== $new_date || $old_hm !== $new_hm );
			$outside_new_grid   = ! $settings->grid()->contains_start_time( $new_hm );
			$outside_horizon    = ! $target_horizon->contains_date( $new_date );
			$dst_transition     = $this->detect_dst_transition( $new_date, $new_hm, $target_tz );
			$is_terminal        = SlotState::BOOKED === $slot->state() || SlotState::NEEDS_REVIEW_LOCKED === $slot->state();

			$item = new TimezoneMigrationSlotPreviewItem(
				$slot->slot_id(),
				$slot->doctor_id(),
				$slot->state(),
				$slot->enabled(),
				$has_active_hold,
				$has_expired_hold,
				InstantCodec::format_api_utc( $slot->starts_at_utc() ),
				InstantCodec::format_api_utc( $slot->ends_at_utc() ),
				$old_date,
				$old_hm,
				$new_date,
				$new_hm,
				$projection_changed,
				$outside_new_grid,
				$outside_horizon,
				$dst_transition,
				$is_terminal
			);

			$all_items[] = $item;

			if ( $projection_changed ) {
				$changed_items[] = $item;
			}

			if ( $outside_new_grid || $outside_horizon || null !== $dst_transition ) {
				$off_grid_items[] = $item;
			}

			if ( $is_terminal ) {
				$terminal_items[] = $item;
			}

			if ( SlotState::BOOKING_IN_PROGRESS === $slot->state() ) {
				$in_progress_items[] = $item;
			}
		}

		$mismatch_active        = TimezoneGateState::REASON_MIRROR_MISMATCH === $gate->reason();
		$blocked_by_in_progress = $booking_in_progress_count > 0;
		$blocking_reasons       = [];

		if ( ! $mismatch_active ) {
			$blocking_reasons[] = TimezoneMigrationException::CODE_NO_MISMATCH;
		}

		if ( $blocked_by_in_progress ) {
			$blocking_reasons[] = 'booking_in_progress';
		}

		$can_migrate = $mismatch_active && ! $blocked_by_in_progress;

		$warning_summary = sprintf(
			'Controlled UTC-preserving timezone migration from %s to %s keeps all slot UTC instants and terminal rows unchanged, invalidates %d active hold(s), deletes %d calendar draft(s), and updates %d changed local projection(s). %s',
			$settings->site_timezone(),
			$target_tz->getName(),
			$active_hold_count,
			$draft_count,
			count( $changed_items ),
			TimezoneMigrationPreview::CRM_OWNERSHIP_NOTICE
		);

		return new TimezoneMigrationPreview(
			$mismatch_active,
			$gate,
			$settings->site_timezone(),
			$target_tz->getName(),
			$settings->revision(),
			$maintenance_active,
			$can_migrate,
			$blocked_by_in_progress,
			$blocking_reasons,
			count( $future_slots ),
			$available_count,
			$unavailable_count,
			$active_hold_count,
			$expired_hold_count,
			$booking_in_progress_count,
			$booked_count,
			$needs_review_locked_count,
			$draft_count,
			$active_draft_count,
			$all_items,
			$changed_items,
			$off_grid_items,
			$terminal_items,
			$in_progress_items,
			$warning_summary
		);
	}

	/**
	 * Detects whether a reprojected local date+time falls on a DST transition in the target timezone.
	 *
	 * @param string       $local_date Gregorian YYYY-MM-DD local date.
	 * @param string       $local_hm   24-hour HH:mm local time.
	 * @param DateTimeZone $target_tz  Validated target IANA timezone.
	 * @return string|null 'gap', 'fold', or null when unambiguous.
	 */
	private function detect_dst_transition( string $local_date, string $local_hm, DateTimeZone $target_tz ): ?string {
		try {
			LocalDateTimeProjector::resolve_local_to_utc( $local_date, $local_hm, $target_tz, true );

			return null;
		} catch ( DstTransitionException $exception ) {
			return $exception->transition_type();
		}
	}

	/**
	 * Best-effort restoration of previous maintenance mode state after failed/rolled-back migration.
	 *
	 * @param bool $previous_maintenance Prior maintenance mode flag.
	 * @return void
	 */
	private function restore_maintenance_mode_safely( bool $previous_maintenance ): void {
		try {
			$this->maintenance_store->set_maintenance_mode( $previous_maintenance );
		} catch ( Throwable $restore_exception ) {
			unset( $restore_exception );
		}
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws TimezoneMigrationException When unauthorized.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw TimezoneMigrationException::forbidden();
		}
	}

	/**
	 * Resolves optional acting WordPress admin user ID.
	 *
	 * @return int|null
	 */
	private function resolve_actor_user_id(): ?int {
		if ( is_callable( $this->current_user_id_provider ) ) {
			$user_id = (int) call_user_func( $this->current_user_id_provider );

			return $user_id > 0 ? $user_id : null;
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();

			return $user_id > 0 ? $user_id : null;
		}

		return null;
	}

	/**
	 * Captures authoritative UTC instant once per preview from provider or database clock.
	 *
	 * @param DatabaseConnectionInterface $connection Active connection.
	 * @return DateTimeImmutable
	 * @throws TimezoneMigrationException When database UTC clock cannot be read.
	 */
	private function capture_utc_now( DatabaseConnectionInterface $connection ): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw TimezoneMigrationException::migration_failed( 'Custom UTC clock provider must return a DateTimeImmutable.' );
			}

			return $provided;
		}

		$raw = $connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw TimezoneMigrationException::migration_failed( 'Unable to read authoritative database UTC_TIMESTAMP(6).' );
		}

		return InstantCodec::parse_db_utc( trim( $raw ) );
	}
}
