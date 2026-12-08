<?php
/**
 * Atomic acquire, reuse, and cross-slot replace hold service following the normative HOLD protocol (IMP-022).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\GridValidationException;
use MahanClinic\Booking\Booking\Scheduling\LocalHorizon;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SlotGridGenerator;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\DeadlockRetryExhaustedException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;

/**
 * Enforces context -> ascending slot_id -> hold lock order, 10-minute DB leases, same-slot reuse, atomic replacement, and single deadlock retry.
 */
final class SlotHoldService {

	/**
	 * Queryable connection for DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Transaction runner with UTC session verification and single deadlock retry.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Hold context repository.
	 *
	 * @var HoldContextRepository
	 */
	private HoldContextRepository $contexts;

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
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Service-doctor assignment repository.
	 *
	 * @var ServiceDoctorAssignmentRepository
	 */
	private ServiceDoctorAssignmentRepository $assignments;

	/**
	 * Global scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Local Didar integration readiness evaluator (never calls Didar HTTP).
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $integration_readiness;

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
	 * Optional deterministic DB UTC now provider for unit tests.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Optional test barrier hook invoked after locking HoldContext and immediately before locking DoctorSlots.
	 *
	 * @var callable|null
	 */
	private $before_slot_lock_hook;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection            Active queryable connection.
	 * @param TransactionRunner                    $transactions          Explicit UTC transaction runner.
	 * @param HoldContextRepository                $contexts              Hold context repository.
	 * @param DoctorSlotRepository                 $slots                 Doctor slot repository.
	 * @param SlotHoldRepository                   $holds                 Slot hold repository.
	 * @param DoctorRepository                     $doctors               Doctor repository.
	 * @param ServiceDoctorAssignmentRepository    $assignments           Assignment repository.
	 * @param SchedulingSettingsRepository         $settings              Scheduling settings repository.
	 * @param IntegrationReadinessEvaluator        $integration_readiness Local integration readiness evaluator.
	 * @param TimezoneAuthority                    $timezone_authority    WordPress timezone authority.
	 * @param SchedulingMaintenanceStore|null      $maintenance_store     Optional maintenance mode store.
	 * @param callable|null                        $utc_now_provider      Optional UTC DateTimeImmutable provider.
	 * @param callable|null                        $before_slot_lock_hook Optional concurrency-barrier test hook.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		TransactionRunner $transactions,
		HoldContextRepository $contexts,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		DoctorRepository $doctors,
		ServiceDoctorAssignmentRepository $assignments,
		SchedulingSettingsRepository $settings,
		IntegrationReadinessEvaluator $integration_readiness,
		TimezoneAuthority $timezone_authority,
		?SchedulingMaintenanceStore $maintenance_store = null,
		?callable $utc_now_provider = null,
		?callable $before_slot_lock_hook = null
	) {
		$this->connection            = $connection;
		$this->transactions          = $transactions;
		$this->contexts              = $contexts;
		$this->slots                 = $slots;
		$this->holds                 = $holds;
		$this->doctors               = $doctors;
		$this->assignments           = $assignments;
		$this->settings              = $settings;
		$this->integration_readiness = $integration_readiness;
		$this->timezone_authority    = $timezone_authority;
		$this->maintenance_store     = $maintenance_store ?? new SchedulingMaintenanceStore();
		$this->utc_now_provider      = $utc_now_provider;
		$this->before_slot_lock_hook = $before_slot_lock_hook;
	}

	/**
	 * Atomically acquires a new 10-minute hold, reuses an existing same-slot hold, or replaces a different-slot hold.
	 *
	 * Lock order: mc_hold_contexts (context_hash) -> mc_doctor_slots (ascending slot_id) -> mc_slot_holds (ascending slot_id).
	 * Never uses application/cache locks, never rotates same-slot reuse, and never drops an existing valid hold on failed replacement.
	 *
	 * @param string      $slot_uuid                    Target slot UUID.
	 * @param string      $doctor_uuid                  Selected doctor UUID.
	 * @param FormContext $context                      Verified opaque context carrying BINARY(32) context_hash.
	 * @param string|null $claimed_hold_token           Optional raw hold token when reusing or replacing an existing hold.
	 * @param string|null $service_uuid                 Optional active service UUID to verify assignment eligibility.
	 * @param int|null    $expected_scheduling_revision Optional global scheduling revision check.
	 * @return SlotHoldAcquireResult
	 * @throws SlotHoldException When configuration/eligibility/validation fails, slot is unavailable, hold is invalid/expired, or deadlock retries exhaust.
	 */
	public function acquire_hold(
		string $slot_uuid,
		string $doctor_uuid,
		FormContext $context,
		?string $claimed_hold_token = null,
		?string $service_uuid = null,
		?int $expected_scheduling_revision = null
	): SlotHoldAcquireResult {
		$requested_slot_id_binary = $this->parse_uuid_or_throw( $slot_uuid, 'slot' );
		$doctor_id_binary         = $this->parse_uuid_or_throw( $doctor_uuid, 'doctor' );
		$service_id_binary        = null !== $service_uuid ? $this->parse_uuid_or_throw( $service_uuid, 'service' ) : null;
		$claimed_token            = ( null !== $claimed_hold_token && '' !== $claimed_hold_token ) ? $claimed_hold_token : null;
		$context_hash             = $context->context_hash();

		// Fast pre-transaction gate checks avoid creating mc_hold_contexts rows when booking is disabled or misconfigured.
		$this->assert_gates_healthy_before_transaction();

		try {
			return $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use (
					$requested_slot_id_binary,
					$doctor_id_binary,
					$service_id_binary,
					$context_hash,
					$claimed_token,
					$expected_scheduling_revision
				): SlotHoldAcquireResult {
					return $this->execute_acquire_in_transaction(
						$conn,
						$requested_slot_id_binary,
						$doctor_id_binary,
						$service_id_binary,
						$context_hash,
						$claimed_token,
						$expected_scheduling_revision
					);
				}
			);
		} catch ( DeadlockRetryExhaustedException $exception ) {
			unset( $exception );
			throw SlotHoldException::retry();
		} catch ( DatabaseQueryException $exception ) {
			if ( DeadlockClassifier::is_duplicate_key( $exception ) ) {
				throw SlotHoldException::slot_unavailable();
			}

			if ( DeadlockClassifier::is_lock_wait_timeout( $exception ) ) {
				throw SlotHoldException::retry();
			}

			throw SlotHoldException::internal_error();
		}
	}

	/**
	 * Releases an existing hold using exact slot_id + context_hash + hold_token_hash matching (HOLD / TEST H6).
	 *
	 * Lock order: mc_hold_contexts (context_hash) -> mc_doctor_slots (slot_id) -> mc_slot_holds (slot_id).
	 * A stale release (including an old slot/token after replacement) deletes zero rows and leaves any replacement untouched.
	 *
	 * @param string      $slot_uuid  Target slot UUID.
	 * @param FormContext $context    Verified opaque context carrying BINARY(32) context_hash.
	 * @param string      $hold_token Raw hold token presented by caller.
	 * @param string      $reason     Release reason constant from SlotHoldReleaseResult::ALLOWED_REASONS.
	 * @return SlotHoldReleaseResult
	 * @throws SlotHoldException When slot UUID or release reason is invalid, or deadlock retries exhaust.
	 */
	public function release_hold(
		string $slot_uuid,
		FormContext $context,
		string $hold_token,
		string $reason = SlotHoldReleaseResult::REASON_CANCEL
	): SlotHoldReleaseResult {
		$slot_id_binary       = $this->parse_uuid_or_throw( $slot_uuid, 'slot' );
		$normalized_slot_uuid = Uuid::from_binary( $slot_id_binary );

		if ( ! in_array( $reason, SlotHoldReleaseResult::ALLOWED_REASONS, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed domain error code constant.
			throw new SlotHoldException( 'Invalid hold release reason.', 400, SlotHoldException::CODE_INVALID_SLOT_ID );
		}

		if ( '' === $hold_token ) {
			return SlotHoldReleaseResult::not_released( $normalized_slot_uuid, $reason );
		}

		$token_hash   = Crypto::hash_token( $hold_token );
		$context_hash = $context->context_hash();

		try {
			return $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use (
					$slot_id_binary,
					$normalized_slot_uuid,
					$context_hash,
					$token_hash,
					$reason
				): SlotHoldReleaseResult {
					return $this->execute_release_in_transaction(
						$conn,
						$slot_id_binary,
						$normalized_slot_uuid,
						$context_hash,
						$token_hash,
						$reason
					);
				}
			);
		} catch ( DeadlockRetryExhaustedException $exception ) {
			unset( $exception );
			throw SlotHoldException::retry();
		} catch ( DatabaseQueryException $exception ) {
			if ( DeadlockClassifier::is_lock_wait_timeout( $exception ) ) {
				throw SlotHoldException::retry();
			}

			throw SlotHoldException::internal_error();
		}
	}

	/**
	 * Releases a hold for explicit in-flow cancellation using exact slot+context+token matching.
	 *
	 * @param string      $slot_uuid  Held slot UUID.
	 * @param FormContext $context    Verified opaque context.
	 * @param string      $hold_token Raw hold token.
	 * @return SlotHoldReleaseResult
	 */
	public function release_for_cancel( string $slot_uuid, FormContext $context, string $hold_token ): SlotHoldReleaseResult {
		return $this->release_hold( $slot_uuid, $context, $hold_token, SlotHoldReleaseResult::REASON_CANCEL );
	}

	/**
	 * Releases a hold before changing service, doctor, date, or slot selection (FR-006 / HOLD).
	 *
	 * @param string      $slot_uuid    Held slot UUID.
	 * @param FormContext $context      Verified opaque context.
	 * @param string      $hold_token   Raw hold token.
	 * @param string      $change_scope Change reason (change_service, change_doctor, change_date, change_selection).
	 * @return SlotHoldReleaseResult
	 */
	public function release_for_change(
		string $slot_uuid,
		FormContext $context,
		string $hold_token,
		string $change_scope = SlotHoldReleaseResult::REASON_CHANGE_SELECTION
	): SlotHoldReleaseResult {
		return $this->release_hold( $slot_uuid, $context, $hold_token, $change_scope );
	}

	/**
	 * Executes exact hold release inside an active transaction following HoldContext -> DoctorSlot -> SlotHold lock order.
	 *
	 * @param DatabaseConnectionInterface $conn                 Active transaction connection.
	 * @param string                      $slot_id_binary       16-byte binary slot UUID.
	 * @param string                      $normalized_slot_uuid Canonical slot UUID string.
	 * @param string                      $context_hash         32-byte binary context_hash.
	 * @param string                      $token_hash           32-byte binary SHA-256 hold token hash.
	 * @param string                      $reason               Allowlisted release reason.
	 * @return SlotHoldReleaseResult
	 * @throws SlotHoldException When clearing a matching context pointer unexpectedly fails.
	 */
	private function execute_release_in_transaction(
		DatabaseConnectionInterface $conn,
		string $slot_id_binary,
		string $normalized_slot_uuid,
		string $context_hash,
		string $token_hash,
		string $reason
	): SlotHoldReleaseResult {
		// Step 1: Lock HoldContext first.
		$locked_context = $this->contexts->lock_existing_context( $context_hash );
		if ( null === $locked_context ) {
			return SlotHoldReleaseResult::not_released( $normalized_slot_uuid, $reason );
		}

		$utc_now = $this->capture_utc_now( $conn );

		if ( is_callable( $this->before_slot_lock_hook ) ) {
			call_user_func(
				$this->before_slot_lock_hook,
				$context_hash,
				$slot_id_binary,
				$locked_context->current_slot_id_binary()
			);
		}

		// Step 2: Lock DoctorSlot second, then SlotHold third.
		$this->slots->lock_slot_by_id( $slot_id_binary );
		$this->holds->lock_holds_by_slot_ids( [ $slot_id_binary ] );

		// Step 3: Delete strictly on slot_id + context_hash + hold_token_hash match.
		$deleted = $this->holds->delete_by_slot_context_and_token_hash( $slot_id_binary, $context_hash, $token_hash );
		if ( 1 !== $deleted ) {
			return SlotHoldReleaseResult::not_released( $normalized_slot_uuid, $reason );
		}

		// Clear context pointer only when it still references the released slot (never touches a newer replacement pointer).
		if ( $locked_context->current_slot_id_binary() === $slot_id_binary ) {
			$cleared = $this->contexts->update_current_slot_id( $context_hash, null, $slot_id_binary, $utc_now, true );
			if ( ! $cleared ) {
				throw SlotHoldException::internal_error();
			}
		}

		return SlotHoldReleaseResult::released( $normalized_slot_uuid, $reason );
	}

	/**
	 * Executes the normative HOLD step 1-6 acquire/reuse/replace sequence inside an active transaction.
	 *
	 * @param DatabaseConnectionInterface $conn                         Active transaction connection.
	 * @param string                      $requested_slot_id_binary     16-byte binary target slot UUID.
	 * @param string                      $doctor_id_binary             16-byte binary doctor UUID.
	 * @param string|null                 $service_id_binary            Optional 16-byte binary service UUID.
	 * @param string                      $context_hash                 32-byte binary context_hash.
	 * @param string|null                 $claimed_token                Optional non-empty raw claimed token.
	 * @param int|null                    $expected_scheduling_revision Optional scheduling revision guard.
	 * @return SlotHoldAcquireResult
	 * @throws SlotHoldException When any lock/state/token/prerequisite guard fails (triggering rollback).
	 */
	private function execute_acquire_in_transaction(
		DatabaseConnectionInterface $conn,
		string $requested_slot_id_binary,
		string $doctor_id_binary,
		?string $service_id_binary,
		string $context_hash,
		?string $claimed_token,
		?int $expected_scheduling_revision
	): SlotHoldAcquireResult {
		// Step 1: Lock HoldContext first and capture database UTC clock once.
		$locked_context     = $this->contexts->ensure_and_lock_context( $context_hash );
		$old_slot_id_binary = $locked_context->current_slot_id_binary();
		$utc_now            = $this->capture_utc_now( $conn );

		if ( is_callable( $this->before_slot_lock_hook ) ) {
			call_user_func( $this->before_slot_lock_hook, $context_hash, $requested_slot_id_binary, $old_slot_id_binary );
		}

		// Step 2: Lock involved DoctorSlots in ascending binary slot_id order, then corresponding SlotHolds.
		$lock_slot_ids = [ $requested_slot_id_binary ];
		if ( null !== $old_slot_id_binary && $old_slot_id_binary !== $requested_slot_id_binary ) {
			$lock_slot_ids[] = $old_slot_id_binary;
		}

		$locked_slots = $this->slots->lock_slots_by_ids( $lock_slot_ids );
		$locked_holds = $this->holds->lock_holds_by_slot_ids( $lock_slot_ids );

		// Re-check scheduling, readiness, catalog eligibility, and requested slot invariants under locks.
		$site_timezone = $this->validate_locked_prerequisites(
			$locked_slots[ $requested_slot_id_binary ] ?? null,
			$doctor_id_binary,
			$service_id_binary,
			$utc_now,
			$expected_scheduling_revision
		);

		$requested_slot = $locked_slots[ $requested_slot_id_binary ];

		// Step 3: Classify holds strictly after locks.
		$requested_hold = $locked_holds[ $requested_slot_id_binary ] ?? null;
		$old_hold       = null !== $old_slot_id_binary ? ( $locked_holds[ $old_slot_id_binary ] ?? null ) : null;

		// Reject immediately if another context holds an unexpired lease on the requested slot.
		if ( null !== $requested_hold && $requested_hold->context_hash() !== $context_hash && $requested_hold->expires_at() > $utc_now ) {
			throw SlotHoldException::slot_unavailable();
		}

		// Evaluate this context's pointed old slot and hold ownership.
		if ( null !== $old_slot_id_binary && null !== $old_hold && $old_hold->context_hash() === $context_hash ) {
			if ( $old_hold->expires_at() > $utc_now ) {
				// Unexpired context-owned row requires matching claimed token.
				if ( null === $claimed_token || ! Crypto::verify_token_hash( $claimed_token, $old_hold->hold_token_hash() ) ) {
					throw SlotHoldException::hold_invalid();
				}

				// Step 4: Same-slot reuse (never rotates token or extends expiry).
				if ( $old_slot_id_binary === $requested_slot_id_binary ) {
					return SlotHoldAcquireResult::reused(
						$requested_slot->slot_id(),
						$claimed_token,
						$old_hold->issued_at(),
						$old_hold->expires_at(),
						$site_timezone
					);
				}

				// Step 5: Valid cross-slot replacement via single-row UPDATE (never creates a second hold row).
				if ( null !== $requested_hold ) {
					if ( ! $this->holds->delete_expired_hold_under_slot_lock( $requested_hold, $utc_now ) ) {
						throw SlotHoldException::slot_unavailable();
					}
				}

				$new_raw_token  = Crypto::generate_token( Crypto::DEFAULT_TOKEN_BYTES );
				$new_token_hash = Crypto::hash_token( $new_raw_token );
				$replaced_hold  = $this->holds->replace_locked_hold(
					$old_hold,
					$requested_slot_id_binary,
					$new_token_hash,
					$utc_now,
					NonSecretConfig::HOLD_DURATION_MINUTES
				);

				if ( null === $replaced_hold ) {
					throw SlotHoldException::hold_expired();
				}

				$pointer_updated = $this->contexts->update_current_slot_id(
					$context_hash,
					$requested_slot_id_binary,
					$old_slot_id_binary,
					$utc_now,
					true
				);

				if ( ! $pointer_updated ) {
					throw SlotHoldException::slot_unavailable();
				}

				return SlotHoldAcquireResult::replaced(
					$requested_slot->slot_id(),
					$new_raw_token,
					$replaced_hold->issued_at(),
					$replaced_hold->expires_at(),
					$site_timezone
				);
			}

			// Expired context-owned old hold (H3c): delete expired hold row and clear pointer before new insertion.
			if ( ! $this->holds->delete_expired_hold_under_slot_lock( $old_hold, $utc_now ) ) {
				throw SlotHoldException::slot_unavailable();
			}

			if ( ! $this->contexts->update_current_slot_id( $context_hash, null, $old_slot_id_binary, $utc_now, true ) ) {
				throw SlotHoldException::slot_unavailable();
			}

			if ( $old_slot_id_binary === $requested_slot_id_binary ) {
				$requested_hold = null;
			}
		} elseif ( null !== $old_slot_id_binary ) {
			// Stale context pointer with no matching context-owned hold row: clear pointer before new insertion.
			if ( ! $this->contexts->update_current_slot_id( $context_hash, null, $old_slot_id_binary, $utc_now, true ) ) {
				throw SlotHoldException::slot_unavailable();
			}
		}

		// Step 6: Normal new-hold insertion path.
		if ( null !== $requested_hold ) {
			if ( $requested_hold->context_hash() === $context_hash && $requested_hold->expires_at() > $utc_now ) {
				throw SlotHoldException::hold_invalid();
			}

			// Expired row on requested slot: delete under slot lock without locking or updating its owning context.
			if ( ! $this->holds->delete_expired_hold_under_slot_lock( $requested_hold, $utc_now ) ) {
				throw SlotHoldException::slot_unavailable();
			}
		}

		$new_raw_token  = Crypto::generate_token( Crypto::DEFAULT_TOKEN_BYTES );
		$new_token_hash = Crypto::hash_token( $new_raw_token );
		$inserted_hold  = $this->holds->insert_hold(
			$requested_slot_id_binary,
			$context_hash,
			$new_token_hash,
			$utc_now,
			NonSecretConfig::HOLD_DURATION_MINUTES
		);

		$pointer_set = $this->contexts->update_current_slot_id(
			$context_hash,
			$requested_slot_id_binary,
			null,
			$utc_now,
			true
		);

		if ( ! $pointer_set ) {
			throw SlotHoldException::slot_unavailable();
		}

		return SlotHoldAcquireResult::acquired(
			$requested_slot->slot_id(),
			$new_raw_token,
			$inserted_hold->issued_at(),
			$inserted_hold->expires_at(),
			$site_timezone
		);
	}

	/**
	 * Performs fast configuration/readiness checks prior to opening a transaction.
	 *
	 * @return void
	 * @throws SlotHoldException When readiness, maintenance mode, or global settings block holds.
	 */
	private function assert_gates_healthy_before_transaction(): void {
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw SlotHoldException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw SlotHoldException::maintenance_mode();
		}

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw SlotHoldException::scheduling_uninitialized();
		}

		$this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
	}

	/**
	 * Validates all readiness, timezone, catalog eligibility, grid/horizon, and slot invariants under slot locks.
	 *
	 * @param DoctorSlotRecord|null $requested_slot               Locked requested slot or null.
	 * @param string                $doctor_id_binary             16-byte binary doctor UUID.
	 * @param string|null           $service_id_binary            Optional 16-byte binary service UUID.
	 * @param DateTimeImmutable     $utc_now                      Captured transaction DB UTC instant.
	 * @param int|null              $expected_scheduling_revision Optional scheduling revision check.
	 * @return string Validated site IANA timezone name.
	 * @throws SlotHoldException When any prerequisite or requested slot check fails.
	 */
	private function validate_locked_prerequisites(
		?DoctorSlotRecord $requested_slot,
		string $doctor_id_binary,
		?string $service_id_binary,
		DateTimeImmutable $utc_now,
		?int $expected_scheduling_revision
	): string {
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw SlotHoldException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw SlotHoldException::maintenance_mode();
		}

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw SlotHoldException::scheduling_uninitialized();
		}

		$wp_tz = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );

		if ( null !== $expected_scheduling_revision && $settings->revision() !== $expected_scheduling_revision ) {
			throw SlotHoldException::slot_unavailable();
		}

		$doctor = $this->doctors->find_by_id( $doctor_id_binary );
		$rev    = $this->doctors->find_calendar_revision( $doctor_id_binary );
		if ( null === $doctor || ! $doctor->is_active() || null === $rev ) {
			throw SlotHoldException::slot_unavailable();
		}

		if ( null !== $service_id_binary && ! $this->assignments->is_pair_eligible_for_public_booking( $service_id_binary, $doctor_id_binary ) ) {
			throw SlotHoldException::slot_unavailable();
		}

		if ( null === $requested_slot || $requested_slot->doctor_id_binary() !== $doctor_id_binary ) {
			throw SlotHoldException::slot_unavailable();
		}

		if ( ! $requested_slot->is_selectable_without_hold( $utc_now ) ) {
			throw SlotHoldException::slot_unavailable();
		}

		try {
			$horizon   = LocalHorizon::from_utc_now( $utc_now, $wp_tz );
			$candidate = SlotGridGenerator::validate_slot_position(
				$settings->grid(),
				$horizon,
				$requested_slot->local_date(),
				substr( $requested_slot->local_start_time(), 0, 5 ),
				$wp_tz
			);
		} catch ( GridValidationException | DstTransitionException $exception ) {
			unset( $exception );
			throw SlotHoldException::slot_unavailable();
		}

		if (
			InstantCodec::format_db_utc( $requested_slot->starts_at_utc() ) !== $candidate->db_starts_at_utc()
			|| InstantCodec::format_db_utc( $requested_slot->ends_at_utc() ) !== $candidate->db_ends_at_utc()
		) {
			throw SlotHoldException::slot_unavailable();
		}

		return $wp_tz->getName();
	}

	/**
	 * Parses a canonical UUID string into 16-byte binary form.
	 *
	 * @param string $uuid  Raw UUID string.
	 * @param string $label Entity label ('slot', 'doctor', or 'service').
	 * @return string 16-byte binary UUID.
	 * @throws SlotHoldException When UUID syntax is invalid.
	 */
	private function parse_uuid_or_throw( string $uuid, string $label ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			if ( 'slot' === $label ) {
				throw SlotHoldException::invalid_slot_id();
			}
			if ( 'doctor' === $label ) {
				throw SlotHoldException::invalid_doctor_id();
			}

			throw SlotHoldException::invalid_service_id();
		}
	}

	/**
	 * Captures authoritative database UTC instant inside the locked transaction.
	 *
	 * @param DatabaseConnectionInterface $connection Active transaction connection.
	 * @return DateTimeImmutable
	 * @throws SlotHoldException When database UTC clock cannot be read.
	 */
	private function capture_utc_now( DatabaseConnectionInterface $connection ): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw SlotHoldException::internal_error();
			}

			return $provided->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		$raw = $connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw SlotHoldException::internal_error();
		}

		try {
			return InstantCodec::parse_db_utc( trim( $raw ) );
		} catch ( TimeException $exception ) {
			unset( $exception );
			throw SlotHoldException::internal_error();
		}
	}
}
