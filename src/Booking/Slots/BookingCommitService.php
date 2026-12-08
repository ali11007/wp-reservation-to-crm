<?php
/**
 * Atomic booking commit lease, confirmed finalization, and failure release service (IMP-024).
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
use MahanClinic\Booking\Support\Database\TransactionException;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;

/**
 * Transitions a valid hold into a 120-second `booking_in_progress` commit lease before Didar HTTP calls,
 * and performs matching-token finalization to `booked` or unexpired failure release to `available`.
 */
final class BookingCommitService {

	/**
	 * Queryable connection for DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Explicit UTC transaction runner.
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
	 * Scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Local Didar integration readiness evaluator (never performs network HTTP calls).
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
	 * Optional deterministic UTC now provider for unit tests.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Optional test barrier hook invoked after locking HoldContext and before locking DoctorSlot.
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
	 * Atomically converts an exact unexpired hold into a 120-second `booking_in_progress` commit lease before any Didar HTTP call.
	 *
	 * Lock order: mc_hold_contexts (context_hash) -> mc_doctor_slots (slot_id) -> mc_slot_holds (slot_id).
	 * Deletes the hold row, clears HoldContext.current_slot_id, and stores a fresh commit_token_hash on mc_doctor_slots.
	 *
	 * @param string      $slot_uuid                    Target slot UUID.
	 * @param string      $doctor_uuid                  Selected doctor UUID.
	 * @param string      $service_uuid                 Selected service UUID.
	 * @param FormContext $context                      Verified opaque context carrying BINARY(32) context_hash.
	 * @param string      $hold_token                   Raw hold token held by the caller.
	 * @param int|null    $expected_scheduling_revision Optional scheduling revision guard.
	 * @return BookingCommitLease
	 * @throws BookingCommitException When inputs, prerequisites, slot availability, or hold validation fail.
	 */
	public function start_commit_lease(
		string $slot_uuid,
		string $doctor_uuid,
		string $service_uuid,
		FormContext $context,
		string $hold_token,
		?int $expected_scheduling_revision = null
	): BookingCommitLease {
		$slot_id_binary    = $this->parse_uuid_or_throw( $slot_uuid, 'slot' );
		$doctor_id_binary  = $this->parse_uuid_or_throw( $doctor_uuid, 'doctor' );
		$service_id_binary = $this->parse_uuid_or_throw( $service_uuid, 'service' );

		if ( '' === trim( $hold_token ) ) {
			throw BookingCommitException::hold_expired();
		}

		$this->assert_gates_healthy_before_transaction();

		$context_hash    = $context->context_hash();
		$hold_token_hash = Crypto::hash_token( $hold_token );

		try {
			return $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use (
					$slot_id_binary,
					$doctor_id_binary,
					$service_id_binary,
					$context_hash,
					$hold_token_hash,
					$expected_scheduling_revision
				): BookingCommitLease {
					return $this->execute_start_commit_in_transaction(
						$conn,
						$slot_id_binary,
						$doctor_id_binary,
						$service_id_binary,
						$context_hash,
						$hold_token_hash,
						$expected_scheduling_revision
					);
				}
			);
		} catch ( BookingCommitException $exception ) {
			throw $exception;
		} catch ( DeadlockRetryExhaustedException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::internal_error( $exception );
		} catch ( DatabaseQueryException $exception ) {
			if ( DeadlockClassifier::is_duplicate_key( $exception ) ) {
				throw BookingCommitException::slot_unavailable();
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::internal_error( $exception );
		} catch ( TransactionException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::internal_error( $exception );
		}
	}

	/**
	 * Finalizes `booking_in_progress` to `booked` after a confirmed Didar Deal creation, matching `commit_token_hash`.
	 *
	 * Never unlocks `needs_review_locked`. If database persistence fails, mc_doctor_slots remains
	 * `booking_in_progress` (unavailable for concurrent booking until recovery).
	 *
	 * @param BookingCommitLease $lease Active commit lease acquired by start_commit_lease().
	 * @return BookingCommitOutcome
	 * @throws BookingCommitException CODE_COMMIT_MISMATCH if slot/token/state does not match; CODE_FINAL_PERSISTENCE_FAILED on DB failure.
	 */
	public function finalize_booked( BookingCommitLease $lease ): BookingCommitOutcome {
		if ( '' === $lease->commit_token() ) {
			throw BookingCommitException::commit_mismatch();
		}

		$slot_id_binary    = $lease->slot_id_binary();
		$commit_token_hash = Crypto::hash_token( $lease->commit_token() );

		try {
			return $this->transactions->run(
				function () use ( $slot_id_binary, $commit_token_hash, $lease ): BookingCommitOutcome {
					$locked_slot = $this->slots->lock_slot_by_id( $slot_id_binary );

					if (
						null === $locked_slot
						|| SlotState::BOOKING_IN_PROGRESS !== $locked_slot->state()
						|| null === $locked_slot->commit_token_hash()
						|| ! Crypto::equals( $locked_slot->commit_token_hash(), $commit_token_hash )
					) {
						throw BookingCommitException::commit_mismatch();
					}

					$finalized = $this->slots->finalize_booked_from_commit( $locked_slot, $commit_token_hash );
					if ( ! $finalized ) {
						throw BookingCommitException::final_persistence_failed();
					}

					return BookingCommitOutcome::booked( $lease->slot_id() );
				}
			);
		} catch ( BookingCommitException $exception ) {
			throw $exception;
		} catch ( DeadlockRetryExhaustedException | TransactionException | DatabaseQueryException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::final_persistence_failed( $exception );
		}
	}

	/**
	 * Finalizes a confirmed Deal to `booked`, retrying final persistence once and preserving a safe `booked` outcome
	 * when final DB persistence fails (leaving `booking_in_progress` locked until recovery).
	 *
	 * @param BookingCommitLease $lease Active commit lease acquired after Didar Deal creation succeeded.
	 * @return BookingCommitOutcome
	 * @throws BookingCommitException CODE_COMMIT_MISMATCH when the caller no longer holds a matching commit lease.
	 */
	public function finalize_booked_safe( BookingCommitLease $lease ): BookingCommitOutcome {
		try {
			return $this->finalize_booked( $lease );
		} catch ( BookingCommitException $exception ) {
			if ( BookingCommitException::CODE_FINAL_PERSISTENCE_FAILED !== $exception->error_code() ) {
				throw $exception;
			}
		}

		try {
			return $this->finalize_booked( $lease );
		} catch ( BookingCommitException $exception ) {
			if ( BookingCommitException::CODE_FINAL_PERSISTENCE_FAILED === $exception->error_code() ) {
				return BookingCommitOutcome::booked_pending_review( $lease->slot_id() );
			}

			throw $exception;
		}
	}

	/**
	 * Releases an unexpired `booking_in_progress` commit lease back to `available` on worker-handled failure/timeout.
	 *
	 * Transitions `booking_in_progress` -> `available` ONLY when commit_token_hash matches and commit_expires_at > UTC now.
	 * Never unlocks `needs_review_locked` or expired commit leases (those await stale-lease recovery).
	 *
	 * @param BookingCommitLease $lease Active commit lease to release.
	 * @return BookingCommitOutcome
	 * @throws BookingCommitException CODE_COMMIT_MISMATCH on token/state/expiry mismatch; CODE_INTERNAL_ERROR on DB failure.
	 */
	public function release_commit_on_failure( BookingCommitLease $lease ): BookingCommitOutcome {
		if ( '' === $lease->commit_token() ) {
			throw BookingCommitException::commit_mismatch();
		}

		$slot_id_binary    = $lease->slot_id_binary();
		$commit_token_hash = Crypto::hash_token( $lease->commit_token() );

		try {
			return $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use ( $slot_id_binary, $commit_token_hash, $lease ): BookingCommitOutcome {
					$locked_slot = $this->slots->lock_slot_by_id( $slot_id_binary );
					$utc_now     = $this->capture_utc_now( $conn );

					if (
						null === $locked_slot
						|| SlotState::BOOKING_IN_PROGRESS !== $locked_slot->state()
						|| null === $locked_slot->commit_token_hash()
						|| ! Crypto::equals( $locked_slot->commit_token_hash(), $commit_token_hash )
						|| null === $locked_slot->commit_expires_at()
						|| $locked_slot->commit_expires_at() <= $utc_now
					) {
						throw BookingCommitException::commit_mismatch();
					}

					$released = $this->slots->release_commit_to_available( $locked_slot, $commit_token_hash );
					if ( ! $released ) {
						throw BookingCommitException::internal_error();
					}

					return BookingCommitOutcome::released_to_available( $lease->slot_id() );
				}
			);
		} catch ( BookingCommitException $exception ) {
			throw $exception;
		} catch ( DeadlockRetryExhaustedException | TransactionException | DatabaseQueryException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::internal_error( $exception );
		}
	}

	/**
	 * Executes HoldContext -> DoctorSlot -> SlotHold lock acquisition, exact hold deletion, and commit lease start.
	 *
	 * @param DatabaseConnectionInterface $conn                         Active transaction connection.
	 * @param string                      $slot_id_binary               16-byte binary target slot UUID.
	 * @param string                      $doctor_id_binary             16-byte binary doctor UUID.
	 * @param string                      $service_id_binary            16-byte binary service UUID.
	 * @param string                      $context_hash                 32-byte binary context_hash.
	 * @param string                      $hold_token_hash              32-byte binary SHA-256 hold token hash.
	 * @param int|null                    $expected_scheduling_revision Optional scheduling revision guard.
	 * @return BookingCommitLease
	 * @throws BookingCommitException When slot eligibility, hold ownership, expiry, or persistence fails.
	 */
	private function execute_start_commit_in_transaction(
		DatabaseConnectionInterface $conn,
		string $slot_id_binary,
		string $doctor_id_binary,
		string $service_id_binary,
		string $context_hash,
		string $hold_token_hash,
		?int $expected_scheduling_revision
	): BookingCommitLease {
		// Step 1: Lock HoldContext first.
		$locked_context = $this->contexts->lock_existing_context( $context_hash );
		$utc_now        = $this->capture_utc_now( $conn );

		if ( is_callable( $this->before_slot_lock_hook ) ) {
			call_user_func(
				$this->before_slot_lock_hook,
				$context_hash,
				$slot_id_binary,
				null !== $locked_context ? $locked_context->current_slot_id_binary() : null
			);
		}

		// Step 2: Lock DoctorSlot second, then SlotHold third.
		$locked_slot   = $this->slots->lock_slot_by_id( $slot_id_binary );
		$holds_by_slot = $this->holds->lock_holds_by_slot_ids( [ $slot_id_binary ] );
		$locked_hold   = $holds_by_slot[ $slot_id_binary ] ?? null;

		$site_timezone = $this->validate_locked_prerequisites(
			$locked_slot,
			$doctor_id_binary,
			$service_id_binary,
			$utc_now,
			$expected_scheduling_revision
		);

		// validate_locked_prerequisites() guarantees $locked_slot is non-null.
		if ( null === $locked_slot ) {
			throw BookingCommitException::slot_unavailable();
		}

		if (
			null === $locked_context
			|| null === $locked_hold
			|| $locked_hold->context_hash() !== $context_hash
			|| ! Crypto::equals( $locked_hold->hold_token_hash(), $hold_token_hash )
			|| $locked_hold->expires_at() <= $utc_now
		) {
			throw BookingCommitException::hold_expired();
		}

		$deleted = $this->holds->delete_by_slot_context_and_token_hash( $slot_id_binary, $context_hash, $hold_token_hash );
		if ( 1 !== $deleted ) {
			throw BookingCommitException::hold_expired();
		}

		if ( $locked_context->current_slot_id_binary() === $slot_id_binary ) {
			$cleared = $this->contexts->update_current_slot_id( $context_hash, null, $slot_id_binary, $utc_now, true );
			if ( ! $cleared ) {
				throw BookingCommitException::internal_error();
			}
		}

		$commit_token      = Crypto::generate_token( Crypto::DEFAULT_TOKEN_BYTES );
		$commit_token_hash = Crypto::hash_token( $commit_token );

		$started = $this->slots->start_commit_lease(
			$locked_slot,
			$commit_token_hash,
			NonSecretConfig::COMMIT_LEASE_SECONDS
		);

		if ( ! $started ) {
			throw BookingCommitException::slot_unavailable();
		}

		$persisted_slot = $this->slots->find_by_id( $slot_id_binary );
		if (
			null === $persisted_slot
			|| SlotState::BOOKING_IN_PROGRESS !== $persisted_slot->state()
			|| null === $persisted_slot->commit_started_at()
			|| null === $persisted_slot->commit_expires_at()
		) {
			throw BookingCommitException::internal_error();
		}

		return new BookingCommitLease(
			$persisted_slot->slot_id_binary(),
			$persisted_slot->doctor_id(),
			Uuid::from_binary( $service_id_binary ),
			$persisted_slot->local_date(),
			$persisted_slot->local_start_time(),
			$site_timezone,
			$persisted_slot->starts_at_utc(),
			$persisted_slot->ends_at_utc(),
			$commit_token,
			$persisted_slot->commit_started_at(),
			$persisted_slot->commit_expires_at()
		);
	}

	/**
	 * Performs fast configuration/readiness checks prior to opening a transaction.
	 *
	 * @return void
	 * @throws BookingCommitException When readiness, maintenance mode, timezone mirror, or global settings block booking.
	 */
	private function assert_gates_healthy_before_transaction(): void {
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw BookingCommitException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw BookingCommitException::maintenance_mode();
		}

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw BookingCommitException::scheduling_uninitialized();
		}

		try {
			$this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
		} catch ( TimeException $exception ) {
			throw BookingCommitException::booking_unavailable();
		}
	}

	/**
	 * Validates all readiness, timezone, catalog eligibility, grid/horizon, and slot invariants under slot locks.
	 *
	 * @param DoctorSlotRecord|null $locked_slot                  Locked target slot or null.
	 * @param string                $doctor_id_binary             16-byte binary doctor UUID.
	 * @param string                $service_id_binary            16-byte binary service UUID.
	 * @param DateTimeImmutable     $utc_now                      Captured transaction DB UTC instant.
	 * @param int|null              $expected_scheduling_revision Optional scheduling revision guard.
	 * @return string Validated site IANA timezone name.
	 * @throws BookingCommitException When any prerequisite or slot invariant fails.
	 */
	private function validate_locked_prerequisites(
		?DoctorSlotRecord $locked_slot,
		string $doctor_id_binary,
		string $service_id_binary,
		DateTimeImmutable $utc_now,
		?int $expected_scheduling_revision
	): string {
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw BookingCommitException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw BookingCommitException::maintenance_mode();
		}

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw BookingCommitException::scheduling_uninitialized();
		}

		try {
			$wp_tz = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
		} catch ( TimeException $exception ) {
			unset( $exception );
			throw BookingCommitException::booking_unavailable();
		}

		if ( null !== $expected_scheduling_revision && $settings->revision() !== $expected_scheduling_revision ) {
			throw BookingCommitException::slot_unavailable();
		}

		$doctor = $this->doctors->find_by_id( $doctor_id_binary );
		$rev    = $this->doctors->find_calendar_revision( $doctor_id_binary );
		if ( null === $doctor || ! $doctor->is_active() || null === $rev ) {
			throw BookingCommitException::slot_unavailable();
		}

		if ( ! $this->assignments->is_pair_eligible_for_public_booking( $service_id_binary, $doctor_id_binary ) ) {
			throw BookingCommitException::slot_unavailable();
		}

		if ( null === $locked_slot || $locked_slot->doctor_id_binary() !== $doctor_id_binary ) {
			throw BookingCommitException::slot_unavailable();
		}

		if ( ! $locked_slot->is_selectable_without_hold( $utc_now ) ) {
			throw BookingCommitException::slot_unavailable();
		}

		try {
			$horizon   = LocalHorizon::from_utc_now( $utc_now, $wp_tz );
			$candidate = SlotGridGenerator::validate_slot_position(
				$settings->grid(),
				$horizon,
				$locked_slot->local_date(),
				substr( $locked_slot->local_start_time(), 0, 5 ),
				$wp_tz
			);
		} catch ( GridValidationException | DstTransitionException $exception ) {
			unset( $exception );
			throw BookingCommitException::slot_unavailable();
		}

		if (
			InstantCodec::format_db_utc( $locked_slot->starts_at_utc() ) !== $candidate->db_starts_at_utc()
			|| InstantCodec::format_db_utc( $locked_slot->ends_at_utc() ) !== $candidate->db_ends_at_utc()
		) {
			throw BookingCommitException::slot_unavailable();
		}

		return $wp_tz->getName();
	}

	/**
	 * Parses a canonical UUID string into 16-byte binary form.
	 *
	 * @param string $uuid  Raw UUID string.
	 * @param string $label Entity label ('slot', 'doctor', or 'service').
	 * @return string 16-byte binary UUID.
	 * @throws BookingCommitException When UUID syntax is invalid.
	 */
	private function parse_uuid_or_throw( string $uuid, string $label ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			if ( 'slot' === $label ) {
				throw BookingCommitException::validation_error( 'Invalid slot identifier.' );
			}
			if ( 'doctor' === $label ) {
				throw BookingCommitException::validation_error( 'Invalid doctor identifier.' );
			}

			throw BookingCommitException::validation_error( 'Invalid service identifier.' );
		}
	}

	/**
	 * Captures authoritative database UTC instant inside the locked transaction.
	 *
	 * @param DatabaseConnectionInterface $connection Active transaction connection.
	 * @return DateTimeImmutable
	 * @throws BookingCommitException When database UTC clock cannot be read.
	 */
	private function capture_utc_now( DatabaseConnectionInterface $connection ): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw BookingCommitException::internal_error();
			}

			return $provided->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		$raw = $connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw BookingCommitException::internal_error();
		}

		try {
			return InstantCodec::parse_db_utc( trim( $raw ) );
		} catch ( TimeException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as exception cause; user-facing message is static.
			throw BookingCommitException::internal_error( $exception );
		}
	}
}
