<?php
/**
 * Unit tests for IMP-039 scheduled maintenance jobs, safe diagnostics, failure alerts, and cron-free correctness.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Admin\AdminCalendarAndIncidentRoutes;
use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminMaintenanceController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilitySlotItem;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCleanupMaintenanceJob;
use MahanClinic\Booking\Booking\Slots\CommitRecoveryMaintenanceJob;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldAcquireResult;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\HttpsGuard;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\InMemoryRateLimitStore;
use MahanClinic\Booking\Http\OriginGuard;
use MahanClinic\Booking\Http\RateLimiter;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteDefinition;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\IncidentPurgeMaintenanceJob;
use MahanClinic\Booking\Logging\WpOptionIncidentStore;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceOperationsService;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies scheduled maintenance bounds, missed-cron idempotence, cron-free correctness, failure alert redaction, HTTP admin boundaries, and reactivation order.
 */
final class ScheduledMaintenanceOperationsTest extends TestCase {

	/**
	 * Deterministic master key for encrypted Didar fixture setup.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'imp-039-scheduled-maintenance-master-key';

	/**
	 * Deterministic HMAC secret for hold context hashing.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'imp-039-scheduled-maintenance-hmac-secret';

	/**
	 * Trusted clinic origin for admin HTTP boundary tests.
	 *
	 * @var string
	 */
	private const TEST_ORIGIN = 'https://clinic.example';

	/**
	 * Verifies bounded batch cleanup, commit-lease recovery, and incident purging across missed and repeated cron runs.
	 */
	public function test_repeated_and_missed_cron_runs_drain_bounded_batches_idempotently(): void {
		$conn = $this->create_maintenance_db_fake( '2030-01-15 06:00:00.000000' );
		$tz   = new DateTimeZone( 'Asia/Tehran' );

		$conn->scheduling_settings = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '08:00:00',
			'day_end'          => '18:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 1,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];

		$doctor_id = $this->seed_doctor( $conn, true );

		// Seed 3 expired holds + 1 active hold (active must remain untouched).
		for ( $i = 1; $i <= 3; $i++ ) {
			$slot_id  = $this->seed_slot( $conn, $doctor_id, '2030-01-16', sprintf( '0%d:00:00', $i ), 30, $tz, SlotState::AVAILABLE, true );
			$ctx_hash = hash( 'sha256', 'expired-ctx-' . $i, true );
			$this->seed_context( $conn, $ctx_hash, $slot_id );
			$conn->holds[ $slot_id ] = [
				'slot_id'         => $slot_id,
				'context_hash'    => $ctx_hash,
				'hold_token_hash' => hash( 'sha256', 'expired-tok-' . $i, true ),
				'issued_at'       => '2030-01-15 04:00:00.000000',
				'expires_at'      => sprintf( '2030-01-15 05:0%d:00.000000', $i ),
			];
		}
		$active_slot_id  = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '10:00:00', 30, $tz, SlotState::AVAILABLE, true );
		$active_ctx_hash = hash( 'sha256', 'active-ctx', true );
		$this->seed_context( $conn, $active_ctx_hash, $active_slot_id );
		$conn->holds[ $active_slot_id ] = [
			'slot_id'         => $active_slot_id,
			'context_hash'    => $active_ctx_hash,
			'hold_token_hash' => hash( 'sha256', 'active-tok', true ),
			'issued_at'       => '2030-01-15 05:55:00.000000',
			'expires_at'      => '2030-01-15 06:10:00.000000',
		];

		// Seed 3 standalone orphan contexts.
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->seed_context( $conn, hash( 'sha256', 'orphan-' . $i, true ), null );
		}

		// Seed 3 expired drafts + 1 active draft.
		for ( $i = 1; $i <= 3; $i++ ) {
			$draft_id                  = Uuid::generate_v4_binary();
			$conn->drafts[ $draft_id ] = [
				'draft_id'                 => $draft_id,
				'doctor_id'                => $doctor_id,
				'owner_user_id'            => 10 + $i,
				'tab_nonce_hash'           => hash( 'sha256', 'tab-' . $i, true ),
				'base_revision'            => 1,
				'base_scheduling_revision' => 1,
				'draft_revision'           => 1,
				'selection_json'           => '[]',
				'created_at'               => '2030-01-10 00:00:00.000000',
				'updated_at'               => '2030-01-10 00:00:00.000000',
				'expires_at'               => sprintf( '2030-01-15 04:0%d:00.000000', $i ),
			];
		}
		$active_draft_id                  = Uuid::generate_v4_binary();
		$conn->drafts[ $active_draft_id ] = [
			'draft_id'                 => $active_draft_id,
			'doctor_id'                => $doctor_id,
			'owner_user_id'            => 99,
			'tab_nonce_hash'           => hash( 'sha256', 'active-tab', true ),
			'base_revision'            => 1,
			'base_scheduling_revision' => 1,
			'draft_revision'           => 1,
			'selection_json'           => '[]',
			'created_at'               => '2030-01-15 05:00:00.000000',
			'updated_at'               => '2030-01-15 05:00:00.000000',
			'expires_at'               => '2030-01-16 05:00:00.000000',
		];

		// Seed 3 past available slots + 3 past tombstones + 1 future tombstone.
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->seed_slot( $conn, $doctor_id, '2030-01-14', sprintf( '0%d:00:00', $i ), 30, $tz, SlotState::AVAILABLE, true );
			$this->seed_tombstone(
				$conn,
				Uuid::generate_v4_binary(),
				$doctor_id,
				sprintf( '2030-01-14 0%d:00:00.000000', $i ),
				sprintf( '2030-01-14 0%d:30:00.000000', $i ),
				SlotState::BOOKED
			);
		}
		$future_tombstone_id = Uuid::generate_v4_binary();
		$this->seed_tombstone(
			$conn,
			$future_tombstone_id,
			$doctor_id,
			'2030-01-16 09:00:00.000000',
			'2030-01-16 09:30:00.000000',
			SlotState::BOOKED
		);

		// Seed 3 expired booking_in_progress leases + 1 active unexpired commit lease.
		$expired_commit_slots = [];
		for ( $i = 1; $i <= 3; $i++ ) {
			$expired_commit_slots[] = $this->seed_slot(
				$conn,
				$doctor_id,
				'2030-01-17',
				sprintf( '0%d:00:00', $i ),
				30,
				$tz,
				SlotState::BOOKING_IN_PROGRESS,
				true,
				hash( 'sha256', 'commit-exp-' . $i, true ),
				'2030-01-15 05:40:00.000000',
				sprintf( '2030-01-15 05:4%d:00.000000', $i )
			);
		}
		$active_commit_slot = $this->seed_slot(
			$conn,
			$doctor_id,
			'2030-01-17',
			'11:00:00',
			30,
			$tz,
			SlotState::BOOKING_IN_PROGRESS,
			true,
			hash( 'sha256', 'commit-active', true ),
			'2030-01-15 05:59:30.000000',
			'2030-01-15 06:01:30.000000'
		);

		// Seed 3 expired incidents + 1 active non-expired incident using advancing UTC clock.
		$options         = [];
		$clock_now       = new DateTimeImmutable( '2029-10-01T00:00:00Z' );
		$clock_callback  = static function () use ( &$clock_now ): DateTimeImmutable {
			return $clock_now;
		};
		$incident_store  = new WpOptionIncidentStore(
			WpOptionIncidentStore::OPTION_NAME,
			WpOptionIncidentStore::DEFAULT_MAX_ENTRIES,
			static function ( string $key, $default_val = [] ) use ( &$options ) {
				return $options[ $key ] ?? $default_val;
			},
			static function ( string $key, $value, bool $autoload ) use ( &$options ): bool {
				unset( $autoload );
				$options[ $key ] = $value;

				return true;
			}
		);
		$incident_logger = new IncidentLogger( $incident_store, null, $clock_callback );
		for ( $i = 1; $i <= 3; $i++ ) {
			$incident_logger->log(
				'security',
				'expired_evt_' . $i,
				'Expired incident ' . $i,
				[],
				IncidentEntry::SEVERITY_ERROR
			);
		}
		$clock_now = new DateTimeImmutable( '2030-01-15T05:00:00Z' );
		$incident_logger->log(
			'operational',
			'active_evt',
			'Fresh incident',
			[],
			IncidentEntry::SEVERITY_WARNING
		);
		$clock_now = new DateTimeImmutable( '2030-01-15T06:00:00Z' );

		$cleanup_service = $this->create_cleanup_service( $conn, 'Asia/Tehran', $incident_logger );
		$active          = true;
		$registry        = new MaintenanceJobRegistry(
			static function () use ( &$active ): bool {
				return $active;
			},
			$incident_logger,
			$clock_callback
		);
		$registry->register_job( new BookingCleanupMaintenanceJob( $cleanup_service, 2, $clock_callback ) );
		$registry->register_job( new CommitRecoveryMaintenanceJob( $cleanup_service, 2, $clock_callback ) );
		$registry->register_job( new IncidentPurgeMaintenanceJob( $incident_logger, 2, $clock_callback ) );

		// Custom intervals registered cleanly for WP-Cron.
		$schedules = $registry->filter_cron_schedules( [] );
		$this->assertArrayHasKey( 'mc_five_minutes', $schedules );
		$this->assertSame( 300, $schedules['mc_five_minutes']['interval'] );
		$this->assertArrayHasKey( 'mc_two_minutes', $schedules );
		$this->assertSame( 120, $schedules['mc_two_minutes']['interval'] );

		$operations = new MaintenanceOperationsService(
			$registry,
			$this->create_admin_capability_guard( 1 ),
			$incident_logger,
			static function ( string $key, $default_val = null ) use ( &$options ) {
				return $options[ $key ] ?? $default_val;
			},
			static function ( string $key, $value, bool $autoload ) use ( &$options ): bool {
				unset( $autoload );
				$options[ $key ] = $value;

				return true;
			}
		);

		// Missed cron runs backlog is drained cleanly in bounded chunks of 2 per pass.
		$cleanup_pass_1 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
		$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $cleanup_pass_1->status() );
		$this->assertSame( 2, $cleanup_pass_1->batch_limit() );
		$this->assertTrue( $cleanup_pass_1->has_more() );
		$this->assertSame( 2, $cleanup_pass_1->counts()['expired_holds_deleted'] );
		$this->assertSame( 2, $cleanup_pass_1->counts()['orphan_contexts_deleted'] );
		$this->assertSame( 2, $cleanup_pass_1->counts()['expired_drafts_deleted'] );
		$this->assertSame( 2, $cleanup_pass_1->counts()['past_slots_deleted'] );
		$this->assertSame( 2, $cleanup_pass_1->counts()['past_tombstones_deleted'] );

		$cleanup_pass_2 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
		$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $cleanup_pass_2->status() );
		$this->assertSame( 1, $cleanup_pass_2->counts()['expired_holds_deleted'] );
		$this->assertSame( 1, $cleanup_pass_2->counts()['expired_drafts_deleted'] );
		$this->assertSame( 1, $cleanup_pass_2->counts()['past_slots_deleted'] );
		$this->assertSame( 1, $cleanup_pass_2->counts()['past_tombstones_deleted'] );

		// Additional passes drain remaining newly orphaned contexts until steady-state zero delta.
		$operations->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
		$cleanup_pass_final = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
		$this->assertFalse( $cleanup_pass_final->has_more() );
		$this->assertSame( 0, $cleanup_pass_final->processed_count() );

		// Active records survive intact.
		$this->assertArrayHasKey( $active_slot_id, $conn->holds );
		$this->assertArrayHasKey( $active_ctx_hash, $conn->contexts );
		$this->assertArrayHasKey( $active_draft_id, $conn->drafts );
		$this->assertArrayHasKey( $future_tombstone_id, $conn->tombstones );

		// Commit recovery bounded passes: 3 expired -> 2 in pass 1, 1 in pass 2, then idempotent 0.
		$rec_pass_1 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_RECOVERY );
		$this->assertSame( 2, $rec_pass_1->processed_count() );
		$this->assertTrue( $rec_pass_1->has_more() );

		$rec_pass_2 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_RECOVERY );
		$this->assertSame( 1, $rec_pass_2->processed_count() );
		$this->assertFalse( $rec_pass_2->has_more() );

		$rec_pass_3 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_RECOVERY );
		$this->assertSame( 0, $rec_pass_3->processed_count() );
		$this->assertFalse( $rec_pass_3->has_more() );

		foreach ( $expired_commit_slots as $recovered_slot_id ) {
			$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $recovered_slot_id ]['state'] );
			$this->assertNull( $conn->slots[ $recovered_slot_id ]['commit_expires_at'] );
		}
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $active_commit_slot ]['state'] );

		// Incident purge bounded passes: 3 expired -> 2 in pass 1, 1 in pass 2, then idempotent 0.
		$purge_pass_1 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE );
		$this->assertSame( 2, $purge_pass_1->processed_count() );
		$this->assertTrue( $purge_pass_1->has_more() );

		$purge_pass_2 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE );
		$this->assertSame( 1, $purge_pass_2->processed_count() );
		$this->assertFalse( $purge_pass_2->has_more() );

		$purge_pass_3 = $operations->execute_and_record( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE );
		$this->assertSame( 0, $purge_pass_3->processed_count() );
		$this->assertFalse( $purge_pass_3->has_more() );
		// 1 original active incident + 3 freshly recorded commit-lease recovery alerts remain active.
		$this->assertSame( 4, $incident_logger->count_active_incidents() );
	}

	/**
	 * Verifies public availability and hold acquisition remain exact even if WP-Cron has never run.
	 */
	public function test_public_availability_and_hold_acquisition_remain_correct_when_cron_never_runs(): void {
		$conn = $this->create_maintenance_db_fake( '2030-01-15 06:00:00.000000' );
		$tz   = new DateTimeZone( 'Asia/Tehran' );

		$this->seed_ready_didar_config( $conn );
		$conn->scheduling_settings = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '08:00:00',
			'day_end'          => '18:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 4,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];

		$doctor_id    = $this->seed_doctor( $conn, true );
		$doctor_uuid  = Uuid::from_binary( $doctor_id );
		$service_id   = $this->seed_service( $conn, true );
		$service_uuid = Uuid::from_binary( $service_id );
		$this->seed_assignment( $conn, $service_id, $doctor_id );

		// Future slot with an uncleaned EXPIRED hold (cron has never run).
		$expired_hold_slot_id   = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tz, SlotState::AVAILABLE, true );
		$expired_hold_slot_uuid = Uuid::from_binary( $expired_hold_slot_id );
		$ctx_a_hash             = hash( 'sha256', 'patient-a', true );
		$this->seed_context( $conn, $ctx_a_hash, $expired_hold_slot_id );
		$conn->holds[ $expired_hold_slot_id ] = [
			'slot_id'         => $expired_hold_slot_id,
			'context_hash'    => $ctx_a_hash,
			'hold_token_hash' => hash( 'sha256', 'patient-a-hold-token', true ),
			'issued_at'       => '2030-01-15 05:00:00.000000',
			'expires_at'      => '2030-01-15 05:10:00.000000',
		];

		// Future slot with an unrecovered EXPIRED commit lease (cron has never run).
		$expired_commit_slot_id   = $this->seed_slot(
			$conn,
			$doctor_id,
			'2030-01-16',
			'10:00:00',
			30,
			$tz,
			SlotState::BOOKING_IN_PROGRESS,
			true,
			hash( 'sha256', 'commit-lease-token', true ),
			'2030-01-15 05:30:00.000000',
			'2030-01-15 05:32:00.000000'
		);
		$expired_commit_slot_uuid = Uuid::from_binary( $expired_commit_slot_id );

		// ZERO maintenance jobs have run. Public availability must see stale hold slot as selectable and unrecovered commit slot as disabled.
		$availability = $this->create_public_availability_service( $conn, 'Asia/Tehran' );
		$grid         = $availability->get_doctor_availability( $doctor_uuid, $service_uuid );

		$slot_a_item = $grid->find_slot( '2030-01-16', '09:00' );
		$this->assertNotNull( $slot_a_item );
		$this->assertTrue( $slot_a_item->is_selectable() );
		$this->assertSame( PublicAvailabilitySlotItem::STATUS_SELECTABLE, $slot_a_item->to_array()['status'] );

		$slot_b_item = $grid->find_slot( '2030-01-16', '10:00' );
		$this->assertNotNull( $slot_b_item );
		$this->assertFalse( $slot_b_item->is_selectable() );
		$this->assertSame( PublicAvailabilitySlotItem::STATUS_DISABLED, $slot_b_item->to_array()['status'] );

		// Patient B can immediately acquire the slot whose hold expired even though cleanup cron never ran.
		$hold_service = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$ctx_b        = new FormContext( Crypto::derive_context_hash( 'patient-b-cookie', self::TEST_HMAC_SECRET ), false );
		$acquired     = $hold_service->acquire_hold( $expired_hold_slot_uuid, $doctor_uuid, $ctx_b, null, $service_uuid, 4 );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $acquired->outcome() );
		$this->assertSame( $expired_hold_slot_uuid, $acquired->slot_id() );

		// Patient B must never acquire the unrecovered expired commit-lease slot.
		try {
			$hold_service->acquire_hold( $expired_commit_slot_uuid, $doctor_uuid, $ctx_b, null, $service_uuid, 4 );
			$this->fail( 'Expected SlotHoldException when slot has unrecovered booking_in_progress commit lease.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( 'slot_unavailable', $exception->error_code() );
		}
	}

	/**
	 * Verifies failure alert redaction, safe diagnostics, manual triggers, and HTTP boundary controls.
	 */
	public function test_failure_alerts_are_redacted_and_admin_diagnostics_and_manual_triggers_enforce_boundaries(): void {
		$conn            = $this->create_maintenance_db_fake( '2030-01-15 06:00:00.000000' );
		$options         = [];
		$incident_store  = new WpOptionIncidentStore(
			WpOptionIncidentStore::OPTION_NAME,
			WpOptionIncidentStore::DEFAULT_MAX_ENTRIES,
			static function ( string $key, $default_val = [] ) use ( &$options ) {
				return $options[ $key ] ?? $default_val;
			},
			static function ( string $key, $value, bool $autoload ) use ( &$options ): bool {
				unset( $autoload );
				$options[ $key ] = $value;

				return true;
			}
		);
		$incident_logger = new IncidentLogger( $incident_store );
		$alerts          = [];
		$logged_in       = true;
		$can_admin       = true;

		$cap_guard = new CapabilityGuard(
			static function ( string $cap ) use ( &$can_admin ): bool {
				return $can_admin && CapabilityGuard::ADMIN_CAPABILITY === $cap;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$registry = new MaintenanceJobRegistry(
			static function (): bool {
				return true;
			},
			$incident_logger
		);

		$cleanup_service = $this->create_cleanup_service( $conn, 'Asia/Tehran', $incident_logger );
		$registry->register_job( new BookingCleanupMaintenanceJob( $cleanup_service, 10 ) );
		$registry->register_job(
			new class() implements MaintenanceJobInterface {

				/**
				 * Returns hook name.
				 *
				 * @return string
				 */
				public function hook_name(): string {
					return 'mahan_clinic_booking_failing_probe';
				}

				/**
				 * Returns schedule name.
				 *
				 * @return string
				 */
				public function schedule_name(): string {
					return 'mc_five_minutes';
				}

				/**
				 * Returns interval seconds.
				 *
				 * @return int
				 */
				public function interval_seconds(): int {
					return 300;
				}

				/**
				 * Returns schedule display name.
				 *
				 * @return string
				 */
				public function schedule_display_name(): string {
					return 'Every 5 minutes';
				}

				/**
				 * Returns batch limit.
				 *
				 * @return int
				 */
				public function batch_limit(): int {
					return 15;
				}

				/**
				 * Simulates unhandled secret/PII failure.
				 *
				 * @param int $batch_limit Bounded batch limit.
				 * @return MaintenanceRunResult
				 * @throws RuntimeException Always when invoked in probe.
				 */
				public function run( int $batch_limit ): MaintenanceRunResult {
					if ( $batch_limit >= 0 ) {
						throw new RuntimeException( 'mysql://dbpass123@host Authorization: Bearer secret-didar-key 09123456789 patient@example.com' );
					}

					$now = new DateTimeImmutable( '2030-01-15T06:00:00Z', new DateTimeZone( 'UTC' ) );

					return MaintenanceRunResult::completed( $this->hook_name(), 0, 1, $now, $now );
				}
			}
		);

		$next_ts    = 1894773600;
		$operations = new MaintenanceOperationsService(
			$registry,
			$cap_guard,
			$incident_logger,
			static function ( string $key, $default_val = null ) use ( &$options ) {
				return $options[ $key ] ?? $default_val;
			},
			static function ( string $key, $value, bool $autoload ) use ( &$options ): bool {
				unset( $autoload );
				$options[ $key ] = $value;

				return true;
			},
			static function ( string $hook ) use ( $next_ts ): int {
				unset( $hook );

				return $next_ts;
			},
			static function ( array $alert ) use ( &$alerts ): void {
				$alerts[] = $alert;
			}
		);

		// Failing scheduled run emits safe MaintenanceRunResult, redacted IncidentLogger entry, and safe alert callback.
		$failed_result = $operations->execute_and_record( 'mahan_clinic_booking_failing_probe' );
		$this->assertSame( MaintenanceRunResult::STATUS_FAILED, $failed_result->status() );
		$this->assertSame( 'maintenance_job_failed', $failed_result->safe_error_code() );
		$this->assertCount( 1, $alerts );

		$forbidden_leaks = [
			'dbpass123',
			'secret-didar-key',
			'09123456789',
			'patient@example.com',
			'mysql://',
		];
		$this->assertNoLeaks( $failed_result->to_array(), $forbidden_leaks );
		$this->assertNoLeaks( $alerts, $forbidden_leaks );
		$this->assertNoLeaks( $options, $forbidden_leaks );

		// Build HTTP boundary with AdminMaintenanceController attached.
		$active_flag = true;
		$security    = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::TEST_ORIGIN ] ),
			new FormContextManager( self::TEST_HMAC_SECRET ),
			new RateLimiter( new InMemoryRateLimitStore() ),
			new SingleUseCaptchaBinding( new InMemoryChallengeStore() ),
			static function () use ( &$active_flag ): bool {
				return $active_flag;
			}
		);

		$route_registry = $this->build_admin_routes_with_maintenance( $conn, $security, $cap_guard, $incident_logger, $operations );
		$route_keys     = [];
		foreach ( $route_registry->get_routes() as $definition ) {
			$methods = is_array( $definition->methods() ) ? implode( ',', $definition->methods() ) : (string) $definition->methods();
			$route_keys[ $methods . ' ' . $definition->route() ] = $definition;
		}
		$this->assertArrayHasKey( 'GET /admin/maintenance/diagnostics', $route_keys );
		$this->assertArrayHasKey( 'POST /admin/maintenance/run', $route_keys );

		// Capability & auth boundaries: unauthenticated -> 401, non-admin -> 403, cross-origin -> 403.
		$prev_https       = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		try {
			$logged_in = false;
			$can_admin = false;
			$unauth    = ( $route_keys['GET /admin/maintenance/diagnostics']->callback() )( $this->fake_request( 'GET' ) );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $unauth );
			$this->assertSame( 401, $unauth->status() );

			$logged_in = true;
			$non_admin = ( $route_keys['POST /admin/maintenance/run']->callback() )( $this->fake_request( 'POST', [] ) );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $non_admin );
			$this->assertSame( 403, $non_admin->status() );
		} finally {
			if ( null === $prev_https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $prev_https;
			}
		}

		$can_admin    = true;
		$cross_origin = $this->dispatch_route(
			$route_keys['POST /admin/maintenance/run'],
			$this->fake_request( 'POST', [], [], [ 'Origin' => 'https://attacker.example' ] ),
			true
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $cross_origin );
		$this->assertSame( 403, $cross_origin->status() );
		$this->assertSame( 'mc_origin_forbidden', $cross_origin->code() );

		// Input allowlist and bounds validation -> 400.
		$bad_key = $this->dispatch(
			$route_registry,
			'POST',
			'/admin/maintenance/run',
			$this->fake_request( 'POST', [ 'unexpected_key' => 'x' ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_key );
		$this->assertSame( 400, $bad_key->status() );

		$bad_hook = $this->dispatch(
			$route_registry,
			'POST',
			'/admin/maintenance/run',
			$this->fake_request( 'POST', [ 'job_hook' => 'non_existent_hook' ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_hook );
		$this->assertSame( 400, $bad_hook->status() );

		$bad_limit = $this->dispatch(
			$route_registry,
			'POST',
			'/admin/maintenance/run',
			$this->fake_request(
				'POST',
				[
					'job_hook'    => MaintenanceJobRegistry::HOOK_CLEANUP,
					'batch_limit' => 0,
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_limit );
		$this->assertSame( 400, $bad_limit->status() );

		// Authorized manual bounded run -> 200 with safe counts/status and Cache-Control: no-store.
		$run_response = $this->dispatch(
			$route_registry,
			'POST',
			'/admin/maintenance/run',
			$this->fake_request(
				'POST',
				[
					'job_hook'    => MaintenanceJobRegistry::HOOK_CLEANUP,
					'batch_limit' => 5,
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $run_response );
		$this->assertSame( 200, $run_response->status() );
		$this->assertSame( 'no-store', $run_response->headers()['Cache-Control'] );
		$run_body = $run_response->data();
		$this->assertArrayHasKey( 'runs', $run_body );
		$this->assertArrayHasKey( MaintenanceJobRegistry::HOOK_CLEANUP, $run_body['runs'] );
		$cleanup_run = $run_body['runs'][ MaintenanceJobRegistry::HOOK_CLEANUP ];
		$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $cleanup_run['status'] );
		$this->assertSame( 5, $cleanup_run['batch_limit'] );
		$this->assertSame( 0, $cleanup_run['processed_count'] );
		$this->assertStringEndsWith( 'Z', $cleanup_run['finished_at_utc'] );

		// Authorized diagnostics read -> 200 with explicit UTC Z next_scheduled_utc, last_run, and redacted failure_alerts.
		$diag_response = $this->dispatch(
			$route_registry,
			'GET',
			'/admin/maintenance/diagnostics',
			$this->fake_request( 'GET' )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $diag_response );
		$this->assertSame( 200, $diag_response->status() );
		$this->assertSame( 'no-store', $diag_response->headers()['Cache-Control'] );
		$diag = $diag_response->data();
		$this->assertTrue( $diag['cron_optimization_only'] );
		$jobs_by_hook = [];
		foreach ( $diag['jobs'] as $job_entry ) {
			$jobs_by_hook[ $job_entry['hook_name'] ] = $job_entry;
		}
		$this->assertArrayHasKey( MaintenanceJobRegistry::HOOK_CLEANUP, $jobs_by_hook );
		$this->assertArrayHasKey( 'mahan_clinic_booking_failing_probe', $jobs_by_hook );
		$this->assertStringEndsWith( 'Z', (string) $jobs_by_hook[ MaintenanceJobRegistry::HOOK_CLEANUP ]['next_scheduled_utc'] );
		$this->assertSame(
			MaintenanceRunResult::STATUS_COMPLETED,
			$jobs_by_hook[ MaintenanceJobRegistry::HOOK_CLEANUP ]['last_run']['status']
		);
		$this->assertNotEmpty( $diag['failure_alerts'] );
		$this->assertSame( 'maintenance_failure', $diag['failure_alerts'][0]['category'] );
		$this->assertSame( 'maintenance_job_failed', $diag['failure_alerts'][0]['error_code'] );
		$this->assertNoLeaks( $diag, $forbidden_leaks );
	}

	/**
	 * Verifies reactivation recovers expired commit leases before activating or scheduling cron, deactivation clears cron, and Plugin construction has no side effects.
	 */
	public function test_lifecycle_reactivation_runs_recovery_before_active_and_scheduling_cron_and_plugin_load_is_side_effect_free(): void {
		$conn                   = $this->create_maintenance_db_fake( '2030-01-15 06:00:00.000000' );
		$tz                     = new DateTimeZone( 'Asia/Tehran' );
		$doctor_id              = $this->seed_doctor( $conn, true );
		$expired_commit_slot_id = $this->seed_slot(
			$conn,
			$doctor_id,
			'2030-01-16',
			'09:00:00',
			30,
			$tz,
			SlotState::BOOKING_IN_PROGRESS,
			true,
			hash( 'sha256', 'reactivation-commit-tok', true ),
			'2030-01-15 05:00:00.000000',
			'2030-01-15 05:02:00.000000'
		);

		$cleanup_service = $this->create_cleanup_service( $conn, 'Asia/Tehran' );
		$active_events   = [];
		$cleared_hooks   = [];
		$is_active       = false;
		$order_log       = [];

		$registry = new MaintenanceJobRegistry(
			static function () use ( &$is_active ): bool {
				return $is_active;
			},
			null,
			static function (): DateTimeImmutable {
				return new DateTimeImmutable( '2030-01-15T06:00:00Z' );
			},
			static function ( string $hook ) use ( &$active_events ) {
				return $active_events[ $hook ] ?? false;
			},
			static function ( int $ts, string $schedule, string $hook ) use ( &$active_events, &$is_active, &$order_log ): bool {
				$order_log[]            = [
					'step'      => 'schedule:' . $hook,
					'is_active' => $is_active,
					'schedule'  => $schedule,
					'ts'        => $ts,
				];
				$active_events[ $hook ] = $schedule;

				return true;
			},
			static function ( string $hook ) use ( &$active_events, &$cleared_hooks ): int {
				unset( $active_events[ $hook ] );
				$cleared_hooks[] = $hook;

				return 1;
			}
		);
		$registry->register_job( new BookingCleanupMaintenanceJob( $cleanup_service ) );
		$registry->register_job( new CommitRecoveryMaintenanceJob( $cleanup_service ) );
		$registry->register_job(
			new IncidentPurgeMaintenanceJob(
				new IncidentLogger(
					new WpOptionIncidentStore(
						WpOptionIncidentStore::OPTION_NAME,
						WpOptionIncidentStore::DEFAULT_MAX_ENTRIES,
						static function (): array {
							return [];
						},
						static function (): bool {
							return true;
						}
					)
				)
			)
		);

		$noop_install_check = new class() implements InstallCheckInterface {

			/**
			 * Returns synthetic check identifier.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'noop_install_check';
			}

			/**
			 * No-op verification check for unit test.
			 *
			 * @return void
			 */
			public function check(): void {
			}
		};

		// Case 1: Recovery fails -> plugin remains inactive and NO cron hooks are scheduled.
		$failing_lifecycle = new LifecycleManager(
			$noop_install_check,
			new HookRegistry(),
			static function () use ( &$is_active, &$order_log ): void {
				$order_log[] = [
					'step'      => 'failing_recovery',
					'is_active' => $is_active,
				];
				throw new InstallationException( 'Simulated reactivation recovery DB outage' );
			},
			$registry
		);

		try {
			$failing_lifecycle->activate();
			$this->fail( 'Expected InstallationException when reactivation recovery throws.' );
		} catch ( InstallationException $exception ) {
			$this->assertFalse( $is_active );
			$this->assertFalse( $failing_lifecycle->is_active() );
			$this->assertEmpty( $active_events );
		}

		// Case 2: Recovery succeeds BEFORE is_active flips true and BEFORE cron hooks are scheduled.
		$order_log         = [];
		$hooks             = new HookRegistry();
		$working_lifecycle = new LifecycleManager(
			$noop_install_check,
			$hooks,
			static function () use ( $cleanup_service, &$is_active, &$order_log ): void {
				$order_log[] = [
					'step'      => 'recovery',
					'is_active' => $is_active,
				];
				$cleanup_service->run_reactivation_recovery( 50, 5 );
				$is_active = true;
			},
			$registry
		);
		$working_lifecycle->activate();

		$this->assertTrue( $working_lifecycle->is_active() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $expired_commit_slot_id ]['state'] );
		$this->assertSame( 'recovery', $order_log[0]['step'] );
		$this->assertFalse( $order_log[0]['is_active'] );
		$this->assertStringStartsWith( 'schedule:', $order_log[1]['step'] );
		$this->assertTrue( $order_log[1]['is_active'] );
		$this->assertSame(
			'mc_five_minutes',
			$active_events[ MaintenanceJobRegistry::HOOK_CLEANUP ] ?? null
		);
		$this->assertSame(
			'mc_two_minutes',
			$active_events[ MaintenanceJobRegistry::HOOK_RECOVERY ] ?? null
		);
		$this->assertSame(
			'daily',
			$active_events[ MaintenanceJobRegistry::HOOK_INCIDENT_PURGE ] ?? null
		);

		// Deactivation clears all scheduled maintenance hooks.
		$working_lifecycle->deactivate();
		$this->assertFalse( $working_lifecycle->is_active() );
		$this->assertEmpty( $active_events );
		$this->assertContains( MaintenanceJobRegistry::HOOK_CLEANUP, $cleared_hooks );
		$this->assertContains( MaintenanceJobRegistry::HOOK_RECOVERY, $cleared_hooks );
		$this->assertContains( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE, $cleared_hooks );

		// Plugin instantiation and register() remain zero-side-effect while wiring cron hooks and maintenance services.
		global $wpdb;
		$prev_wpdb = $wpdb ?? null;
		$wpdb      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberate null $wpdb check.
		try {
			$plugin = new Plugin(
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://clinic.example/wp-content/plugins/mahan-clinic-booking'
			);
			$plugin->register();

			$this->assertTrue( $plugin->lifecycle()->is_active() );
			$this->assertTrue( $plugin->hooks()->is_registered() );
			$this->assertSame( [], $plugin->routes()->get_routes() );
			$this->assertInstanceOf( MaintenanceJobRegistry::class, $plugin->maintenance_registry() );
			$this->assertInstanceOf( MaintenanceOperationsService::class, $plugin->maintenance_operations() );
			$this->assertNotNull( $plugin->maintenance_registry()->get_job( MaintenanceJobRegistry::HOOK_CLEANUP ) );
			$this->assertNotNull( $plugin->maintenance_registry()->get_job( MaintenanceJobRegistry::HOOK_RECOVERY ) );
			$this->assertNotNull( $plugin->maintenance_registry()->get_job( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE ) );
			$plugin->handle_deactivation();
			$this->assertFalse( $plugin->lifecycle()->is_active() );
		} finally {
			$wpdb = $prev_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore global state.
		}
	}

	/**
	 * Builds RouteRegistry containing AdminCalendarAndIncidentRoutes with AdminMaintenanceController.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn       Fake DB connection.
	 * @param RequestSecurityMiddleware            $security   HTTP security middleware.
	 * @param CapabilityGuard                      $cap_guard  Capability guard.
	 * @param IncidentLogger                       $logger     Incident logger.
	 * @param MaintenanceOperationsService         $operations Maintenance operations service.
	 * @return RouteRegistry
	 */
	private function build_admin_routes_with_maintenance(
		QueryableDatabaseConnectionInterface $conn,
		RequestSecurityMiddleware $security,
		CapabilityGuard $cap_guard,
		IncidentLogger $logger,
		MaintenanceOperationsService $operations
	): RouteRegistry {
		$slot_repo   = new DoctorSlotRepository( $conn );
		$hold_repo   = new SlotHoldRepository( $conn );
		$tx_runner   = new TransactionRunner( $conn );
		$tz_auth     = $this->create_timezone_authority( 'Asia/Tehran' );
		$invalidator = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx_runner );

		$calendar_service = new DoctorCalendarService(
			$conn,
			new DoctorRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$slot_repo,
			$hold_repo,
			$invalidator,
			$tx_runner,
			$cap_guard,
			$tz_auth,
			static function (): int {
				return 77;
			},
			null,
			new CalendarDraftRepository( $conn )
		);

		$draft_service = new CalendarDraftService(
			$conn,
			new CalendarDraftRepository( $conn ),
			$calendar_service,
			new SchedulingSettingsRepository( $conn ),
			$tx_runner,
			$cap_guard,
			$tz_auth
		);

		$needs_review_service = new NeedsReviewIncidentService(
			$conn,
			$tx_runner,
			$slot_repo,
			new DoctorRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$cap_guard,
			$tz_auth,
			$logger
		);

		$registrar = new AdminCalendarAndIncidentRoutes(
			$security,
			new AdminCalendarController( $security, $calendar_service ),
			new AdminCalendarDraftsController( $security, $draft_service ),
			new AdminNeedsReviewController( $security, $needs_review_service ),
			new AdminMaintenanceController( $security, $operations )
		);

		$registry = new RouteRegistry(
			$cap_guard,
			static function (): bool {
				return true;
			}
		);
		$registrar->register_routes( $registry );

		return $registry;
	}

	/**
	 * Dispatches a request through RouteRegistry matching path and method.
	 *
	 * @param RouteRegistry $registry Route registry.
	 * @param string        $method   HTTP method.
	 * @param string        $path     Request path.
	 * @param object        $request  Fake REST request.
	 * @return mixed
	 */
	private function dispatch( RouteRegistry $registry, string $method, string $path, object $request ) {
		foreach ( $registry->get_routes() as $definition ) {
			$methods = is_array( $definition->methods() ) ? $definition->methods() : [ $definition->methods() ];
			if ( ! in_array( strtoupper( $method ), $methods, true ) ) {
				continue;
			}

			$regex = '#^' . $definition->route() . '$#';
			if ( 1 === preg_match( $regex, $path ) ) {
				return $this->dispatch_route( $definition, $request, true );
			}
		}

		$this->fail( sprintf( 'No registered route matched %s %s', $method, $path ) );
	}

	/**
	 * Invokes one RouteDefinition under controlled HTTPS state.
	 *
	 * @param RouteDefinition $definition Route definition.
	 * @param object          $request    Fake REST request.
	 * @param bool            $is_https   Whether HTTPS is active.
	 * @return mixed
	 */
	private function dispatch_route( RouteDefinition $definition, object $request, bool $is_https ) {
		$prev_https = $_SERVER['HTTPS'] ?? null;
		if ( $is_https ) {
			$_SERVER['HTTPS'] = 'on';
		} else {
			unset( $_SERVER['HTTPS'] );
		}

		try {
			$perm = ( $definition->permission_callback() )( $request );
			if ( true !== $perm ) {
				return $perm;
			}

			return ( $definition->callback() )( $request );
		} finally {
			if ( null === $prev_https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $prev_https;
			}
		}
	}

	/**
	 * Builds a WP_REST_Request-compatible request stub.
	 *
	 * @param string                $method      HTTP method.
	 * @param array<string, mixed>  $json_params JSON body params.
	 * @param array<string, string> $url_params  URL route params.
	 * @param array<string, string> $headers     Extra HTTP headers.
	 * @return object
	 */
	private function fake_request( string $method, array $json_params = [], array $url_params = [], array $headers = [] ): object {
		$merged_headers = array_merge(
			[
				'Origin' => self::TEST_ORIGIN,
			],
			$headers
		);

		return new class( $method, $json_params, $url_params, $merged_headers ) {

			/**
			 * HTTP method.
			 *
			 * @var string
			 */
			private string $method;

			/**
			 * JSON payload.
			 *
			 * @var array<string, mixed>
			 */
			private array $json_params;

			/**
			 * Route params.
			 *
			 * @var array<string, string>
			 */
			private array $url_params;

			/**
			 * Headers map.
			 *
			 * @var array<string, string>
			 */
			private array $headers;

			/**
			 * Constructor.
			 *
			 * @param string                $method      HTTP method.
			 * @param array<string, mixed>  $json_params JSON body params.
			 * @param array<string, string> $url_params  Route params.
			 * @param array<string, string> $headers     HTTP headers.
			 */
			public function __construct( string $method, array $json_params, array $url_params, array $headers ) {
				$this->method      = strtoupper( $method );
				$this->json_params = $json_params;
				$this->url_params  = $url_params;
				$this->headers     = $headers;
			}

			/**
			 * Returns HTTP method.
			 *
			 * @return string
			 */
			public function get_method(): string {
				return $this->method;
			}

			/**
			 * Returns JSON payload params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_json_params(): array {
				return $this->json_params;
			}

			/**
			 * Returns route params.
			 *
			 * @return array<string, string>
			 */
			public function get_url_params(): array {
				return $this->url_params;
			}

			/**
			 * Returns query params.
			 *
			 * @return array<string, string>
			 */
			public function get_query_params(): array {
				return [];
			}

			/**
			 * Returns raw body.
			 *
			 * @return string
			 */
			public function get_body(): string {
				return '';
			}

			/**
			 * Returns HTTP headers map.
			 *
			 * @return array<string, string>
			 */
			public function get_headers(): array {
				return $this->headers;
			}

			/**
			 * Returns header value case-insensitively.
			 *
			 * @param string $name Header name.
			 * @return string|null
			 */
			public function get_header( string $name ): ?string {
				foreach ( $this->headers as $key => $val ) {
					if ( 0 === strcasecmp( $key, $name ) ) {
						return $val;
					}
				}

				return null;
			}
		};
	}

	/**
	 * Asserts none of the sensitive substrings appear anywhere in the serialized payload.
	 *
	 * @param mixed    $payload    Serialized payload structure.
	 * @param string[] $substrings Forbidden sensitive substrings.
	 * @return void
	 */
	private function assertNoLeaks( $payload, array $substrings ): void {
		$encoded = function_exists( 'wp_json_encode' )
			? (string) wp_json_encode( $payload )
			: (string) json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fallback in unit test without full WP.

		foreach ( $substrings as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, 'Sensitive value leaked in output: ' . $secret );
		}
	}

	/**
	 * Builds BookingCleanupAndRecoveryService against the fake DB connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn   Fake DB connection.
	 * @param string                               $wp_tz  WordPress timezone string.
	 * @param IncidentLogger|null                  $logger Optional incident logger.
	 * @return BookingCleanupAndRecoveryService
	 */
	private function create_cleanup_service(
		QueryableDatabaseConnectionInterface $conn,
		string $wp_tz,
		?IncidentLogger $logger = null
	): BookingCleanupAndRecoveryService {
		return new BookingCleanupAndRecoveryService(
			$conn,
			new TransactionRunner( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			new HoldContextRepository( $conn ),
			new CalendarDraftRepository( $conn ),
			new BookedTombstoneRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			$logger
		);
	}

	/**
	 * Builds PublicAvailabilityService against the fake DB connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn  Fake DB connection.
	 * @param string                               $wp_tz WordPress timezone string.
	 * @return PublicAvailabilityService
	 */
	private function create_public_availability_service( QueryableDatabaseConnectionInterface $conn, string $wp_tz ): PublicAvailabilityService {
		return new PublicAvailabilityService(
			$conn,
			new DoctorRepository( $conn ),
			new ServiceDoctorAssignmentRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			$this->create_readiness_evaluator( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			new SchedulingMaintenanceStore(
				static function (): bool {
					return false;
				},
				static function (): void {
				}
			)
		);
	}

	/**
	 * Builds SlotHoldService against the fake DB connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn  Fake DB connection.
	 * @param string                               $wp_tz WordPress timezone string.
	 * @return SlotHoldService
	 */
	private function create_hold_service( QueryableDatabaseConnectionInterface $conn, string $wp_tz ): SlotHoldService {
		return new SlotHoldService(
			$conn,
			new TransactionRunner( $conn ),
			new HoldContextRepository( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			new DoctorRepository( $conn ),
			new ServiceDoctorAssignmentRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$this->create_readiness_evaluator( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			new SchedulingMaintenanceStore(
				static function (): bool {
					return false;
				},
				static function (): void {
				}
			)
		);
	}

	/**
	 * Creates IntegrationReadinessEvaluator wired to fake Didar settings & field map.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn Fake DB connection.
	 * @return IntegrationReadinessEvaluator
	 */
	private function create_readiness_evaluator( QueryableDatabaseConnectionInterface $conn ): IntegrationReadinessEvaluator {
		$guard = $this->create_admin_capability_guard( 1 );

		return new IntegrationReadinessEvaluator(
			new DidarSettingsService(
				new DidarSettingsRepository( $conn ),
				new DidarSecretCipher( self::TEST_MASTER_KEY ),
				new TransactionRunner( $conn ),
				$guard
			),
			new DidarFieldMapRepository( $conn ),
			$guard
		);
	}

	/**
	 * Creates TimezoneAuthority returning configured WordPress timezone.
	 *
	 * @param string $wp_tz WordPress timezone string.
	 * @return TimezoneAuthority
	 */
	private function create_timezone_authority( string $wp_tz ): TimezoneAuthority {
		return new TimezoneAuthority(
			new NonSecretConfig(
				static function ( string $option, $default_val = null ) {
					unset( $option );

					return $default_val;
				},
				static function () use ( $wp_tz ): string {
					return $wp_tz;
				}
			)
		);
	}

	/**
	 * Creates authorized admin CapabilityGuard.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return CapabilityGuard
	 */
	private function create_admin_capability_guard( int $user_id ): CapabilityGuard {
		unset( $user_id );

		return new CapabilityGuard(
			static function ( string $cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap;
			},
			static function (): bool {
				return true;
			}
		);
	}

	/**
	 * Seeds enabled Didar config and required fixed field mappings.
	 *
	 * @param object $conn Fake DB connection.
	 * @return void
	 */
	private function seed_ready_didar_config( object $conn ): void {
		$cipher               = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$conn->didar_settings = [
			'settings_id'        => 1,
			'is_enabled'         => 1,
			'base_url'           => 'https://app.didar.me',
			'api_key_ciphertext' => $cipher->encrypt( 'didar-test-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
			'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
			'owner_id'           => 'owner-1',
			'pipeline_id'        => 'pipe-1',
			'stage_id'           => 'stage-1',
			'created_at'         => '2030-01-01 00:00:00.000000',
			'updated_at'         => '2030-01-01 00:00:00.000000',
		];

		$registry = new ApprovedFixedFieldRegistry();
		foreach ( $registry->fixed_definitions() as $def ) {
			$conn->didar_field_map[ $def->local_key() ] = [
				'local_key'     => $def->local_key(),
				'didar_key'     => $def->didar_key(),
				'expected_type' => $def->expected_type(),
				'is_required'   => 1,
				'verified_at'   => '2030-01-01 00:00:00.000000',
				'created_at'    => '2030-01-01 00:00:00.000000',
				'updated_at'    => '2030-01-01 00:00:00.000000',
			];
		}
	}

	/**
	 * Seeds doctor & revision rows.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
	 * @return string 16-byte binary doctor UUID.
	 */
	private function seed_doctor( object $conn, bool $is_active ): string {
		$doctor_id                     = Uuid::generate_v4_binary();
		$conn->doctors[ $doctor_id ]   = [
			'doctor_id'  => $doctor_id,
			'name_fa'    => 'دکتر تست',
			'name_ar'    => 'طبيب اختبار',
			'name_en'    => 'Dr. Maint',
			'is_active'  => $is_active ? 1 : 0,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$conn->revisions[ $doctor_id ] = [
			'doctor_id'           => $doctor_id,
			'revision'            => 1,
			'scheduling_revision' => 1,
			'updated_by_user_id'  => 1,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];

		return $doctor_id;
	}

	/**
	 * Seeds an active service.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
	 * @return string 16-byte binary service UUID.
	 */
	private function seed_service( object $conn, bool $is_active ): string {
		$service_id                    = Uuid::generate_v4_binary();
		$conn->services[ $service_id ] = [
			'service_id'  => $service_id,
			'name_fa'     => 'ویزیت',
			'name_ar'     => 'استشارة',
			'name_en'     => 'Visit',
			'is_active'   => $is_active ? 1 : 0,
			'gender_rule' => 'any',
			'min_age'     => null,
			'max_age'     => null,
			'fields_json' => '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];

		return $service_id;
	}

	/**
	 * Seeds service-doctor assignment.
	 *
	 * @param object $conn       Fake DB connection.
	 * @param string $service_id 16-byte binary service UUID.
	 * @param string $doctor_id  16-byte binary doctor UUID.
	 * @return void
	 */
	private function seed_assignment( object $conn, string $service_id, string $doctor_id ): void {
		$conn->assignments[] = [
			'service_id' => $service_id,
			'doctor_id'  => $doctor_id,
		];
	}

	/**
	 * Seeds hold context row.
	 *
	 * @param object      $conn            Fake DB connection.
	 * @param string      $ctx_hash        32-byte binary context hash.
	 * @param string|null $current_slot_id Optional held slot ID.
	 * @return void
	 */
	private function seed_context( object $conn, string $ctx_hash, ?string $current_slot_id ): void {
		$conn->contexts[ $ctx_hash ] = [
			'context_hash'    => $ctx_hash,
			'current_slot_id' => $current_slot_id,
			'created_at'      => '2030-01-15 04:00:00.000000',
			'updated_at'      => '2030-01-15 04:00:00.000000',
		];
	}

	/**
	 * Seeds slot projected from clinic-local date/time.
	 *
	 * @param object       $conn          Fake DB connection.
	 * @param string       $doctor_id     16-byte binary doctor UUID.
	 * @param string       $local_date    YYYY-MM-DD date.
	 * @param string       $local_time    HH:mm:ss local start time.
	 * @param int          $duration_min  Duration minutes.
	 * @param DateTimeZone $tz            Clinic timezone.
	 * @param string       $state         Slot state.
	 * @param bool         $enabled       Enabled flag.
	 * @param string|null  $commit_hash   Optional commit token hash.
	 * @param string|null  $commit_start  Optional commit start timestamp.
	 * @param string|null  $commit_expiry Optional commit expiry timestamp.
	 * @return string 16-byte binary slot UUID.
	 */
	private function seed_slot(
		object $conn,
		string $doctor_id,
		string $local_date,
		string $local_time,
		int $duration_min,
		DateTimeZone $tz,
		string $state,
		bool $enabled,
		?string $commit_hash = null,
		?string $commit_start = null,
		?string $commit_expiry = null
	): string {
		$slot_id   = Uuid::generate_v4_binary();
		$start_utc = LocalDateTimeProjector::resolve_local_to_utc( $local_date, $local_time, $tz )->utc_instant();
		$end_utc   = $start_utc->modify( '+' . $duration_min . ' minutes' );

		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => $local_date,
			'local_start_time'  => $local_time,
			'starts_at_utc'     => InstantCodec::format_db_utc( $start_utc ),
			'ends_at_utc'       => InstantCodec::format_db_utc( $end_utc ),
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => $commit_hash,
			'commit_started_at' => $commit_start,
			'commit_expires_at' => $commit_expiry,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Seeds tombstone row.
	 *
	 * @param object $conn           Fake DB connection.
	 * @param string $tombstone_id   16-byte binary tombstone UUID.
	 * @param string $doctor_id      16-byte binary doctor UUID.
	 * @param string $starts_at_utc  UTC start timestamp.
	 * @param string $ends_at_utc    UTC end timestamp.
	 * @param string $terminal_state Terminal state.
	 * @return void
	 */
	private function seed_tombstone(
		object $conn,
		string $tombstone_id,
		string $doctor_id,
		string $starts_at_utc,
		string $ends_at_utc,
		string $terminal_state
	): void {
		$conn->tombstones[ $tombstone_id ] = [
			'tombstone_id'    => $tombstone_id,
			'slot_id'         => Uuid::generate_v4_binary(),
			'doctor_id'       => $doctor_id,
			'service_id'      => null,
			'doctor_name_fa'  => 'دکتر',
			'doctor_name_ar'  => 'طبيب',
			'doctor_name_en'  => 'Dr',
			'service_name_fa' => null,
			'service_name_ar' => null,
			'service_name_en' => null,
			'starts_at_utc'   => $starts_at_utc,
			'ends_at_utc'     => $ends_at_utc,
			'terminal_state'  => $terminal_state,
			'created_at'      => '2030-01-01 00:00:00.000000',
		];
	}

	/**
	 * Creates an in-memory queryable DB fake supporting cleanup, recovery, availability, and hold operations.
	 *
	 * @param string $initial_utc_now Initial simulated DB UTC_TIMESTAMP(6).
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_maintenance_db_fake( string $initial_utc_now ): QueryableDatabaseConnectionInterface {
		return new class( $initial_utc_now ) implements QueryableDatabaseConnectionInterface {

			/**
			 * Simulated DB UTC_TIMESTAMP(6).
			 *
			 * @var string
			 */
			public string $utc_now;

			/**
			 * Simulated session timezone.
			 *
			 * @var string
			 */
			public string $session_tz = '+00:00';

			/**
			 * Didar settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field map rows.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_field_map = [];

			/**
			 * Scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Doctors keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Calendar revisions keyed by binary doctor ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Services keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Service-doctor assignments.
			 *
			 * @var array<int, array<string, string>>
			 */
			public array $assignments = [];

			/**
			 * Doctor slots keyed by binary slot ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Hold rows keyed by binary slot ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Hold context rows keyed by binary context hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $contexts = [];

			/**
			 * Draft rows keyed by binary draft ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Tombstone rows keyed by binary tombstone ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $tombstones = [];

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Simulated DB UTC timestamp.
			 */
			public function __construct( string $utc_now ) {
				$this->utc_now = $utc_now;
			}

			/**
			 * Executes non-parameterized SQL commands.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';
				}

				return true;
			}

			/**
			 * Returns scalar query result.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return $this->session_tz;
				}

				if ( false !== strpos( $sql, 'UTC_TIMESTAMP' ) ) {
					return $this->utc_now;
				}

				return null;
			}

			/**
			 * Toggles DB error suppression.
			 *
			 * @param bool $suppress Suppression flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $suppress;
			}

			/**
			 * Executes parameterized DML statements.
			 *
			 * @param string       $sql    SQL statement.
			 * @param array<mixed> $params Bound params.
			 * @return int
			 * @throws DatabaseQueryException On duplicate slot hold insert.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_hold_contexts`' ) ) {
					$ctx_hash = (string) $params[0];
					if ( ! isset( $this->contexts[ $ctx_hash ] ) ) {
						$this->contexts[ $ctx_hash ] = [
							'context_hash'    => $ctx_hash,
							'current_slot_id' => null,
							'created_at'      => $this->utc_now,
							'updated_at'      => $this->utc_now,
						];

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_hold_contexts` SET `current_slot_id` = ?' ) ) {
					$new_slot_id = $params[0];
					$updated_at  = (string) $params[1];
					$ctx_hash    = (string) $params[2];
					if ( ! isset( $this->contexts[ $ctx_hash ] ) ) {
						return 0;
					}
					$this->contexts[ $ctx_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $ctx_hash ]['updated_at']      = $updated_at;

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_hold_contexts` WHERE `context_hash` IN' ) ) {
					$held = [];
					foreach ( $this->holds as $hold ) {
						$held[ $hold['context_hash'] ] = true;
					}
					$deleted = 0;
					foreach ( $params as $ctx_hash ) {
						$key = (string) $ctx_hash;
						if ( isset( $this->contexts[ $key ] ) && ! isset( $held[ $key ] ) ) {
							unset( $this->contexts[ $key ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					$slot_id   = (string) $params[0];
					$ctx_hash  = (string) $params[1];
					$tok_hash  = (string) $params[2];
					$issued    = (string) $params[3];
					$base_time = (string) $params[4];
					$minutes   = (int) $params[5];
					if ( isset( $this->holds[ $slot_id ] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fake duplicate key.
						throw new DatabaseQueryException( 'Duplicate entry', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
					}
					$expires_dt              = InstantCodec::parse_db_utc( $base_time )->modify( '+' . $minutes . ' minutes' );
					$this->holds[ $slot_id ] = [
						'slot_id'         => $slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => InstantCodec::format_db_utc( $expires_dt ),
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds` WHERE `slot_id` = ? AND `context_hash` = ? AND `expires_at` <= ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$now_str  = (string) $params[2];
					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && $this->holds[ $slot_id ]['expires_at'] <= $now_str ) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'AND `commit_expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$new_state = (string) $params[0];
					$slot_id   = (string) $params[1];
					$req_state = (string) $params[2];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| null === $this->slots[ $slot_id ]['commit_expires_at']
						|| $this->slots[ $slot_id ]['commit_expires_at'] > $this->utc_now
					) {
						return 0;
					}
					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `slot_id` = ? AND `ends_at_utc` <= UTC_TIMESTAMP(6) AND `state` <> ?' ) ) {
					$slot_id        = (string) $params[0];
					$excluded_state = (string) $params[1];
					if ( isset( $this->slots[ $slot_id ] ) && $this->slots[ $slot_id ]['ends_at_utc'] <= $this->utc_now && $this->slots[ $slot_id ]['state'] !== $excluded_state ) {
						unset( $this->slots[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$matches = [];
					foreach ( $this->drafts as $id => $row ) {
						if ( $row['expires_at'] <= $this->utc_now ) {
							$matches[ $id ] = $row['expires_at'];
						}
					}
					asort( $matches, SORT_STRING );
					$deleted = 0;
					foreach ( array_keys( $matches ) as $id ) {
						if ( $deleted >= $limit ) {
							break;
						}
						unset( $this->drafts[ $id ] );
						++$deleted;
					}

					return $deleted;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_booked_tombstones` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$matches = [];
					foreach ( $this->tombstones as $id => $row ) {
						if ( $row['ends_at_utc'] <= $this->utc_now ) {
							$matches[ $id ] = $row['ends_at_utc'];
						}
					}
					asort( $matches, SORT_STRING );
					$deleted = 0;
					foreach ( array_keys( $matches ) as $id ) {
						if ( $deleted >= $limit ) {
							break;
						}
						unset( $this->tombstones[ $id ] );
						++$deleted;
					}

					return $deleted;
				}

				return 0;
			}

			/**
			 * Executes SELECT and FOR UPDATE queries.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Bound params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map`' ) ) {
					return array_values( $this->didar_field_map );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` = ? FOR UPDATE' ) ) {
					$ctx_hash = (string) $params[0];

					return isset( $this->contexts[ $ctx_hash ] ) ? [ $this->contexts[ $ctx_hash ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` c WHERE NOT EXISTS' ) ) {
					$limit = (int) $params[0];
					$held  = [];
					foreach ( $this->holds as $hold ) {
						$held[ $hold['context_hash'] ] = true;
					}
					$rows = [];
					foreach ( $this->contexts as $ctx ) {
						if ( ! isset( $held[ $ctx['context_hash'] ] ) ) {
							$rows[] = [
								'context_hash' => $ctx['context_hash'],
								'updated_at'   => $ctx['updated_at'],
							];
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['updated_at'], $b['updated_at'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['context_hash'], $b['context_hash'] );
						}
					);

					return array_slice( $rows, 0, $limit );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$rows = [];
					foreach ( $params as $ctx_hash ) {
						if ( isset( $this->contexts[ (string) $ctx_hash ] ) ) {
							$rows[] = $this->contexts[ (string) $ctx_hash ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$rows = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->slots[ (string) $slot_id ] ) ) {
							$rows[] = $this->slots[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `state` = ? AND `commit_expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$state = (string) $params[0];
					$limit = (int) $params[1];
					$rows  = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['state'] === $state && null !== $slot['commit_expires_at'] && $slot['commit_expires_at'] <= $this->utc_now ) {
							$rows[] = $slot;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							return strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice( $rows, 0, $limit );
				}

				if ( false !== strpos( $sql, 'SELECT `slot_id` FROM `wp_mc_doctor_slots` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6)' ) ) {
					$limit = (int) $params[0];
					$rows  = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['ends_at_utc'] <= $this->utc_now ) {
							$rows[] = $slot;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['ends_at_utc'], $b['ends_at_utc'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice(
						array_map(
							static function ( array $s ): array {
								return [ 'slot_id' => $s['slot_id'] ];
							},
							$rows
						),
						0,
						$limit
					);
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ?' ) ) {
					$doc_id = (string) $params[0];
					$start  = (string) $params[1];
					$end    = (string) $params[2];
					$rows   = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['doctor_id'] !== $doc_id || $slot['local_date'] < $start || $slot['local_date'] > $end ) {
							continue;
						}
						if ( false !== strpos( $sql, 'AND `enabled` = 1' ) ) {
							if ( 1 !== (int) $slot['enabled'] || $slot['state'] !== (string) $params[3] || $slot['starts_at_utc'] <= (string) $params[4] ) {
								continue;
							}
						}
						$rows[] = $slot;
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->slots[ $slot_id ] ) ? [ $this->slots[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT `slot_id` FROM `wp_mc_slot_holds` WHERE `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$limit = (int) $params[0];
					$rows  = [];
					foreach ( $this->holds as $hold ) {
						if ( $hold['expires_at'] <= $this->utc_now ) {
							$rows[] = $hold;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['expires_at'], $b['expires_at'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice(
						array_map(
							static function ( array $h ): array {
								return [ 'slot_id' => $h['slot_id'] ];
							},
							$rows
						),
						0,
						$limit
					);
				}

				if ( false !== strpos( $sql, 'SELECT `context_hash` FROM `wp_mc_slot_holds` WHERE `context_hash` IN' ) ) {
					$wanted = array_flip( array_map( 'strval', $params ) );
					$rows   = [];
					foreach ( $this->holds as $hold ) {
						if ( isset( $wanted[ $hold['context_hash'] ] ) ) {
							$rows[] = [ 'context_hash' => $hold['context_hash'] ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$rows = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ (string) $slot_id ] ) ) {
							$rows[] = $this->holds[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'AND `expires_at` > ?' ) ) {
					$utc_now = (string) end( $params );
					$ids     = array_slice( $params, 0, count( $params ) - 1 );
					$rows    = [];
					foreach ( $ids as $slot_id ) {
						if ( isset( $this->holds[ (string) $slot_id ] ) && $this->holds[ (string) $slot_id ]['expires_at'] > $utc_now ) {
							$rows[] = [ 'slot_id' => $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->holds[ $slot_id ] ) ? [ $this->holds[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$doc_id = (string) $params[0];

					return isset( $this->doctors[ $doc_id ] ) ? [ $this->doctors[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$doc_id = (string) $params[0];

					return isset( $this->revisions[ $doc_id ] ) ? [ $this->revisions[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) ) {
					$svc_id = (string) $params[0];
					$doc_id = (string) $params[1];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $svc_id && $pair['doctor_id'] === $doc_id ) {
							return [ [ 'doctor_id' => $doc_id ] ];
						}
					}

					return [];
				}

				return [];
			}
		};
	}
}
