<?php
/**
 * Unit tests for AdministrativeSlotInvalidator, SlotHoldRepository, and revision coordinators (HOLD H7 / IMP-019).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorRevisionIncrementCoordinator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\InvalidationResult;
use MahanClinic\Booking\Booking\Slots\RevisionUpdateCoordinatorInterface;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies HOLD H7 invalidation, stale context-pointer tolerance, ascending lock order, terminal-slot safety, and atomic revision callbacks.
 */
final class AdministrativeSlotInvalidatorTest extends TestCase {

	/**
	 * HOLD H7: disabling a held slot deletes its exact hold and disables the slot without locking or mutating mc_hold_contexts.
	 */
	public function test_hold_h7_disable_deletes_hold_without_locking_or_modifying_hold_contexts(): void {
		$conn        = $this->create_invalidation_db_fake();
		$config      = new NonSecretConfig( null, null, 'wp_' );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$doctors     = new DoctorRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		$doctor_id = Uuid::generate_v4_binary();
		$conn->seed_doctor_revision( $doctor_id, 7, 3 );
		$slot         = $this->seed_available_slot( $slots, $doctor_id, '2030-05-01', '09:00:00', '2030-05-01 05:30:00.000000', '2030-05-01 06:00:00.000000' );
		$context_hash = Crypto::hash_token( 'visitor-context-a' );
		$token_hash   = Crypto::hash_token( 'opaque-hold-token-a1' );
		$conn->seed_hold( $slot->slot_id_binary(), $context_hash, $token_hash, '2030-05-01 05:00:00.000000', '2030-05-01 05:10:00.000000' );

		$result = $invalidator->invalidate(
			InvalidationPlan::disable_slots( [ $slot->slot_id_binary() ], [ $doctor_id ] ),
			new DoctorRevisionIncrementCoordinator( $doctors, 42 )
		);

		$this->assertTrue( $result->has_mutations() );
		$this->assertSame( 1, $result->holds_deleted_count() );
		$this->assertSame( [ $slot->slot_id_binary() ], $result->deleted_hold_slot_ids() );
		$this->assertSame( [ $slot->slot_id_binary() ], $result->disabled_slot_ids() );
		$this->assertSame( [], $result->unconfigured_slot_ids() );
		$this->assertSame( [], $result->preserved_terminal_slot_ids() );
		$this->assertSame( [ $doctor_id ], $result->affected_doctor_ids() );

		// Exact hold removed and slot is durably unavailable (enabled = 0).
		$this->assertSame( [], $conn->holds );
		$updated_slot = $slots->find_by_id( $slot->slot_id_binary() );
		$this->assertInstanceOf( DoctorSlotRecord::class, $updated_slot );
		$this->assertSame( SlotState::UNAVAILABLE, $updated_slot->state() );
		$this->assertFalse( $updated_slot->enabled() );

		// Stale context pointer remains harmlessly untouched; zero SQL statements referenced mc_hold_contexts.
		$this->assertSame( $slot->slot_id_binary(), $conn->hold_contexts[ $context_hash ]['current_slot_id'] );
		$this->assertFalse( $conn->touched_hold_contexts );

		// Calendar revision incremented once inside transaction.
		$this->assertSame( 8, $conn->revisions[ $doctor_id ]['revision'] );
		$this->assertSame( 42, $conn->revisions[ $doctor_id ]['updated_by_user_id'] );
	}

	/**
	 * Verifies ascending doctor-revision -> ascending slot -> ascending hold lock order even with unsorted caller input.
	 */
	public function test_lock_order_enforces_revisions_then_ascending_slots_then_ascending_holds(): void {
		$conn        = $this->create_invalidation_db_fake();
		$config      = new NonSecretConfig( null, null, 'wp_' );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$doctors     = new DoctorRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		$doc_ids = Uuid::sort_binary( [ Uuid::generate_v4_binary(), Uuid::generate_v4_binary() ] );
		$conn->seed_doctor_revision( $doc_ids[0], 1, 1 );
		$conn->seed_doctor_revision( $doc_ids[1], 1, 1 );

		$s1 = $this->seed_available_slot( $slots, $doc_ids[0], '2030-05-02', '09:00:00', '2030-05-02 05:30:00.000000', '2030-05-02 06:00:00.000000' );
		$s2 = $this->seed_available_slot( $slots, $doc_ids[0], '2030-05-02', '09:30:00', '2030-05-02 06:00:00.000000', '2030-05-02 06:30:00.000000' );
		$s3 = $this->seed_available_slot( $slots, $doc_ids[1], '2030-05-02', '10:00:00', '2030-05-02 06:30:00.000000', '2030-05-02 07:00:00.000000' );

		$sorted_slots = Uuid::sort_binary( [ $s1->slot_id_binary(), $s2->slot_id_binary(), $s3->slot_id_binary() ] );

		$conn->seed_hold(
			$sorted_slots[0],
			Crypto::hash_token( 'ctx-1' ),
			Crypto::hash_token( 'tok-1' ),
			'2030-05-02 05:00:00.000000',
			'2030-05-02 05:10:00.000000'
		);
		$conn->seed_hold(
			$sorted_slots[2],
			Crypto::hash_token( 'ctx-2' ),
			Crypto::hash_token( 'tok-2' ),
			'2030-05-02 05:00:00.000000',
			'2030-05-02 05:10:00.000000'
		);

		$conn->lock_log = [];

		// Intentionally pass slot IDs and doctor IDs in reverse descending order with duplicates.
		$result = $invalidator->invalidate(
			InvalidationPlan::unconfigure_slots(
				[ $sorted_slots[2], $sorted_slots[0], $sorted_slots[1], $sorted_slots[0] ],
				[ $doc_ids[1], $doc_ids[0], $doc_ids[1] ]
			)
		);

		$this->assertCount( 2, $result->deleted_hold_slot_ids() );
		$this->assertSame( $sorted_slots, $result->unconfigured_slot_ids() );
		$this->assertFalse( $conn->touched_hold_contexts );

		$this->assertCount( 4, $conn->lock_log );
		$this->assertSame( 'rev:' . bin2hex( $doc_ids[0] ), $conn->lock_log[0] );
		$this->assertSame( 'rev:' . bin2hex( $doc_ids[1] ), $conn->lock_log[1] );
		$this->assertSame(
			'slots:' . implode( ',', array_map( 'bin2hex', $sorted_slots ) ),
			$conn->lock_log[2]
		);
		$this->assertSame(
			'holds:' . implode( ',', array_map( 'bin2hex', $sorted_slots ) ),
			$conn->lock_log[3]
		);
	}

	/**
	 * Verifies booked, needs_review_locked, and booking_in_progress future slots are never deleted or modified.
	 */
	public function test_unconfigure_and_disable_never_delete_or_alter_terminal_or_in_progress_slots(): void {
		$conn        = $this->create_invalidation_db_fake();
		$config      = new NonSecretConfig( null, null, 'wp_' );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$doctors     = new DoctorRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		$doctor_id = Uuid::generate_v4_binary();
		$conn->seed_doctor_revision( $doctor_id, 3, 1 );

		$s_avail       = $this->seed_available_slot( $slots, $doctor_id, '2030-05-03', '09:00:00', '2030-05-03 05:30:00.000000', '2030-05-03 06:00:00.000000' );
		$s_unavail     = $this->seed_available_slot( $slots, $doctor_id, '2030-05-03', '09:30:00', '2030-05-03 06:00:00.000000', '2030-05-03 06:30:00.000000', false );
		$s_booked      = $this->seed_available_slot( $slots, $doctor_id, '2030-05-03', '10:00:00', '2030-05-03 06:30:00.000000', '2030-05-03 07:00:00.000000' );
		$s_needs_rev   = $this->seed_available_slot( $slots, $doctor_id, '2030-05-03', '10:30:00', '2030-05-03 07:00:00.000000', '2030-05-03 07:30:00.000000' );
		$s_in_progress = $this->seed_available_slot( $slots, $doctor_id, '2030-05-03', '11:00:00', '2030-05-03 07:30:00.000000', '2030-05-03 08:00:00.000000' );

		$conn->slots[ $s_booked->slot_id_binary() ]['state']                  = SlotState::BOOKED;
		$conn->slots[ $s_needs_rev->slot_id_binary() ]['state']               = SlotState::NEEDS_REVIEW_LOCKED;
		$conn->slots[ $s_in_progress->slot_id_binary() ]['state']             = SlotState::BOOKING_IN_PROGRESS;
		$conn->slots[ $s_in_progress->slot_id_binary() ]['commit_token_hash'] = Crypto::hash_token( 'commit-tok-1' );
		$conn->slots[ $s_in_progress->slot_id_binary() ]['commit_started_at'] = '2030-05-03 05:30:00.000000';
		$conn->slots[ $s_in_progress->slot_id_binary() ]['commit_expires_at'] = '2030-05-03 05:32:00.000000';

		$conn->seed_hold(
			$s_avail->slot_id_binary(),
			Crypto::hash_token( 'ctx-a' ),
			Crypto::hash_token( 'tok-a' ),
			'2030-05-03 05:00:00.000000',
			'2030-05-03 05:10:00.000000'
		);

		$all_ids = [
			$s_avail->slot_id_binary(),
			$s_unavail->slot_id_binary(),
			$s_booked->slot_id_binary(),
			$s_needs_rev->slot_id_binary(),
			$s_in_progress->slot_id_binary(),
		];

		$result = $invalidator->invalidate(
			InvalidationPlan::unconfigure_slots( $all_ids, [ $doctor_id ] ),
			new DoctorRevisionIncrementCoordinator( $doctors )
		);

		$this->assertSame( [ $s_avail->slot_id_binary() ], $result->deleted_hold_slot_ids() );
		$this->assertSame(
			Uuid::sort_binary( [ $s_avail->slot_id_binary(), $s_unavail->slot_id_binary() ] ),
			$result->unconfigured_slot_ids()
		);
		$this->assertSame(
			Uuid::sort_binary(
				[
					$s_booked->slot_id_binary(),
					$s_needs_rev->slot_id_binary(),
					$s_in_progress->slot_id_binary(),
				]
			),
			$result->preserved_terminal_slot_ids()
		);

		// Confirm protected slots remained completely intact.
		$this->assertNull( $slots->find_by_id( $s_avail->slot_id_binary() ) );
		$this->assertNull( $slots->find_by_id( $s_unavail->slot_id_binary() ) );
		$this->assertSame( SlotState::BOOKED, $slots->find_by_id( $s_booked->slot_id_binary() )->state() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $slots->find_by_id( $s_needs_rev->slot_id_binary() )->state() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $slots->find_by_id( $s_in_progress->slot_id_binary() )->state() );
		$this->assertSame( 4, $conn->revisions[ $doctor_id ]['revision'] );
	}

	/**
	 * Verifies hold-only invalidation, outer-transaction embedding, no-op revision skipping, and full rollback on failure.
	 */
	public function test_revision_callback_outer_transaction_noop_and_atomic_rollback(): void {
		$conn        = $this->create_invalidation_db_fake();
		$config      = new NonSecretConfig( null, null, 'wp_' );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$doctors     = new DoctorRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		$doctor_id = Uuid::generate_v4_binary();
		$conn->seed_doctor_revision( $doctor_id, 10, 2 );

		$s_avail_held  = $this->seed_available_slot( $slots, $doctor_id, '2030-05-04', '09:00:00', '2030-05-04 05:30:00.000000', '2030-05-04 06:00:00.000000' );
		$s_already_off = $this->seed_available_slot( $slots, $doctor_id, '2030-05-04', '09:30:00', '2030-05-04 06:00:00.000000', '2030-05-04 06:30:00.000000', false );
		$conn->seed_hold(
			$s_avail_held->slot_id_binary(),
			Crypto::hash_token( 'ctx-z' ),
			Crypto::hash_token( 'tok-z' ),
			'2030-05-04 05:00:00.000000',
			'2030-05-04 05:10:00.000000'
		);

		// 1. No-op disable on already-disabled unheld slot must not increment calendar revision.
		$noop_result = $invalidator->invalidate(
			InvalidationPlan::disable_slots( [ $s_already_off->slot_id_binary() ], [ $doctor_id ] ),
			new DoctorRevisionIncrementCoordinator( $doctors, 99, true )
		);
		$this->assertFalse( $noop_result->has_mutations() );
		$this->assertSame( 10, $conn->revisions[ $doctor_id ]['revision'] );

		// 2. Rollback atomicity when revision coordinator throws inside invalidation transaction.
		$failing_coordinator = new class() implements RevisionUpdateCoordinatorInterface {
			/**
			 * Forces failure after hold/slot mutations inside transaction.
			 *
			 * @param InvalidationResult $result Invalidation outcome.
			 * @return void
			 * @throws RuntimeException Always thrown to verify rollback.
			 */
			public function coordinate_revisions( InvalidationResult $result ): void {
				unset( $result );
				throw new RuntimeException( 'Simulated revision failure.' );
			}
		};

		try {
			$invalidator->invalidate(
				InvalidationPlan::disable_slots( [ $s_avail_held->slot_id_binary() ], [ $doctor_id ] ),
				$failing_coordinator
			);
			$this->fail( 'Expected RuntimeException on coordinator failure.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Simulated revision failure.', $exception->getMessage() );
		}

		// Snapshot rolled back: hold, available state, and revision remain untouched.
		$this->assertArrayHasKey( $s_avail_held->slot_id_binary(), $conn->holds );
		$after_rollback = $slots->find_by_id( $s_avail_held->slot_id_binary() );
		$this->assertSame( SlotState::AVAILABLE, $after_rollback->state() );
		$this->assertTrue( $after_rollback->enabled() );
		$this->assertSame( 10, $conn->revisions[ $doctor_id ]['revision'] );

		// 3. Embedded pre-locked execution inside caller's outer TransactionRunner with hold-only action.
		$seen_in_tx = false;
		$outer_res  = $tx->run(
			function ( DatabaseConnectionInterface $conn_arg ) use (
				$conn,
				$doctors,
				$slots,
				$invalidator,
				$doctor_id,
				$s_avail_held,
				&$seen_in_tx
			): InvalidationResult {
				unset( $conn_arg );
				$doctors->lock_calendar_revision( $doctor_id );
				$locked = $slots->lock_future_doctor_slots( $doctor_id );

				$coordinator = new class( $conn, $doctors, $seen_in_tx ) implements RevisionUpdateCoordinatorInterface {
					/**
					 * Fake connection.
					 *
					 * @var object
					 */
					private object $conn;

					/**
					 * Doctor repository.
					 *
					 * @var DoctorRepository
					 */
					private DoctorRepository $doctors;

					/**
					 * Transaction visibility flag.
					 *
					 * @var bool
					 */
					private bool $seen_in_tx;

					/**
					 * Constructor.
					 *
					 * @param object           $conn       Fake connection.
					 * @param DoctorRepository $doctors    Doctor repo.
					 * @param bool             $seen_in_tx Flag reference.
					 */
					public function __construct( object $conn, DoctorRepository $doctors, bool &$seen_in_tx ) {
						$this->conn       = $conn;
						$this->doctors    = $doctors;
						$this->seen_in_tx = &$seen_in_tx;
					}

					/**
					 * Verifies active transaction and bumps revision.
					 *
					 * @param InvalidationResult $result Outcome.
					 * @return void
					 */
					public function coordinate_revisions( InvalidationResult $result ): void {
						$this->seen_in_tx = $this->conn->in_transaction;
						foreach ( $result->affected_doctor_ids() as $doc_id ) {
							$this->doctors->increment_calendar_revision( $doc_id, 77 );
						}
					}
				};

				return $invalidator->invalidate_prelocked_slots(
					$locked,
					InvalidationPlan::delete_holds_only( [ $s_avail_held->slot_id_binary() ] ),
					$coordinator
				);
			}
		);

		$this->assertTrue( $seen_in_tx );
		$this->assertSame( [ $s_avail_held->slot_id_binary() ], $outer_res->deleted_hold_slot_ids() );
		$this->assertSame( [], $outer_res->disabled_slot_ids() );
		$this->assertSame( [], $conn->holds );
		// Slot stayed available/enabled because action was hold-only.
		$this->assertSame( SlotState::AVAILABLE, $slots->find_by_id( $s_avail_held->slot_id_binary() )->state() );
		$this->assertSame( 11, $conn->revisions[ $doctor_id ]['revision'] );
		$this->assertSame( 77, $conn->revisions[ $doctor_id ]['updated_by_user_id'] );
	}

	/**
	 * Seeds a future DoctorSlot row directly through DoctorSlotRepository.
	 *
	 * @param DoctorSlotRepository $slots      Repository.
	 * @param string               $doctor_id  Binary doctor UUID.
	 * @param string               $local_date Gregorian date.
	 * @param string               $local_time Time HH:mm:ss.
	 * @param string               $starts_utc UTC start datetime.
	 * @param string               $ends_utc   UTC end datetime.
	 * @param bool                 $enabled    Enabled state.
	 * @return DoctorSlotRecord
	 */
	private function seed_available_slot(
		DoctorSlotRepository $slots,
		string $doctor_id,
		string $local_date,
		string $local_time,
		string $starts_utc,
		string $ends_utc,
		bool $enabled = true
	): DoctorSlotRecord {
		$slot_id = Uuid::generate_v4_binary();

		return $slots->create_configured_slot(
			$slot_id,
			$doctor_id,
			$local_date,
			$local_time,
			InstantCodec::parse_db_utc( $starts_utc ),
			InstantCodec::parse_db_utc( $ends_utc ),
			$enabled ? SlotState::AVAILABLE : SlotState::UNAVAILABLE,
			$enabled
		);
	}

	/**
	 * Builds a transactional in-memory fake tracking lock order, rollback snapshots, and zero hold-context contact.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_invalidation_db_fake(): QueryableDatabaseConnectionInterface {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored mc_doctor_slots rows keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Stored mc_slot_holds rows keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Stored mc_hold_contexts rows keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $hold_contexts = [];

			/**
			 * Stored mc_calendar_revisions rows keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Ordered FOR UPDATE lock trace.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Records whether any SQL statement referenced wp_mc_hold_contexts.
			 *
			 * @var bool
			 */
			public bool $touched_hold_contexts = false;

			/**
			 * Active transaction indicator.
			 *
			 * @var bool
			 */
			public bool $in_transaction = false;

			/**
			 * Rollback snapshot for slots, holds, and revisions.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Error suppression state.
			 *
			 * @var bool
			 */
			private bool $suppress = false;

			/**
			 * Monotonic timestamp counter.
			 *
			 * @var int
			 */
			private int $seq = 1;

			/**
			 * Seeds a doctor calendar revision row.
			 *
			 * @param string $doctor_id_binary    Binary doctor UUID.
			 * @param int    $revision            Initial calendar revision.
			 * @param int    $scheduling_revision Scheduling revision.
			 * @return void
			 */
			public function seed_doctor_revision( string $doctor_id_binary, int $revision, int $scheduling_revision ): void {
				$this->revisions[ $doctor_id_binary ] = [
					'doctor_id'           => $doctor_id_binary,
					'revision'            => $revision,
					'scheduling_revision' => $scheduling_revision,
					'updated_by_user_id'  => null,
				];
			}

			/**
			 * Seeds an active hold and its corresponding hold context pointer.
			 *
			 * @param string $slot_id_binary Binary slot UUID.
			 * @param string $context_hash   32-byte context hash.
			 * @param string $token_hash     32-byte hold token hash.
			 * @param string $issued_at      UTC issued timestamp.
			 * @param string $expires_at     UTC expiry timestamp.
			 * @return void
			 */
			public function seed_hold(
				string $slot_id_binary,
				string $context_hash,
				string $token_hash,
				string $issued_at,
				string $expires_at
			): void {
				$this->holds[ $slot_id_binary ]       = [
					'slot_id'         => $slot_id_binary,
					'context_hash'    => $context_hash,
					'hold_token_hash' => $token_hash,
					'issued_at'       => $issued_at,
					'expires_at'      => $expires_at,
				];
				$this->hold_contexts[ $context_hash ] = [
					'context_hash'    => $context_hash,
					'current_slot_id' => $slot_id_binary,
				];
			}

			/**
			 * Executes raw transaction control statements with full rollback support.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->in_transaction = true;
					$this->snapshot       = [
						'slots'     => $this->slots,
						'holds'     => $this->holds,
						'revisions' => $this->revisions,
					];
				} elseif ( 'COMMIT' === $sql ) {
					$this->in_transaction = false;
					$this->snapshot       = null;
				} elseif ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->slots     = $this->snapshot['slots'];
						$this->holds     = $this->snapshot['holds'];
						$this->revisions = $this->snapshot['revisions'];
					}
					$this->in_transaction = false;
					$this->snapshot       = null;
				}

				return true;
			}

			/**
			 * Executes scalar verification queries.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				return null;
			}

			/**
			 * Toggles error suppression.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				$previous       = $this->suppress;
				$this->suppress = $suppress;

				return $previous;
			}

			/**
			 * Executes parameterized write SQL.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctor_slots`' ) ) {
					$now                       = $this->next_timestamp();
					$this->slots[ $params[0] ] = [
						'slot_id'           => $params[0],
						'doctor_id'         => $params[1],
						'local_date'        => $params[2],
						'local_start_time'  => $params[3],
						'starts_at_utc'     => $params[4],
						'ends_at_utc'       => $params[5],
						'state'             => $params[6],
						'enabled'           => (int) $params[7],
						'commit_token_hash' => null,
						'commit_started_at' => null,
						'commit_expires_at' => null,
						'created_at'        => $now,
						'updated_at'        => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = ?' ) ) {
					$slot_id    = $params[2];
					$from_state = $params[3];
					if ( ! isset( $this->slots[ $slot_id ] ) || $this->slots[ $slot_id ]['state'] !== $from_state ) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']      = $params[0];
					$this->slots[ $slot_id ]['enabled']    = (int) $params[1];
					$this->slots[ $slot_id ]['updated_at'] = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `slot_id` = ? AND `state` IN (?, ?)' ) ) {
					$slot_id = $params[0];
					if ( ! isset( $this->slots[ $slot_id ] ) ) {
						return 0;
					}

					$state = $this->slots[ $slot_id ]['state'];
					if ( $state !== $params[1] && $state !== $params[2] ) {
						return 0;
					}

					unset( $this->slots[ $slot_id ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds` WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ?' ) ) {
					$slot_id = $params[0];
					if ( ! isset( $this->holds[ $slot_id ] ) ) {
						return 0;
					}

					$hold = $this->holds[ $slot_id ];
					if ( $hold['context_hash'] !== $params[1] || $hold['hold_token_hash'] !== $params[2] ) {
						return 0;
					}

					unset( $this->holds[ $slot_id ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1' ) ) {
					$doctor_id = $params[1];
					if ( ! isset( $this->revisions[ $doctor_id ] ) ) {
						return 0;
					}

					$this->revisions[ $doctor_id ]['revision']          += 1;
					$this->revisions[ $doctor_id ]['updated_by_user_id'] = $params[0];

					return 1;
				}

				return 0;
			}

			/**
			 * Executes parameterized SELECT queries and records FOR UPDATE lock sequence.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ? FOR UPDATE' ) ) {
					$doctor_id        = $params[0];
					$this->lock_log[] = 'rev:' . bin2hex( (string) $doctor_id );

					return isset( $this->revisions[ $doctor_id ] ) ? [ $this->revisions[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$id = $params[0];

					return isset( $this->slots[ $id ] ) ? [ $this->slots[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` IN (' ) ) {
					$this->lock_log[] = 'slots:' . implode( ',', array_map( 'bin2hex', $params ) );
					$rows             = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->slots[ $slot_id ] ) ) {
							$rows[] = $this->slots[ $slot_id ];
						}
					}

					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['slot_id'], (string) $right['slot_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
					$rows = [];
					foreach ( $this->slots as $row ) {
						if ( $row['doctor_id'] === $params[0] ) {
							$rows[] = $row;
						}
					}

					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['slot_id'], (string) $right['slot_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN (' ) ) {
					$this->lock_log[] = 'holds:' . implode( ',', array_map( 'bin2hex', $params ) );
					$rows             = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ $slot_id ] ) ) {
							$rows[] = $this->holds[ $slot_id ];
						}
					}

					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['slot_id'], (string) $right['slot_id'] )
					);

					return $rows;
				}

				return [];
			}

			/**
			 * Generates monotonic UTC timestamp string.
			 *
			 * @return string
			 */
			private function next_timestamp(): string {
				$micro      = $this->seq;
				$this->seq += 1;

				return sprintf( '2030-05-01 05:00:00.%06d', $micro );
			}
		};
	}
}
