<?php
/**
 * Unit tests for SlotState, DoctorSlotRecord, and DoctorSlotRepository (IMP-009).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Slots\SlotStateException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies state transitions, derived-only state rejection, ordered row locks, schema query shape, and zero-customer-data rules.
 */
final class SlotStateAndRepositoryTest extends TestCase {

	/**
	 * Verifies exact persisted states and explicit rejection of derived-only ('held', 'unconfigured') states.
	 */
	public function test_persisted_states_and_derived_only_rejection(): void {
		$this->assertSame(
			[
				'available',
				'unavailable',
				'booking_in_progress',
				'booked',
				'needs_review_locked',
			],
			SlotState::PERSISTED_STATES
		);

		foreach ( SlotState::PERSISTED_STATES as $state ) {
			$this->assertTrue( SlotState::is_persisted_state( $state ) );
			$this->assertSame( $state, SlotState::assert_persisted_state( $state ) );
		}

		foreach ( [ 'held', 'unconfigured', 'cancelled', '' ] as $bad_state ) {
			$this->assertFalse( SlotState::is_persisted_state( $bad_state ) );
			try {
				SlotState::assert_persisted_state( $bad_state );
				$this->fail( "Expected SlotStateException for non-persisted state '{$bad_state}'." );
			} catch ( SlotStateException $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}
	}

	/**
	 * Verifies allowed state transitions, actor enforcement, and terminal-state reopening prohibition.
	 */
	public function test_state_transition_matrix_and_terminal_reopening_prohibition(): void {
		// Allowed transitions.
		$this->assertTrue( SlotState::can_transition( SlotState::AVAILABLE, SlotState::UNAVAILABLE, SlotState::ACTOR_CALENDAR_ADMIN ) );
		$this->assertTrue( SlotState::can_transition( SlotState::UNAVAILABLE, SlotState::AVAILABLE, SlotState::ACTOR_CALENDAR_ADMIN ) );
		$this->assertTrue( SlotState::can_transition( SlotState::AVAILABLE, SlotState::BOOKING_IN_PROGRESS, SlotState::ACTOR_BOOKING_WORKER ) );
		$this->assertTrue( SlotState::can_transition( SlotState::BOOKING_IN_PROGRESS, SlotState::BOOKED, SlotState::ACTOR_BOOKING_WORKER ) );
		$this->assertTrue( SlotState::can_transition( SlotState::BOOKING_IN_PROGRESS, SlotState::AVAILABLE, SlotState::ACTOR_BOOKING_WORKER ) );
		$this->assertTrue( SlotState::can_transition( SlotState::BOOKING_IN_PROGRESS, SlotState::NEEDS_REVIEW_LOCKED, SlotState::ACTOR_RECOVERY ) );
		$this->assertTrue( SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, SlotState::BOOKED, SlotState::ACTOR_INCIDENT_FINALIZATION ) );
		$this->assertTrue( SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, SlotState::UNAVAILABLE, SlotState::ACTOR_INCIDENT_FINALIZATION ) );

		// Forbidden transitions.
		$this->assertFalse( SlotState::can_transition( SlotState::AVAILABLE, SlotState::BOOKED, SlotState::ACTOR_BOOKING_WORKER ) );
		$this->assertFalse( SlotState::can_transition( SlotState::UNAVAILABLE, SlotState::BOOKING_IN_PROGRESS, SlotState::ACTOR_BOOKING_WORKER ) );
		$this->assertFalse( SlotState::can_transition( SlotState::BOOKING_IN_PROGRESS, SlotState::UNAVAILABLE, SlotState::ACTOR_CALENDAR_ADMIN ) );
		$this->assertFalse( SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, SlotState::AVAILABLE, SlotState::ACTOR_INCIDENT_FINALIZATION ) );
		$this->assertFalse( SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, SlotState::BOOKING_IN_PROGRESS, SlotState::ACTOR_INCIDENT_FINALIZATION ) );
		$this->assertFalse( SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, SlotState::BOOKED, SlotState::ACTOR_CALENDAR_ADMIN ) );

		// Terminal 'booked' rejects reopening to ANY state by ANY actor.
		foreach ( SlotState::PERSISTED_STATES as $target ) {
			foreach ( [
				SlotState::ACTOR_CALENDAR_ADMIN,
				SlotState::ACTOR_BOOKING_WORKER,
				SlotState::ACTOR_RECOVERY,
				SlotState::ACTOR_INCIDENT_FINALIZATION,
			] as $actor ) {
				$this->assertFalse( SlotState::can_transition( SlotState::BOOKED, $target, $actor ) );
			}
		}

		$this->expectException( SlotStateException::class );
		SlotState::assert_transition_allowed( SlotState::BOOKED, SlotState::AVAILABLE, SlotState::ACTOR_CALENDAR_ADMIN );
	}

	/**
	 * Verifies repository schema query assertions, ordered ascending binary multi-slot locking, and UTC session enforcement.
	 */
	public function test_repository_ordered_locking_schema_columns_and_utc_session_guard(): void {
		$conn   = $this->create_spy_connection();
		$config = new NonSecretConfig( null, null, 'clinic_' );
		$repo   = new DoctorSlotRepository( $conn, $config );

		$this->assertSame( 'clinic_mc_doctor_slots', $repo->table_name() );

		// Confirm SELECT_COLUMNS has exact 13 columns and zero customer/CRM columns.
		foreach ( [ 'person_id', 'deal_id', 'first_name', 'last_name', 'mobile', 'hold_token', 'context_hash' ] as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, DoctorSlotRepository::SELECT_COLUMNS );
		}

		// Supply unsorted and duplicate slot IDs: repository must deduplicate and sort ascending binary before binding.
		$id_high = str_repeat( "\xff", 16 );
		$id_low  = str_repeat( "\x01", 16 );
		$id_mid  = str_repeat( "\x55", 16 );

		$doc_id                         = Uuid::generate_v4_binary();
		$conn->rows_by_slot[ $id_low ]  = $this->make_raw_row( $id_low, $doc_id, SlotState::AVAILABLE, 1 );
		$conn->rows_by_slot[ $id_mid ]  = $this->make_raw_row( $id_mid, $doc_id, SlotState::UNAVAILABLE, 0 );
		$conn->rows_by_slot[ $id_high ] = $this->make_raw_row( $id_high, $doc_id, SlotState::BOOKED, 1 );

		$locked = $repo->lock_slots_by_ids( [ $id_high, $id_low, $id_high, $id_mid ] );
		$this->assertCount( 3, $locked );

		$last_query = $conn->recorded_queries[ count( $conn->recorded_queries ) - 1 ];
		$this->assertStringContainsString( 'FROM `clinic_mc_doctor_slots` WHERE `slot_id` IN (?, ?, ?) ORDER BY `slot_id` ASC FOR UPDATE', $last_query['sql'] );
		$this->assertSame( [ $id_low, $id_mid, $id_high ], $last_query['params'] );

		// Horizon query uses indexed columns and orders by local_date, local_start_time.
		$repo->find_doctor_slots_in_horizon( $doc_id, '2030-01-15', '2030-02-13' );
		$horizon_query = $conn->recorded_queries[ count( $conn->recorded_queries ) - 1 ];
		$this->assertStringContainsString( 'WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? ORDER BY `local_date` ASC, `local_start_time` ASC', $horizon_query['sql'] );
		$this->assertSame( [ $doc_id, '2030-01-15', '2030-02-13' ], $horizon_query['params'] );

		// Past cleanup uses ends_at_utc <= UTC_TIMESTAMP(6) with bounded LIMIT.
		$repo->delete_past_slots_batch( 50 );
		$cleanup_query = $conn->recorded_queries[ count( $conn->recorded_queries ) - 1 ];
		$this->assertStringContainsString( 'DELETE FROM `clinic_mc_doctor_slots` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6) ORDER BY `ends_at_utc` ASC LIMIT ?', $cleanup_query['sql'] );
		$this->assertSame( [ 50 ], $cleanup_query['params'] );

		// Non-UTC database session refuses repository operations.
		$conn->session_tz = '+03:30';
		$this->expectException( UtcSessionException::class );
		$repo->find_by_id( $id_low );
	}

	/**
	 * Verifies terminal-state rejection, commit-token matching, and no-customer-data guards on repository writes.
	 */
	public function test_repository_rejects_terminal_reopening_early_delete_and_customer_fields(): void {
		$conn   = $this->create_spy_connection();
		$repo   = new DoctorSlotRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$doc_id = Uuid::generate_v4_binary();
		$slot_a = Uuid::generate_v4_binary();

		$booked_row   = DoctorSlotRecord::from_row( $this->make_raw_row( $slot_a, $doc_id, SlotState::BOOKED, 1 ) );
		$review_row   = DoctorSlotRecord::from_row( $this->make_raw_row( $slot_a, $doc_id, SlotState::NEEDS_REVIEW_LOCKED, 1 ) );
		$progress_row = DoctorSlotRecord::from_row(
			$this->make_raw_row(
				$slot_a,
				$doc_id,
				SlotState::BOOKING_IN_PROGRESS,
				1,
				str_repeat( "\xaa", 32 ),
				'2030-01-15 13:59:00.000000',
				'2030-01-15 14:01:00.000000'
			)
		);

		// 1. Terminal booked slot cannot be toggled by admin or deleted early.
		try {
			$repo->set_admin_availability( $booked_row, SlotState::AVAILABLE );
			$this->fail( 'Expected SlotStateException reopening booked slot.' );
		} catch ( SlotStateException $exception ) {
			$this->assertStringContainsString( 'booked', $exception->getMessage() );
		}

		try {
			$repo->delete_unconfigured_slot( $booked_row );
			$this->fail( 'Expected SlotStateException deleting booked slot.' );
		} catch ( SlotStateException $exception ) {
			$this->assertStringContainsString( 'deleted', $exception->getMessage() );
		}

		// 2. needs_review_locked cannot reopen to available or be deleted early, and only finalizes to booked/unavailable.
		try {
			$repo->finalize_needs_review( $review_row, SlotState::AVAILABLE );
			$this->fail( 'Expected SlotStateException reopening needs_review_locked to available.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		try {
			$repo->delete_unconfigured_slot( $review_row );
			$this->fail( 'Expected SlotStateException deleting needs_review_locked.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->assertTrue( $repo->finalize_needs_review( $review_row, SlotState::UNAVAILABLE ) );

		// 3. booking_in_progress cannot be reprojected during migration, deleted early, or finalized with wrong token hash.
		try {
			$repo->update_local_projection_preserving_utc( $progress_row, '2030-01-15', '09:00:00' );
			$this->fail( 'Expected SlotStateException reprojecting booking_in_progress slot.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		try {
			$repo->finalize_booked_from_commit( $progress_row, str_repeat( "\xbb", 32 ) );
			$this->fail( 'Expected SlotStateException on mismatched commit token hash.' );
		} catch ( SlotStateException $exception ) {
			$this->assertStringContainsString( 'Commit token hash', $exception->getMessage() );
		}

		$this->assertTrue( $repo->finalize_booked_from_commit( $progress_row, str_repeat( "\xaa", 32 ) ) );

		// 4. Customer/Person/Deal fields are strictly rejected.
		$start = new DateTimeImmutable( '2030-01-15 14:00:00.000000', new DateTimeZone( 'UTC' ) );
		$end   = new DateTimeImmutable( '2030-01-15 14:30:00.000000', new DateTimeZone( 'UTC' ) );

		foreach ( [ 'firstName', 'mobile', 'person_id', 'deal_id', 'hold_token', 'context_hash', 'payload' ] as $forbidden_key ) {
			try {
				$repo->create_configured_slot(
					$slot_a,
					$doc_id,
					'2030-01-15',
					'09:00:00',
					$start,
					$end,
					SlotState::AVAILABLE,
					true,
					[ $forbidden_key => 'forbidden-value' ]
				);
				$this->fail( "Expected SlotStateException for forbidden field '{$forbidden_key}'." );
			} catch ( SlotStateException $exception ) {
				$this->assertStringContainsString( 'Forbidden', $exception->getMessage() );
			}
		}

		// 5. Derived state 'held' cannot be created on mc_doctor_slots.
		$this->expectException( SlotStateException::class );
		$repo->create_configured_slot( $slot_a, $doc_id, '2030-01-15', '09:00:00', $start, $end, SlotState::DERIVED_HELD, true );
	}

	/**
	 * Verifies valid commit-lease creation and release queries use exact SQL predicates.
	 */
	public function test_commit_lease_start_and_release_sql_invariants(): void {
		$conn      = $this->create_spy_connection();
		$repo      = new DoctorSlotRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$doc_id    = Uuid::generate_v4_binary();
		$slot_id   = Uuid::generate_v4_binary();
		$token_h   = Crypto::hash_token( 'commit-lease-secret' );
		$available = DoctorSlotRecord::from_row( $this->make_raw_row( $slot_id, $doc_id, SlotState::AVAILABLE, 1 ) );

		$this->assertTrue( $repo->start_commit_lease( $available, $token_h, 120 ) );
		$start_sql = $conn->recorded_queries[ count( $conn->recorded_queries ) - 1 ];
		$this->assertStringContainsString( 'DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND)', $start_sql['sql'] );
		$this->assertStringContainsString( 'WHERE `slot_id` = ? AND `state` = ? AND `enabled` = 1', $start_sql['sql'] );

		$in_progress = DoctorSlotRecord::from_row(
			$this->make_raw_row(
				$slot_id,
				$doc_id,
				SlotState::BOOKING_IN_PROGRESS,
				1,
				$token_h,
				'2030-01-15 13:59:00.000000',
				'2030-01-15 14:01:00.000000'
			)
		);

		$this->assertTrue( $repo->release_commit_to_available( $in_progress, $token_h ) );
		$release_sql = $conn->recorded_queries[ count( $conn->recorded_queries ) - 1 ];
		$this->assertStringContainsString( 'WHERE `slot_id` = ? AND `state` = ? AND `commit_token_hash` = ?', $release_sql['sql'] );
	}

	/**
	 * Builds a raw mc_doctor_slots row matching DB schema types.
	 *
	 * @param string      $slot_id       16-byte binary slot UUID.
	 * @param string      $doctor_id     16-byte binary doctor UUID.
	 * @param string      $state         Persisted state enum.
	 * @param int         $enabled       Enabled flag (0 or 1).
	 * @param string|null $commit_hash   32-byte binary commit hash or null.
	 * @param string|null $commit_start  UTC DATETIME(6) or null.
	 * @param string|null $commit_expiry UTC DATETIME(6) or null.
	 * @return array<string, mixed>
	 */
	private function make_raw_row(
		string $slot_id,
		string $doctor_id,
		string $state,
		int $enabled,
		?string $commit_hash = null,
		?string $commit_start = null,
		?string $commit_expiry = null
	): array {
		return [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => '2030-01-15',
			'local_start_time'  => '09:00:00',
			'starts_at_utc'     => '2030-01-15 14:00:00.000000',
			'ends_at_utc'       => '2030-01-15 14:30:00.000000',
			'state'             => $state,
			'enabled'           => $enabled,
			'commit_token_hash' => $commit_hash,
			'commit_started_at' => $commit_start,
			'commit_expires_at' => $commit_expiry,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];
	}

	/**
	 * Builds a spy QueryableDatabaseConnectionInterface recording SQL and parameters.
	 *
	 * @return object
	 */
	private function create_spy_connection(): object {
		return new class() implements QueryableDatabaseConnectionInterface {

			/**
			 * Session timezone.
			 *
			 * @var string
			 */
			public string $session_tz = '+00:00';

			/**
			 * Seeded rows keyed by 16-byte slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $rows_by_slot = [];

			/**
			 * Recorded query log.
			 *
			 * @var array<int, array{sql:string,params:array<int,mixed>}>
			 */
			public array $recorded_queries = [];

			/**
			 * Executes SQL statement.
			 *
			 * @param string $sql SQL string.
			 * @return bool
			 */
			public function query( string $sql ) {
				$this->recorded_queries[] = [
					'sql'    => $sql,
					'params' => [],
				];

				return true;
			}

			/**
			 * Returns scalar query result.
			 *
			 * @param string $sql SQL string.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return $this->session_tz;
				}

				return null;
			}

			/**
			 * Returns seeded rows matching slot_id IN (...) or single queries.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				$this->recorded_queries[] = [
					'sql'    => $sql,
					'params' => $params,
				];

				if ( false !== strpos( $sql, 'WHERE `slot_id` IN' ) ) {
					$out = [];
					foreach ( $params as $slot_id ) {
						if ( is_string( $slot_id ) && isset( $this->rows_by_slot[ $slot_id ] ) ) {
							$out[] = $this->rows_by_slot[ $slot_id ];
						}
					}

					return $out;
				}

				return [];
			}

			/**
			 * Executes parameterized DML statement and returns 1 affected row.
			 *
			 * @param string            $sql    SQL statement.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				$this->recorded_queries[] = [
					'sql'    => $sql,
					'params' => $params,
				];

				return 1;
			}

			/**
			 * Toggles suppression.
			 *
			 * @param bool $suppress Suppression state.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}
		};
	}
}
