<?php
/**
 * Unit tests for SchedulingSettingsService and SchedulingSettingsRepository (AC-006 / HOLD H8 / IMP-015).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Scheduling\GridValidationException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies global grid validation, warning confirmation gate, lock ordering, AC-006 booked-day resets, HOLD H8, and rollback atomicity.
 */
final class SchedulingSettingsServiceTest extends TestCase {

	/**
	 * Verifies capability guard, grid validation, timezone mirror gate, initial save, no-op, and CAS conflict.
	 */
	public function test_initial_setup_validation_capability_and_timezone_authority(): void {
		$conn     = $this->create_scheduling_db_fake();
		$timezone = 'Asia/Tehran';
		$service  = $this->create_service( $conn, true, $timezone );
		$guest    = $this->create_service( $conn, false, $timezone );

		// Unauthorized access rejected with 403.
		foreach ( [
			static fn () => $guest->get_for_admin(),
			static fn () => $guest->preview_global_grid_change( 30, '09:00', '12:00' ),
			static fn () => $guest->save_global_grid( 30, '09:00', '12:00', true ),
		] as $call ) {
			try {
				$call();
				$this->fail( 'Expected 403 SchedulingSettingsException for non-admin.' );
			} catch ( SchedulingSettingsException $exception ) {
				$this->assertSame( 403, $exception->status_code() );
			}
		}

		// Invalid grid configuration (non-divisible span 09:00..10:30 for 60m) fails validation.
		try {
			$service->save_global_grid( 60, '09:00', '10:30', true );
			$this->fail( 'Expected GridValidationException on non-divisible span.' );
		} catch ( GridValidationException $exception ) {
			$this->assertStringContainsString( 'divisible', strtolower( $exception->getMessage() ) );
		}

		// Fixed-offset WordPress timezone (+03:30) is refused.
		$timezone = '+03:30';
		try {
			$service->save_global_grid( 30, '09:00', '12:00', true );
			$this->fail( 'Expected TimezoneConfigurationException on fixed offset timezone.' );
		} catch ( TimezoneConfigurationException $exception ) {
			$this->assertStringContainsString( 'iana', strtolower( $exception->getMessage() ) );
		}

		// Valid initial save succeeds with revision 1 and timezone mirror stored.
		$timezone = 'Asia/Tehran';
		$initial  = $service->save_global_grid( 30, '09:00', '12:00', false );
		$this->assertTrue( $initial->changed() );
		$this->assertSame( 1, $initial->new_global_revision() );
		$this->assertSame( 'Asia/Tehran', $initial->settings()->site_timezone() );
		$this->assertSame( 30, $initial->settings()->duration_minutes() );

		// Identical re-save is a no-op with zero revision bump.
		$noop = $service->save_global_grid( 30, '09:00', '12:00', false, 1 );
		$this->assertFalse( $noop->changed() );
		$this->assertSame( 1, $noop->new_global_revision() );

		// Stale expected_revision fails with 409 conflict.
		try {
			$service->save_global_grid( 45, '09:00', '12:00', true, 999 );
			$this->fail( 'Expected 409 conflict on stale expected_revision.' );
		} catch ( SchedulingSettingsException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( SchedulingSettingsException::CODE_CONFLICT, $exception->error_code() );
		}

		// WordPress timezone drift blocks global grid save cleanly without migration.
		$timezone = 'Europe/Berlin';
		$this->expectException( TimezoneConfigurationException::class );
		$service->save_global_grid( 45, '09:00', '12:00', true, 1 );
	}

	/**
	 * Verifies prominent impact warning preview and rejection of unconfirmed changes (cannot silently publish).
	 */
	public function test_confirmation_required_blocks_silent_publication_and_preview_reports_exact_counts(): void {
		$conn     = $this->create_scheduling_db_fake();
		$timezone = 'Asia/Tehran';
		$config   = new NonSecretConfig( null, null, 'wp_' );
		$slots    = new DoctorSlotRepository( $conn, $config );
		$service  = $this->create_service( $conn, true, $timezone );

		$service->save_global_grid( 30, '09:00', '12:00', false );

		$doc_id = Uuid::generate_v4_binary();
		$conn->seed_doctor_revision( $doc_id, 5, 1 );

		$s_booked = $this->seed_slot( $slots, $doc_id, '2030-06-01', '09:00:00', '2030-06-01 05:30:00.000000', '2030-06-01 06:00:00.000000' );
		$s_held   = $this->seed_slot( $slots, $doc_id, '2030-06-01', '09:30:00', '2030-06-01 06:00:00.000000', '2030-06-01 06:30:00.000000' );
		$s_clear  = $this->seed_slot( $slots, $doc_id, '2030-06-02', '09:00:00', '2030-06-02 05:30:00.000000', '2030-06-02 06:00:00.000000' );

		$conn->slots[ $s_booked->slot_id_binary() ]['state'] = SlotState::BOOKED;
		$conn->seed_hold(
			$s_held->slot_id_binary(),
			Crypto::hash_token( 'ctx-preview' ),
			Crypto::hash_token( 'tok-preview' ),
			'2030-06-01 05:00:00.000000',
			'2030-06-01 05:10:00.000000'
		);

		$preview = $service->preview_global_grid_change( 45, '09:00', '12:00' );
		$this->assertTrue( $preview->requires_confirmation() );
		$this->assertSame( 1, $preview->booked_slots_preserved_count() );
		$this->assertSame( 0, $preview->locked_slots_preserved_count() );
		$this->assertSame( 1, $preview->affected_booked_days_count() );
		$this->assertSame( 1, $preview->slots_to_disable_count() );
		$this->assertSame( 1, $preview->slots_to_unconfigure_count() );
		$this->assertSame( 1, $preview->active_holds_to_invalidate_count() );
		$this->assertSame( 1, $preview->affected_doctors_count() );

		// Unconfirmed save throws confirmation_required (409) and leaves every table completely unchanged.
		try {
			$service->save_global_grid( 45, '09:00', '12:00', false, 1 );
			$this->fail( 'Expected confirmation_required exception.' );
		} catch ( SchedulingSettingsException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( SchedulingSettingsException::CODE_CONFIRMATION_REQUIRED, $exception->error_code() );
			$this->assertNotNull( $exception->warning() );
			$this->assertSame( 1, $exception->warning()->active_holds_to_invalidate_count() );
		}

		// Confirm zero mutations happened.
		$this->assertSame( 1, $conn->settings_row['revision'] );
		$this->assertSame( 30, $conn->settings_row['duration_minutes'] );
		$this->assertCount( 1, $conn->holds );
		$this->assertCount( 3, $conn->slots );
		$this->assertSame( 5, $conn->revisions[ $doc_id ]['revision'] );
		$this->assertFalse( $conn->touched_hold_contexts );
	}

	/**
	 * Verifies AC-006 and HOLD H8: atomic settings/revision/hold/slot updates, booked-day disable vs non-booked-day clear, and lock order.
	 */
	public function test_ac006_and_hold_h8_global_change_booked_day_reset_clear_and_revision_sync(): void {
		$conn     = $this->create_scheduling_db_fake();
		$timezone = 'Asia/Tehran';
		$config   = new NonSecretConfig( null, null, 'wp_' );
		$slots    = new DoctorSlotRepository( $conn, $config );
		$service  = $this->create_service( $conn, true, $timezone );

		$service->save_global_grid( 30, '09:00', '12:00', false );

		$sorted_docs = Uuid::sort_binary(
			[
				Uuid::generate_v4_binary(),
				Uuid::generate_v4_binary(),
				Uuid::generate_v4_binary(),
			]
		);
		$d1          = $sorted_docs[0];
		$d2          = $sorted_docs[1];
		$d3          = $sorted_docs[2]; // No future slots.

		$conn->seed_doctor_revision( $d1, 5, 1 );
		$conn->seed_doctor_revision( $d2, 2, 1 );
		$conn->seed_doctor_revision( $d3, 4, 1 );

		// D1 Day 1 (booked day): S1 booked, S2 held available, S3 unheld available, S4 already unavailable.
		$s1 = $this->seed_slot( $slots, $d1, '2030-06-01', '09:00:00', '2030-06-01 05:30:00.000000', '2030-06-01 06:00:00.000000' );
		$s2 = $this->seed_slot( $slots, $d1, '2030-06-01', '09:30:00', '2030-06-01 06:00:00.000000', '2030-06-01 06:30:00.000000' );
		$s3 = $this->seed_slot( $slots, $d1, '2030-06-01', '10:00:00', '2030-06-01 06:30:00.000000', '2030-06-01 07:00:00.000000' );
		$s4 = $this->seed_slot( $slots, $d1, '2030-06-01', '10:30:00', '2030-06-01 07:00:00.000000', '2030-06-01 07:30:00.000000', false );
		$conn->slots[ $s1->slot_id_binary() ]['state'] = SlotState::BOOKED;

		// D1 Day 2 (non-booked future day): S5 held available, S6 unheld available, S7 unavailable.
		$s5 = $this->seed_slot( $slots, $d1, '2030-06-02', '09:00:00', '2030-06-02 05:30:00.000000', '2030-06-02 06:00:00.000000' );
		$s6 = $this->seed_slot( $slots, $d1, '2030-06-02', '09:30:00', '2030-06-02 06:00:00.000000', '2030-06-02 06:30:00.000000' );
		$s7 = $this->seed_slot( $slots, $d1, '2030-06-02', '10:00:00', '2030-06-02 06:30:00.000000', '2030-06-02 07:00:00.000000', false );

		// D2: needs_review_locked + remaining available on 2030-06-01; booking_in_progress + available on 2030-06-02.
		$s8  = $this->seed_slot( $slots, $d2, '2030-06-01', '09:00:00', '2030-06-01 05:30:00.000000', '2030-06-01 06:00:00.000000' );
		$s9  = $this->seed_slot( $slots, $d2, '2030-06-01', '09:30:00', '2030-06-01 06:00:00.000000', '2030-06-01 06:30:00.000000' );
		$s10 = $this->seed_slot( $slots, $d2, '2030-06-02', '10:00:00', '2030-06-02 06:30:00.000000', '2030-06-02 07:00:00.000000' );
		$s11 = $this->seed_slot( $slots, $d2, '2030-06-02', '10:30:00', '2030-06-02 07:00:00.000000', '2030-06-02 07:30:00.000000' );

		$conn->slots[ $s8->slot_id_binary() ]['state']              = SlotState::NEEDS_REVIEW_LOCKED;
		$conn->slots[ $s10->slot_id_binary() ]['state']             = SlotState::BOOKING_IN_PROGRESS;
		$conn->slots[ $s10->slot_id_binary() ]['commit_token_hash'] = Crypto::hash_token( 'commit-tok-d2' );
		$conn->slots[ $s10->slot_id_binary() ]['commit_started_at'] = '2030-06-02 05:00:00.000000';
		$conn->slots[ $s10->slot_id_binary() ]['commit_expires_at'] = '2030-06-02 05:02:00.000000';

		$ctx_a = Crypto::hash_token( 'ctx-h8-a' );
		$ctx_b = Crypto::hash_token( 'ctx-h8-b' );
		$conn->seed_hold( $s2->slot_id_binary(), $ctx_a, Crypto::hash_token( 'tok-h8-a' ), '2030-06-01 05:00:00.000000', '2030-06-01 05:10:00.000000' );
		$conn->seed_hold( $s5->slot_id_binary(), $ctx_b, Crypto::hash_token( 'tok-h8-b' ), '2030-06-02 05:00:00.000000', '2030-06-02 05:10:00.000000' );

		$conn->lock_log = [];

		$result = $service->save_global_grid( 60, '08:00', '12:00', true, 1 );

		$this->assertTrue( $result->changed() );
		$this->assertSame( 2, $result->new_global_revision() );
		$this->assertSame( 60, $result->settings()->duration_minutes() );
		$this->assertSame( '08:00', $result->settings()->day_start_hm() );
		$this->assertSame( '12:00', $result->settings()->day_end_hm() );

		// Both active holds deleted; hold_contexts never touched (HOLD H8).
		$this->assertSame( [], $conn->holds );
		$this->assertSame( $s2->slot_id_binary(), $conn->hold_contexts[ $ctx_a ]['current_slot_id'] );
		$this->assertFalse( $conn->touched_hold_contexts );

		// D1 Day 1: booked S1 retained; S2 & S3 made unavailable; S4 remains unavailable.
		$this->assertSame( SlotState::BOOKED, $slots->find_by_id( $s1->slot_id_binary() )->state() );
		$this->assertSame( SlotState::UNAVAILABLE, $slots->find_by_id( $s2->slot_id_binary() )->state() );
		$this->assertFalse( $slots->find_by_id( $s2->slot_id_binary() )->enabled() );
		$this->assertSame( SlotState::UNAVAILABLE, $slots->find_by_id( $s3->slot_id_binary() )->state() );
		$this->assertSame( SlotState::UNAVAILABLE, $slots->find_by_id( $s4->slot_id_binary() )->state() );

		// D1 Day 2: unbooked day cleared completely.
		$this->assertNull( $slots->find_by_id( $s5->slot_id_binary() ) );
		$this->assertNull( $slots->find_by_id( $s6->slot_id_binary() ) );
		$this->assertNull( $slots->find_by_id( $s7->slot_id_binary() ) );

		// D2: locked/in-progress slots retained, remaining unbooked slots on same day made unavailable.
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $slots->find_by_id( $s8->slot_id_binary() )->state() );
		$this->assertSame( SlotState::UNAVAILABLE, $slots->find_by_id( $s9->slot_id_binary() )->state() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $slots->find_by_id( $s10->slot_id_binary() )->state() );
		$this->assertSame( SlotState::UNAVAILABLE, $slots->find_by_id( $s11->slot_id_binary() )->state() );

		// Revisions: global=2; affected doctors D1 & D2 incremented once; unaffected D3 kept rev=4 & synced scheduling_revision=2.
		$this->assertSame( 6, $conn->revisions[ $d1 ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $d1 ]['scheduling_revision'] );
		$this->assertSame( 42, $conn->revisions[ $d1 ]['updated_by_user_id'] );
		$this->assertSame( 3, $conn->revisions[ $d2 ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $d2 ]['scheduling_revision'] );
		$this->assertSame( 4, $conn->revisions[ $d3 ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $d3 ]['scheduling_revision'] );

		// Canonical lock order observed: settings -> revisions -> slots -> holds.
		$this->assertGreaterThanOrEqual( 4, count( $conn->lock_log ) );
		$this->assertSame( 'settings', $conn->lock_log[0] );
		$this->assertSame( 'revisions', $conn->lock_log[1] );
		$this->assertSame( 'future_slots', $conn->lock_log[2] );
		$this->assertSame( 'holds', $conn->lock_log[3] );
	}

	/**
	 * Verifies full atomic rollback of settings, slots, holds, and doctor revisions when a mid-transaction DB failure occurs.
	 */
	public function test_atomic_rollback_on_mid_transaction_database_failure(): void {
		$conn     = $this->create_scheduling_db_fake();
		$timezone = 'Asia/Tehran';
		$config   = new NonSecretConfig( null, null, 'wp_' );
		$slots    = new DoctorSlotRepository( $conn, $config );
		$service  = $this->create_service( $conn, true, $timezone );

		$service->save_global_grid( 30, '09:00', '12:00', false );

		$doc_id = Uuid::generate_v4_binary();
		$conn->seed_doctor_revision( $doc_id, 7, 1 );
		$s1 = $this->seed_slot( $slots, $doc_id, '2030-06-05', '09:00:00', '2030-06-05 05:30:00.000000', '2030-06-05 06:00:00.000000' );
		$conn->seed_hold( $s1->slot_id_binary(), Crypto::hash_token( 'ctx-rb' ), Crypto::hash_token( 'tok-rb' ), '2030-06-05 05:00:00.000000', '2030-06-05 05:10:00.000000' );

		$conn->fail_on_revision_sync = true;

		try {
			$service->save_global_grid( 60, '08:00', '12:00', true, 1 );
			$this->fail( 'Expected DatabaseQueryException on simulated revision sync failure.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertStringContainsString( 'simulated failure', strtolower( $exception->getMessage() ) );
		}

		// Settings, slot, hold, and doctor revision are completely intact after rollback.
		$this->assertSame( 1, $conn->settings_row['revision'] );
		$this->assertSame( 30, $conn->settings_row['duration_minutes'] );
		$this->assertArrayHasKey( $s1->slot_id_binary(), $conn->holds );
		$this->assertSame( SlotState::AVAILABLE, $slots->find_by_id( $s1->slot_id_binary() )->state() );
		$this->assertSame( 7, $conn->revisions[ $doc_id ]['revision'] );
	}

	/**
	 * Builds SchedulingSettingsService wired with test fake connection and stubbed WP timezone authority.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Fake DB connection.
	 * @param bool                                 $is_admin Whether caller has manage_options.
	 * @param string                               $timezone Reference to active WP timezone string.
	 * @return SchedulingSettingsService
	 */
	private function create_service(
		QueryableDatabaseConnectionInterface $conn,
		bool $is_admin,
		string &$timezone
	): SchedulingSettingsService {
		$config      = new NonSecretConfig(
			null,
			static function () use ( &$timezone ): string {
				return $timezone;
			},
			'wp_'
		);
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx );

		return new SchedulingSettingsService(
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			$invalidator,
			$tx,
			new CapabilityGuard(
				static fn ( string $cap ): bool => $is_admin && 'manage_options' === $cap,
				static fn (): bool => $is_admin
			),
			new TimezoneAuthority( $config ),
			static fn (): int => 42
		);
	}

	/**
	 * Seeds a configured future slot row.
	 *
	 * @param DoctorSlotRepository $slots      Slot repo.
	 * @param string               $doctor_id  Binary doctor ID.
	 * @param string               $local_date Gregorian date.
	 * @param string               $local_time HH:mm:ss time.
	 * @param string               $starts_utc UTC start timestamp.
	 * @param string               $ends_utc   UTC end timestamp.
	 * @param bool                 $enabled    Enabled state.
	 * @return DoctorSlotRecord
	 */
	private function seed_slot(
		DoctorSlotRepository $slots,
		string $doctor_id,
		string $local_date,
		string $local_time,
		string $starts_utc,
		string $ends_utc,
		bool $enabled = true
	): DoctorSlotRecord {
		return $slots->create_configured_slot(
			Uuid::generate_v4_binary(),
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
	 * Creates transactional in-memory fake DB supporting mc_scheduling_settings, mc_calendar_revisions, mc_doctor_slots, and mc_slot_holds.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_scheduling_db_fake(): QueryableDatabaseConnectionInterface {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Singleton mc_scheduling_settings row or null.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $settings_row = null;

			/**
			 * Calendar revisions keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Doctor slots keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Hold contexts keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $hold_contexts = [];

			/**
			 * Tracks FOR UPDATE lock sequence.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Tracks whether mc_hold_contexts was ever referenced.
			 *
			 * @var bool
			 */
			public bool $touched_hold_contexts = false;

			/**
			 * Injects a failure when updating mc_calendar_revisions.
			 *
			 * @var bool
			 */
			public bool $fail_on_revision_sync = false;

			/**
			 * Rollback snapshot.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Error suppression flag.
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
			 * @param string $doctor_id           Binary doctor ID.
			 * @param int    $revision            Initial calendar revision.
			 * @param int    $scheduling_revision Scheduling revision.
			 * @return void
			 */
			public function seed_doctor_revision( string $doctor_id, int $revision, int $scheduling_revision ): void {
				$this->revisions[ $doctor_id ] = [
					'doctor_id'           => $doctor_id,
					'revision'            => $revision,
					'scheduling_revision' => $scheduling_revision,
					'updated_by_user_id'  => null,
				];
			}

			/**
			 * Seeds an active hold and context pointer.
			 *
			 * @param string $slot_id      Binary slot ID.
			 * @param string $context_hash Context hash.
			 * @param string $token_hash   Hold token hash.
			 * @param string $issued_at    Issued UTC.
			 * @param string $expires_at   Expires UTC.
			 * @return void
			 */
			public function seed_hold(
				string $slot_id,
				string $context_hash,
				string $token_hash,
				string $issued_at,
				string $expires_at
			): void {
				$this->holds[ $slot_id ]              = [
					'slot_id'         => $slot_id,
					'context_hash'    => $context_hash,
					'hold_token_hash' => $token_hash,
					'issued_at'       => $issued_at,
					'expires_at'      => $expires_at,
				];
				$this->hold_contexts[ $context_hash ] = [
					'context_hash'    => $context_hash,
					'current_slot_id' => $slot_id,
				];
			}

			/**
			 * Executes raw transaction SQL with rollback snapshot restoration.
			 *
			 * @param string $sql SQL command.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'settings_row' => $this->settings_row,
						'revisions'    => $this->revisions,
						'slots'        => $this->slots,
						'holds'        => $this->holds,
					];
				} elseif ( 'COMMIT' === $sql ) {
					$this->snapshot = null;
				} elseif ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->settings_row = $this->snapshot['settings_row'];
						$this->revisions    = $this->snapshot['revisions'];
						$this->slots        = $this->snapshot['slots'];
						$this->holds        = $this->snapshot['holds'];
					}
					$this->snapshot = null;
				}

				return true;
			}

			/**
			 * Returns scalar verification values.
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
			 * Toggles database error suppression.
			 *
			 * @param bool $suppress Suppression flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				$previous       = $this->suppress;
				$this->suppress = $suppress;

				return $previous;
			}

			/**
			 * Executes write SQL statements.
			 *
			 * @param string            $sql    SQL statement.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulating failure.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_scheduling_settings`' ) ) {
					$now                = $this->next_timestamp();
					$this->settings_row = [
						'settings_id'      => (int) $params[0],
						'duration_minutes' => (int) $params[1],
						'day_start'        => (string) $params[2],
						'day_end'          => (string) $params[3],
						'site_timezone'    => (string) $params[4],
						'revision'         => 1,
						'created_at'       => $now,
						'updated_at'       => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_scheduling_settings`' ) ) {
					if ( null === $this->settings_row ) {
						return 0;
					}

					$this->settings_row['duration_minutes'] = (int) $params[0];
					$this->settings_row['day_start']        = (string) $params[1];
					$this->settings_row['day_end']          = (string) $params[2];
					$this->settings_row['revision']         = (int) $this->settings_row['revision'] + 1;
					$this->settings_row['updated_at']       = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1, `scheduling_revision` = ?' ) ) {
					if ( $this->fail_on_revision_sync ) {
						$this->fail_on_revision_sync = false;
						throw new DatabaseQueryException( 'Simulated failure updating calendar revision', 1146, 'HY000' );
					}

					$doctor_id = $params[2];
					if ( ! isset( $this->revisions[ $doctor_id ] ) ) {
						return 0;
					}

					$this->revisions[ $doctor_id ]['revision']           += 1;
					$this->revisions[ $doctor_id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $doctor_id ]['updated_by_user_id']  = $params[1];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `scheduling_revision` = ?' ) ) {
					$doctor_id = $params[2];
					if ( ! isset( $this->revisions[ $doctor_id ] ) ) {
						return 0;
					}

					$this->revisions[ $doctor_id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $doctor_id ]['updated_by_user_id']  = $params[1];

					return 1;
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

				return 0;
			}

			/**
			 * Executes SELECT queries and records FOR UPDATE lock order.
			 *
			 * @param string            $sql    SQL statement.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'settings';
					}

					return null === $this->settings_row ? [] : [ $this->settings_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions`' ) ) {
					$this->lock_log[] = 'revisions';
					$rows             = array_values( $this->revisions );
					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['doctor_id'], (string) $right['doctor_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
					$this->lock_log[] = 'future_slots';
					$rows             = array_values( $this->slots );
					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['slot_id'], (string) $right['slot_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$id = $params[0];

					return isset( $this->slots[ $id ] ) ? [ $this->slots[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN (' ) ) {
					$this->lock_log[] = 'holds';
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

				return sprintf( '2030-06-01 05:00:00.%06d', $micro );
			}
		};
	}
}
