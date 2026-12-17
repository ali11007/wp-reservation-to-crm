<?php
/**
 * Bounded, idempotent cleanup and commit-lease recovery service (HOLD recovery / DB cleanup / TZ §5 / IMP-025).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Throwable;

/**
 * Executes lock-safe, bounded, idempotent batches for expired holds, orphan contexts, expired drafts,
 * past slots, past tombstones, and expired booking_in_progress commit leases (recovering strictly to needs_review_locked).
 */
final class BookingCleanupAndRecoveryService {

	/**
	 * Default bounded batch size per DB cleanup contract.
	 *
	 * @var int
	 */
	public const DEFAULT_BATCH_LIMIT = MaintenanceJobRegistry::DEFAULT_BATCH_LIMIT;

	/**
	 * Default maximum bounded recovery iterations during plugin reactivation.
	 *
	 * @var int
	 */
	public const DEFAULT_REACTIVATION_MAX_PASSES = 10;

	/**
	 * Queryable connection for candidate selection and DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Explicit UTC transaction runner with single deadlock retry.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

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
	 * Hold context repository.
	 *
	 * @var HoldContextRepository
	 */
	private HoldContextRepository $contexts;

	/**
	 * Private calendar draft repository.
	 *
	 * @var CalendarDraftRepository
	 */
	private CalendarDraftRepository $drafts;

	/**
	 * Booked tombstone repository.
	 *
	 * @var BookedTombstoneRepository
	 */
	private BookedTombstoneRepository $tombstones;

	/**
	 * Global scheduling settings repository for non-blocking timezone-gate diagnostics.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Authoritative WordPress IANA timezone mirror guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional redacted incident logger for commit-recovery alerts and timezone-gate diagnostics.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * UTC session guard ensuring @@session.time_zone='+00:00'.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Optional deterministic UTC now provider for unit testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Optional test barrier hook invoked immediately before acquiring row locks inside a batch transaction.
	 *
	 * @var callable|null
	 */
	private $before_slot_lock_hook;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection            Active queryable connection.
	 * @param TransactionRunner                    $transactions          Explicit UTC transaction runner.
	 * @param DoctorSlotRepository                 $slots                 Doctor slot repository.
	 * @param SlotHoldRepository                   $holds                 Slot hold repository.
	 * @param HoldContextRepository                $contexts              Hold context repository.
	 * @param CalendarDraftRepository              $drafts                Calendar draft repository.
	 * @param BookedTombstoneRepository            $tombstones            Booked tombstone repository.
	 * @param SchedulingSettingsRepository         $settings              Scheduling settings repository.
	 * @param TimezoneAuthority                    $timezone_authority    WordPress timezone authority.
	 * @param IncidentLogger|null                  $incident_logger       Optional redacted incident logger.
	 * @param UtcSessionGuard|null                 $utc_guard             Optional UTC session guard override.
	 * @param callable|null                        $utc_now_provider      Optional UTC DateTimeImmutable provider.
	 * @param callable|null                        $before_slot_lock_hook Optional concurrency-barrier test hook.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		TransactionRunner $transactions,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		HoldContextRepository $contexts,
		CalendarDraftRepository $drafts,
		BookedTombstoneRepository $tombstones,
		SchedulingSettingsRepository $settings,
		TimezoneAuthority $timezone_authority,
		?IncidentLogger $incident_logger = null,
		?UtcSessionGuard $utc_guard = null,
		?callable $utc_now_provider = null,
		?callable $before_slot_lock_hook = null
	) {
		$this->connection            = $connection;
		$this->transactions          = $transactions;
		$this->slots                 = $slots;
		$this->holds                 = $holds;
		$this->contexts              = $contexts;
		$this->drafts                = $drafts;
		$this->tombstones            = $tombstones;
		$this->settings              = $settings;
		$this->timezone_authority    = $timezone_authority;
		$this->incident_logger       = $incident_logger;
		$this->utc_guard             = $utc_guard ?? new UtcSessionGuard();
		$this->utc_now_provider      = $utc_now_provider;
		$this->before_slot_lock_hook = $before_slot_lock_hook;
	}

	/**
	 * Recovers up to batch_limit expired `booking_in_progress` commit leases to `needs_review_locked` (never `available`).
	 *
	 * Raises a redacted internal incident alert for each newly locked slot after transaction commit.
	 * Idempotent on repeated runs: already-locked or finalized slots are untouched.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return CommitRecoveryResult
	 * @throws SlotStateException When batch_limit < 1 or UTC clock cannot be read.
	 */
	public function recover_expired_commit_leases( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): CommitRecoveryResult {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		return $this->execute_recover_expired_commit_leases( $batch_limit );
	}

	/**
	 * Internal commit-lease recovery implementation assuming caller already established UTC session.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return CommitRecoveryResult
	 */
	private function execute_recover_expired_commit_leases( int $batch_limit ): CommitRecoveryResult {
		$tz_diag       = $this->evaluate_and_log_timezone_diagnostic( false );
		$site_timezone = $tz_diag['site_timezone'];

		/**
		 * Recovered slot records populated inside the committed transaction.
		 *
		 * @var DoctorSlotRecord[] $recovered_slots
		 */
		$recovered_slots = [];
		$inspected_count = 0;
		$executed_at_utc = null;

		$this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $batch_limit, &$recovered_slots, &$inspected_count, &$executed_at_utc ): void {
				unset( $conn );
				$recovered_slots = [];
				$inspected_count = 0;

				$this->invoke_before_slot_lock_hook( 'recover_expired_commit_leases' );

				$utc_override = $this->utc_override_or_null();
				$locked_slots = $this->slots->lock_expired_commit_leases( $batch_limit, $utc_override );
				$utc_now      = $this->capture_utc_now();

				$executed_at_utc = $utc_now;
				$inspected_count = count( $locked_slots );

				foreach ( $locked_slots as $locked_slot ) {
					$commit_expires = $locked_slot->commit_expires_at();
					if (
						SlotState::BOOKING_IN_PROGRESS !== $locked_slot->state()
						|| null === $commit_expires
						|| $commit_expires > $utc_now
					) {
						continue;
					}

					if ( $this->slots->recover_expired_commit_to_needs_review( $locked_slot, $utc_override ) ) {
						$recovered_slots[] = $locked_slot;
					}
				}
			}
		);

		$recovered_ids = [];
		foreach ( $recovered_slots as $slot ) {
			$recovered_ids[] = $slot->slot_id();
			$this->record_commit_recovery_alert( $slot, $site_timezone );
		}

		$resolved_at = $executed_at_utc instanceof DateTimeImmutable
			? $executed_at_utc
			: $this->capture_utc_now_outside_transaction();

		return new CommitRecoveryResult(
			$recovered_ids,
			$batch_limit,
			$inspected_count >= $batch_limit,
			$resolved_at
		);
	}

	/**
	 * Deletes up to batch_limit expired holds (expires_at <= UTC now) locking DoctorSlot -> SlotHold ascending.
	 *
	 * Never locks mc_hold_contexts, never deletes unexpired holds, and rechecks expiry under row lock (TEST H4 / H5).
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of expired holds deleted.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function cleanup_expired_holds_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): int {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		return $this->execute_cleanup_expired_holds_batch( $batch_limit );
	}

	/**
	 * Internal expired-holds cleanup implementation assuming caller already established UTC session.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of expired holds deleted.
	 */
	private function execute_cleanup_expired_holds_batch( int $batch_limit ): int {
		$utc_override  = $this->utc_override_or_null();
		$candidate_ids = $this->holds->find_expired_hold_slot_ids( $batch_limit, $utc_override );
		if ( [] === $candidate_ids ) {
			return 0;
		}

		$sorted_ids = Uuid::sort_binary( $candidate_ids );

		return (int) $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $sorted_ids ): int {
				unset( $conn );

				$this->invoke_before_slot_lock_hook( 'cleanup_expired_holds' );

				// Lock DoctorSlots ascending first, then SlotHolds ascending; never lock HoldContexts.
				$this->slots->lock_slots_by_ids( $sorted_ids );
				$locked_holds = $this->holds->lock_holds_by_slot_ids( $sorted_ids );
				$utc_now      = $this->capture_utc_now();

				$deleted = 0;
				foreach ( $locked_holds as $locked_hold ) {
					if ( $locked_hold->expires_at() > $utc_now ) {
						continue;
					}

					if ( $this->holds->delete_expired_hold_under_slot_lock( $locked_hold, $utc_now ) ) {
						++$deleted;
					}
				}

				return $deleted;
			}
		);
	}

	/**
	 * Deletes up to batch_limit orphan mc_hold_contexts rows only when NOT EXISTS a matching mc_slot_holds row.
	 *
	 * Locks HoldContexts ascending before verifying SlotHolds (preserving HoldContext -> SlotHold order).
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of orphan contexts deleted.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function cleanup_orphan_contexts_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): int {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		return $this->execute_cleanup_orphan_contexts_batch( $batch_limit );
	}

	/**
	 * Internal orphan-contexts cleanup implementation assuming caller already established UTC session.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of orphan contexts deleted.
	 */
	private function execute_cleanup_orphan_contexts_batch( int $batch_limit ): int {
		$candidate_hashes = $this->contexts->find_orphan_context_hashes( $batch_limit );
		if ( [] === $candidate_hashes ) {
			return 0;
		}

		return (int) $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $candidate_hashes ): int {
				unset( $conn );

				$locked_contexts = $this->contexts->lock_contexts_by_hashes( $candidate_hashes );
				if ( [] === $locked_contexts ) {
					return 0;
				}

				$locked_hashes = array_keys( $locked_contexts );
				$held_hashes   = $this->holds->find_context_hashes_with_holds( $locked_hashes, true );

				$orphan_hashes = [];
				foreach ( $locked_hashes as $context_hash ) {
					if ( ! isset( $held_hashes[ $context_hash ] ) ) {
						$orphan_hashes[] = $context_hash;
					}
				}

				if ( [] === $orphan_hashes ) {
					return 0;
				}

				return $this->contexts->delete_orphan_contexts_by_hashes( $orphan_hashes );
			}
		);
	}

	/**
	 * Deletes up to batch_limit expired private calendar drafts strictly where expires_at <= UTC now (TEST D5).
	 *
	 * Never touches mc_doctor_slots or unexpired drafts.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of expired drafts deleted.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function cleanup_expired_drafts_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): int {
		$this->assert_batch_limit( $batch_limit );

		return (int) $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $batch_limit ): int {
				unset( $conn );

				return $this->drafts->delete_expired_batch( $batch_limit, $this->utc_override_or_null() );
			}
		);
	}

	/**
	 * Deletes up to batch_limit past slots strictly where ends_at_utc <= UTC now (TZ §5 / TZ-26).
	 *
	 * Never infers pastness from local_date, never deletes future terminal/unavailable slots,
	 * never deletes a slot with an unexpired hold, and never deletes an active booking_in_progress lease.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of past slots deleted.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function cleanup_past_slots_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): int {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		return $this->execute_cleanup_past_slots_batch( $batch_limit );
	}

	/**
	 * Internal past-slots cleanup implementation assuming caller already established UTC session.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of past slots deleted.
	 */
	private function execute_cleanup_past_slots_batch( int $batch_limit ): int {
		$utc_override  = $this->utc_override_or_null();
		$candidate_ids = $this->slots->find_past_slot_ids( $batch_limit, $utc_override );
		if ( [] === $candidate_ids ) {
			return 0;
		}

		$sorted_ids = Uuid::sort_binary( $candidate_ids );

		return (int) $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $sorted_ids ): int {
				unset( $conn );

				$this->invoke_before_slot_lock_hook( 'cleanup_past_slots' );

				// Lock DoctorSlots ascending first, then SlotHolds ascending; never lock HoldContexts.
				$locked_slots = $this->slots->lock_slots_by_ids( $sorted_ids );
				$locked_holds = $this->holds->lock_holds_by_slot_ids( $sorted_ids );
				$utc_now      = $this->capture_utc_now();
				$utc_override = $this->utc_override_or_null();

				$deleted = 0;
				foreach ( $locked_slots as $slot_id_binary => $locked_slot ) {
					if ( $locked_slot->ends_at_utc() > $utc_now ) {
						continue;
					}

					if ( SlotState::BOOKING_IN_PROGRESS === $locked_slot->state() ) {
						continue;
					}

					if ( isset( $locked_holds[ $slot_id_binary ] ) ) {
						$locked_hold = $locked_holds[ $slot_id_binary ];
						if ( $locked_hold->expires_at() > $utc_now ) {
							continue;
						}

						$this->holds->delete_expired_hold_under_slot_lock( $locked_hold, $utc_now );
					}

					if ( $this->slots->delete_past_slot_under_lock( $locked_slot, $utc_override ) ) {
						++$deleted;
					}
				}

				return $deleted;
			}
		);
	}

	/**
	 * Deletes up to batch_limit past terminal tombstones strictly where ends_at_utc <= UTC now (TZ §5 / TZ-26).
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of past tombstones deleted.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function cleanup_past_tombstones_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): int {
		$this->assert_batch_limit( $batch_limit );

		return (int) $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $batch_limit ): int {
				unset( $conn );

				return $this->tombstones->delete_past_tombstones_batch( $batch_limit, $this->utc_override_or_null() );
			}
		);
	}

	/**
	 * Executes one bounded cleanup pass across expired holds, orphan contexts, expired drafts, past slots, and past tombstones.
	 *
	 * @param int $batch_limit Bounded batch size per category (>= 1).
	 * @return CleanupBatchResult
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function run_cleanup_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): CleanupBatchResult {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		return $this->execute_run_cleanup_batch( $batch_limit );
	}

	/**
	 * Internal bounded cleanup pass assuming caller already established UTC session.
	 *
	 * @param int $batch_limit Bounded batch size per category (>= 1).
	 * @return CleanupBatchResult
	 */
	private function execute_run_cleanup_batch( int $batch_limit ): CleanupBatchResult {
		$tz_diag = $this->evaluate_and_log_timezone_diagnostic( true );

		$expired_holds   = $this->execute_cleanup_expired_holds_batch( $batch_limit );
		$orphan_contexts = $this->execute_cleanup_orphan_contexts_batch( $batch_limit );
		$expired_drafts  = $this->cleanup_expired_drafts_batch( $batch_limit );
		$past_slots      = $this->execute_cleanup_past_slots_batch( $batch_limit );
		$past_tombstones = $this->cleanup_past_tombstones_batch( $batch_limit );

		$has_more = $expired_holds >= $batch_limit
			|| $orphan_contexts >= $batch_limit
			|| $expired_drafts >= $batch_limit
			|| $past_slots >= $batch_limit
			|| $past_tombstones >= $batch_limit;

		return new CleanupBatchResult(
			$expired_holds,
			$orphan_contexts,
			$expired_drafts,
			$past_slots,
			$past_tombstones,
			$batch_limit,
			$has_more,
			$this->capture_utc_now_outside_transaction(),
			$tz_diag['healthy'],
			$tz_diag['code']
		);
	}

	/**
	 * Runs expired commit-lease recovery first, followed by one bounded cleanup pass across all tables.
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return array{recovery:CommitRecoveryResult,cleanup:CleanupBatchResult}
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function run_recovery_and_cleanup_batch( int $batch_limit = self::DEFAULT_BATCH_LIMIT ): array {
		$this->assert_batch_limit( $batch_limit );
		$this->utc_guard->ensure_utc_session( $this->connection );

		$recovery = $this->execute_recover_expired_commit_leases( $batch_limit );
		$cleanup  = $this->execute_run_cleanup_batch( $batch_limit );

		return [
			'recovery' => $recovery,
			'cleanup'  => $cleanup,
		];
	}

	/**
	 * Invoked on plugin reactivation before publishing availability: drains bounded commit recovery passes
	 * (up to $max_passes) and runs bounded expiry/past cleanup.
	 *
	 * @param int $batch_limit Bounded batch size per pass (>= 1).
	 * @param int $max_passes  Maximum recovery iterations (>= 1).
	 * @return array{
	 *     recovery_passes:int,
	 *     total_recovered:int,
	 *     recovered_slot_ids:string[],
	 *     cleanup:CleanupBatchResult
	 * }
	 * @throws SlotStateException When batch_limit < 1 or max_passes < 1.
	 */
	public function run_reactivation_recovery(
		int $batch_limit = self::DEFAULT_BATCH_LIMIT,
		int $max_passes = self::DEFAULT_REACTIVATION_MAX_PASSES
	): array {
		$this->assert_batch_limit( $batch_limit );
		if ( $max_passes < 1 ) {
			throw new SlotStateException( 'Reactivation recovery max passes must be at least 1.' );
		}

		$this->utc_guard->ensure_utc_session( $this->connection );

		$recovered_slot_ids = [];
		$passes             = 0;

		for ( $pass = 0; $pass < $max_passes; $pass++ ) {
			++$passes;
			$result = $this->execute_recover_expired_commit_leases( $batch_limit );
			foreach ( $result->recovered_slot_ids() as $slot_id ) {
				$recovered_slot_ids[] = $slot_id;
			}

			if ( ! $result->has_more() ) {
				break;
			}
		}

		$cleanup = $this->execute_run_cleanup_batch( $batch_limit );

		return [
			'recovery_passes'    => $passes,
			'total_recovered'    => count( $recovered_slot_ids ),
			'recovered_slot_ids' => $recovered_slot_ids,
			'cleanup'            => $cleanup,
		];
	}

	/**
	 * Validates bounded batch size >= 1.
	 *
	 * @param int $batch_limit Batch limit.
	 * @return void
	 * @throws SlotStateException When batch_limit < 1.
	 */
	private function assert_batch_limit( int $batch_limit ): void {
		if ( $batch_limit < 1 ) {
			throw new SlotStateException( 'Cleanup and recovery batch limit must be at least 1.' );
		}
	}

	/**
	 * Evaluates WordPress/mirror timezone gate state without blocking UTC-only recovery/cleanup;
	 * logs a safe, redacted diagnostic warning only when scheduling is initialized and unhealthy.
	 *
	 * @param bool $log_on_mismatch Whether to log a diagnostic warning if initialized mirror mismatches.
	 * @return array{healthy:bool,code:string,site_timezone:?string}
	 */
	private function evaluate_and_log_timezone_diagnostic( bool $log_on_mismatch ): array {
		try {
			$this->utc_guard->verify_utc_session( $this->connection );
			$settings = $this->settings->get();
		} catch ( Throwable $exception ) {
			unset( $exception );

			return [
				'healthy'       => true,
				'code'          => 'ok',
				'site_timezone' => null,
			];
		}

		if ( null === $settings ) {
			return [
				'healthy'       => true,
				'code'          => 'scheduling_uninitialized',
				'site_timezone' => null,
			];
		}

		$gate = $this->timezone_authority->evaluate_gate( $settings->site_timezone() );

		if ( ! $gate->is_healthy() && $log_on_mismatch && null !== $this->incident_logger ) {
			try {
				$this->incident_logger->log(
					'timezone_gate_diagnostic',
					$gate->status_code(),
					'WordPress timezone configuration gate unhealthy during maintenance cleanup; UTC-only cleanup continues.',
					[
						'reason'          => $gate->reason(),
						'wp_timezone'     => $gate->wp_timezone(),
						'mirror_timezone' => $gate->mirror_timezone(),
					],
					IncidentEntry::SEVERITY_WARNING,
					null,
					$gate->is_healthy() ? $gate->wp_timezone() : null
				);
			} catch ( Throwable $log_exception ) {
				unset( $log_exception );
			}
		}

		return [
			'healthy'       => $gate->is_healthy(),
			'code'          => $gate->status_code(),
			'site_timezone' => $gate->is_healthy() ? $gate->wp_timezone() : null,
		];
	}

	/**
	 * Records a redacted internal alert after a commit lease expires into needs_review_locked.
	 *
	 * @param DoctorSlotRecord $slot          Recovered slot record.
	 * @param string|null      $site_timezone Validated WordPress IANA timezone if healthy.
	 * @return void
	 */
	private function record_commit_recovery_alert( DoctorSlotRecord $slot, ?string $site_timezone ): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log(
				'commit_lease_recovery',
				'commit_lease_expired_needs_review',
				'Expired booking_in_progress commit lease transitioned to needs_review_locked.',
				[
					'slot_id'       => $slot->slot_id(),
					'doctor_id'     => $slot->doctor_id(),
					'starts_at_utc' => InstantCodec::format_api_utc( $slot->starts_at_utc() ),
					'ends_at_utc'   => InstantCodec::format_api_utc( $slot->ends_at_utc() ),
				],
				IncidentEntry::SEVERITY_CRITICAL,
				null,
				$site_timezone
			);
		} catch ( Throwable $exception ) {
			unset( $exception );
		}
	}

	/**
	 * Invokes optional concurrency-barrier hook if configured.
	 *
	 * @param string $operation Operation identifier passed to hook.
	 * @return void
	 */
	private function invoke_before_slot_lock_hook( string $operation ): void {
		if ( is_callable( $this->before_slot_lock_hook ) ) {
			call_user_func( $this->before_slot_lock_hook, $operation );
		}
	}

	/**
	 * Returns deterministic UTC override if injected, or null so repositories use SQL UTC_TIMESTAMP(6).
	 *
	 * @return DateTimeImmutable|null
	 * @throws SlotStateException When injected provider does not return DateTimeImmutable.
	 */
	private function utc_override_or_null(): ?DateTimeImmutable {
		if ( ! is_callable( $this->utc_now_provider ) ) {
			return null;
		}

		$provided = call_user_func( $this->utc_now_provider );
		if ( ! $provided instanceof DateTimeImmutable ) {
			throw new SlotStateException( 'Injected UTC now provider must return a DateTimeImmutable.' );
		}

		return $provided;
	}

	/**
	 * Captures authoritative database UTC_TIMESTAMP(6) inside an active transaction.
	 *
	 * @return DateTimeImmutable
	 * @throws SlotStateException When UTC clock cannot be read or parsed.
	 */
	private function capture_utc_now(): DateTimeImmutable {
		$override = $this->utc_override_or_null();
		if ( null !== $override ) {
			return $override;
		}

		$raw = $this->connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw new SlotStateException( 'Failed to read database UTC_TIMESTAMP(6).' );
		}

		try {
			return InstantCodec::parse_db_utc( trim( $raw ) );
		} catch ( TimeException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( 'Database UTC_TIMESTAMP(6) format is invalid.', 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Captures UTC instant outside a transaction after verifying UTC session.
	 *
	 * @return DateTimeImmutable
	 */
	private function capture_utc_now_outside_transaction(): DateTimeImmutable {
		$override = $this->utc_override_or_null();
		if ( null !== $override ) {
			return $override;
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		return $this->capture_utc_now();
	}
}
