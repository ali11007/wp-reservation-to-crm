<?php
/**
 * Unit tests for exact hold release and end-to-end domain invalidation wiring (TEST H6-H8 / IMP-023).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Slots\SlotHoldReleaseResult;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies TEST H6-H8, cancel/change release, stale-token safety, and wired invalidation across global, calendar, and catalog operations.
 */
final class HoldReleaseAndInvalidationTest extends TestCase {

	/**
	 * Deterministic cipher master key for readiness fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-key-for-imp-023-wiring';

	/**
	 * Deterministic HMAC secret for context hashing.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-023-wiring';

	/**
	 * Verifies TEST H6 (stale release after replacement), explicit cancel/change release, and slot+context+token match enforcement.
	 */
	public function test_h6_stale_release_and_explicit_cancel_and_change_releases(): void {
		$utc_now = '2030-01-15 06:00:00.000000';
		$conn    = $this->create_full_domain_db_fake( $utc_now );
		$domain  = $this->create_domain_services( $conn, true, 'Asia/Tehran', $utc_now );

		$this->seed_ready_didar_config( $conn );
		$domain->scheduling_settings()->save_global_grid( 30, '09:00', '11:00', true );

		$service = $domain->services()->create(
			[
				'fa' => 'ویزیت',
				'ar' => 'زيارة',
				'en' => 'Visit',
			],
			true
		);
		$doctor  = $domain->doctors()->create(
			[
				'fa' => 'دکتر الف',
				'ar' => 'د. أ',
				'en' => 'Dr. A',
			],
			true
		);
		$domain->assignments()->assign( $service->service_id(), $doctor->doctor_id() );

		$cal = $domain->doctor_calendar()->load_calendar( $doctor->doctor_id() );
		$domain->doctor_calendar()->save_calendar(
			$doctor->doctor_id(),
			[
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:00',
					'enabled'    => true,
				],
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:30',
					'enabled'    => true,
				],
			],
			$cal->revision(),
			$cal->scheduling_revision()
		);

		$grid   = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $service->service_id() );
		$slot_s = $grid->find_slot( '2030-01-16', '09:00' )->slot_id();
		$slot_t = $grid->find_slot( '2030-01-16', '09:30' )->slot_id();
		$this->assertNotNull( $slot_s );
		$this->assertNotNull( $slot_t );

		$ctx_a = $this->make_context( 'visitor-a' );
		$ctx_b = $this->make_context( 'visitor-b' );

		// 1. A acquires S (token a1), then replaces S -> T (token a2).
		$hold_a1 = $domain->slot_holds()->acquire_hold( $slot_s, $doctor->doctor_id(), $ctx_a, null, $service->service_id() );
		$hold_a2 = $domain->slot_holds()->acquire_hold( $slot_t, $doctor->doctor_id(), $ctx_a, $hold_a1->hold_token(), $service->service_id() );
		$this->assertTrue( $hold_a2->is_replaced() );

		// 2. TEST H6: Send stale release with old slot S and old token a1 -> 0 rows deleted, T hold with a2 remains intact!
		$conn->lock_log = [];
		$stale_release  = $domain->slot_holds()->release_for_cancel( $slot_s, $ctx_a, $hold_a1->hold_token() );
		$this->assertFalse( $stale_release->is_released() );
		$this->assertSame( $slot_s, $stale_release->slot_id() );
		$this->assertSame( [ 'hold_context', 'doctor_slots', 'slot_holds' ], $conn->lock_log );

		$slot_t_bin = Uuid::to_binary( $slot_t );
		$this->assertArrayHasKey( $slot_t_bin, $conn->holds );
		$this->assertTrue( Crypto::verify_token_hash( $hold_a2->hold_token(), (string) $conn->holds[ $slot_t_bin ]['hold_token_hash'] ) );
		$this->assertSame( $slot_t_bin, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		// 3. Wrong token or wrong context cannot release T.
		$this->assertFalse( $domain->slot_holds()->release_for_cancel( $slot_t, $ctx_a, 'wrong-token' )->is_released() );
		$this->assertFalse( $domain->slot_holds()->release_for_cancel( $slot_t, $ctx_b, $hold_a2->hold_token() )->is_released() );
		$this->assertArrayHasKey( $slot_t_bin, $conn->holds );

		// 4. Explicit change release (e.g. changing service/doctor/date) removes T hold & clears pointer so B can immediately acquire T.
		$change_release = $domain->slot_holds()->release_for_change(
			$slot_t,
			$ctx_a,
			$hold_a2->hold_token(),
			SlotHoldReleaseResult::REASON_CHANGE_DOCTOR
		);
		$this->assertTrue( $change_release->is_released() );
		$this->assertSame( SlotHoldReleaseResult::REASON_CHANGE_DOCTOR, $change_release->reason() );
		$this->assertArrayNotHasKey( $slot_t_bin, $conn->holds );
		$this->assertNull( $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		$hold_b = $domain->slot_holds()->acquire_hold( $slot_t, $doctor->doctor_id(), $ctx_b, null, $service->service_id() );
		$this->assertSame( $slot_t, $hold_b->slot_id() );

		// 5. Explicit cancel release frees T again.
		$cancel_release = $domain->slot_holds()->release_for_cancel( $slot_t, $ctx_b, $hold_b->hold_token() );
		$this->assertTrue( $cancel_release->is_released() );
		$this->assertSame( SlotHoldReleaseResult::REASON_CANCEL, $cancel_release->reason() );
		$this->assertArrayNotHasKey( $slot_t_bin, $conn->holds );
	}

	/**
	 * Verifies TEST H7: calendar-save disablement invalidates A's hold atomically without locking HoldContexts, leaving S unavailable.
	 */
	public function test_h7_calendar_save_disable_invalidates_hold_without_context_lock(): void {
		$utc_now = '2030-01-15 06:00:00.000000';
		$conn    = $this->create_full_domain_db_fake( $utc_now );
		$domain  = $this->create_domain_services( $conn, true, 'Asia/Tehran', $utc_now );

		$this->seed_ready_didar_config( $conn );
		$domain->scheduling_settings()->save_global_grid( 30, '09:00', '10:00', true );

		$service = $domain->services()->create(
			[
				'fa' => 'ویزیت',
				'ar' => 'زيارة',
				'en' => 'Visit',
			],
			true
		);
		$doctor  = $domain->doctors()->create(
			[
				'fa' => 'دکتر ب',
				'ar' => 'د. ب',
				'en' => 'Dr. B',
			],
			true
		);
		$domain->assignments()->assign( $service->service_id(), $doctor->doctor_id() );

		$cal = $domain->doctor_calendar()->load_calendar( $doctor->doctor_id() );
		$domain->doctor_calendar()->save_calendar(
			$doctor->doctor_id(),
			[
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:00',
					'enabled'    => true,
				],
			],
			$cal->revision(),
			$cal->scheduling_revision()
		);

		$grid   = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $service->service_id() );
		$slot_s = $grid->find_slot( '2030-01-16', '09:00' )->slot_id();
		$ctx_a  = $this->make_context( 'visitor-h7' );
		$hold_a = $domain->slot_holds()->acquire_hold( $slot_s, $doctor->doctor_id(), $ctx_a, null, $service->service_id() );

		// Admin disables S via complete-grid calendar save.
		$conn->lock_log = [];
		$loaded         = $domain->doctor_calendar()->load_calendar( $doctor->doctor_id() );
		$saved          = $domain->doctor_calendar()->save_calendar(
			$doctor->doctor_id(),
			[],
			$loaded->revision(),
			$loaded->scheduling_revision()
		);

		$this->assertTrue( $saved->changed() );
		$this->assertSame( 1, $saved->invalidation()->holds_deleted_count() );
		$this->assertArrayNotHasKey( Uuid::to_binary( $slot_s ), $conn->holds );
		$this->assertSame( SlotState::UNAVAILABLE, $conn->slots[ Uuid::to_binary( $slot_s ) ]['state'] );
		$this->assertSame( 0, (int) $conn->slots[ Uuid::to_binary( $slot_s ) ]['enabled'] );
		$this->assertNotContains( 'hold_context', $conn->lock_log );

		// Public availability now shows S disabled, and stale release/reuse of a1 fails.
		$public_after = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $service->service_id() );
		$this->assertFalse( $public_after->find_slot( '2030-01-16', '09:00' )->is_selectable() );
		$this->assertFalse( $domain->slot_holds()->release_for_cancel( $slot_s, $ctx_a, $hold_a->hold_token() )->is_released() );
	}

	/**
	 * Verifies TEST H8: global grid change removes holds atomically, preserves booked day rule, bumps revisions, and disables public S.
	 */
	public function test_h8_global_grid_change_invalidates_holds_applies_booked_day_rule_and_bumps_revisions(): void {
		$utc_now = '2030-01-15 06:00:00.000000';
		$conn    = $this->create_full_domain_db_fake( $utc_now );
		$domain  = $this->create_domain_services( $conn, true, 'Asia/Tehran', $utc_now );

		$this->seed_ready_didar_config( $conn );
		$domain->scheduling_settings()->save_global_grid( 30, '09:00', '11:00', true );

		$service = $domain->services()->create(
			[
				'fa' => 'ویزیت',
				'ar' => 'زيارة',
				'en' => 'Visit',
			],
			true
		);
		$doctor  = $domain->doctors()->create(
			[
				'fa' => 'دکتر ج',
				'ar' => 'د. ج',
				'en' => 'Dr. C',
			],
			true
		);
		$domain->assignments()->assign( $service->service_id(), $doctor->doctor_id() );

		$cal = $domain->doctor_calendar()->load_calendar( $doctor->doctor_id() );
		$domain->doctor_calendar()->save_calendar(
			$doctor->doctor_id(),
			[
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:00',
					'enabled'    => true,
				],
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:30',
					'enabled'    => true,
				],
				[
					'local_date' => '2030-01-17',
					'local_time' => '09:00',
					'enabled'    => true,
				],
			],
			$cal->revision(),
			$cal->scheduling_revision()
		);

		$grid         = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $service->service_id() );
		$slot_s_held  = $grid->find_slot( '2030-01-16', '09:00' )->slot_id();
		$slot_booked  = $grid->find_slot( '2030-01-16', '09:30' )->slot_id();
		$slot_clear   = $grid->find_slot( '2030-01-17', '09:00' )->slot_id();
		$booked_bin   = Uuid::to_binary( $slot_booked );
		$held_bin     = Uuid::to_binary( $slot_s_held );
		$clear_bin    = Uuid::to_binary( $slot_clear );
		$doc_rev_pre  = $conn->revisions[ $doctor->doctor_id_binary() ]['revision'];
		$glob_rev_pre = $conn->scheduling_settings['revision'];

		// Simulate confirmed booked slot on 2030-01-16 09:30 and active holds on 09:00 (booked day) + 2030-01-17 09:00 (clearable day).
		$conn->slots[ $booked_bin ]['state'] = SlotState::BOOKED;
		$ctx_a                               = $this->make_context( 'visitor-h8-a' );
		$ctx_b                               = $this->make_context( 'visitor-h8-b' );
		$domain->slot_holds()->acquire_hold( $slot_s_held, $doctor->doctor_id(), $ctx_a, null, $service->service_id() );
		$domain->slot_holds()->acquire_hold( $slot_clear, $doctor->doctor_id(), $ctx_b, null, $service->service_id() );

		// Apply global grid change (30m -> 60m) with confirmation.
		$conn->lock_log = [];
		$save_result    = $domain->scheduling_settings()->save_global_grid( 60, '09:00', '11:00', true, $glob_rev_pre );
		$this->assertTrue( $save_result->changed() );
		$this->assertSame( 2, $save_result->invalidation()->holds_deleted_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertNotContains( 'hold_context', $conn->lock_log );

		// Booked slot stays booked; remaining slot on booked day becomes unavailable; clearable day slot is deleted.
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $booked_bin ]['state'] );
		$this->assertSame( SlotState::UNAVAILABLE, $conn->slots[ $held_bin ]['state'] );
		$this->assertArrayNotHasKey( $clear_bin, $conn->slots );

		// Global and affected doctor revisions incremented once.
		$this->assertSame( $glob_rev_pre + 1, $conn->scheduling_settings['revision'] );
		$this->assertSame( $doc_rev_pre + 1, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );
		$this->assertSame( $glob_rev_pre + 1, $conn->revisions[ $doctor->doctor_id_binary() ]['scheduling_revision'] );

		// Public availability shows S disabled under the new 60-minute grid.
		$public_after = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $service->service_id() );
		$this->assertSame( 60, $public_after->duration_minutes() );
		$this->assertFalse( $public_after->find_slot( '2030-01-16', '09:00' )->is_selectable() );
		$this->assertFalse( $public_after->find_slot( '2030-01-17', '09:00' )->is_selectable() );
	}

	/**
	 * Verifies wired catalog-impact operations (assignment removal, service deactivation, doctor deactivation) invalidate holds atomically without reversing lock order.
	 */
	public function test_catalog_impact_assignment_and_deactivation_remove_holds_preserving_lock_order(): void {
		$utc_now = '2030-01-15 06:00:00.000000';
		$conn    = $this->create_full_domain_db_fake( $utc_now );
		$domain  = $this->create_domain_services( $conn, true, 'Asia/Tehran', $utc_now );

		$this->seed_ready_didar_config( $conn );
		$domain->scheduling_settings()->save_global_grid( 30, '09:00', '10:00', true );

		$svc_1  = $domain->services()->create(
			[
				'fa' => 'پوست',
				'ar' => 'جلدية',
				'en' => 'Dermatology',
			],
			true
		);
		$svc_2  = $domain->services()->create(
			[
				'fa' => 'زیبایی',
				'ar' => 'تجميل',
				'en' => 'Aesthetics',
			],
			true
		);
		$doctor = $domain->doctors()->create(
			[
				'fa' => 'دکتر د',
				'ar' => 'د. د',
				'en' => 'Dr. D',
			],
			true
		);
		$domain->assignments()->assign( $svc_1->service_id(), $doctor->doctor_id() );
		$domain->assignments()->assign( $svc_2->service_id(), $doctor->doctor_id() );

		$cal = $domain->doctor_calendar()->load_calendar( $doctor->doctor_id() );
		$domain->doctor_calendar()->save_calendar(
			$doctor->doctor_id(),
			[
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:00',
					'enabled'    => true,
				],
			],
			$cal->revision(),
			$cal->scheduling_revision()
		);

		$grid   = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $svc_1->service_id() );
		$slot_s = $grid->find_slot( '2030-01-16', '09:00' )->slot_id();
		$ctx_a  = $this->make_context( 'visitor-cat-a' );

		// 1. Assignment removal invalidates hold on S without deleting S, keeps svc_2 eligible.
		$domain->slot_holds()->acquire_hold( $slot_s, $doctor->doctor_id(), $ctx_a, null, $svc_1->service_id() );
		$conn->lock_log = [];
		$assign_res     = $domain->catalog_impact()->remove_assignment( $svc_1->service_id(), $doctor->doctor_id(), true );
		$this->assertSame( 1, $assign_res->holds_invalidated_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertNotContains( 'hold_context', $conn->lock_log );

		// S is selectable under svc_2 now, and visitor can re-acquire it.
		$grid_svc2 = $domain->public_availability()->get_doctor_availability( $doctor->doctor_id(), $svc_2->service_id() );
		$this->assertTrue( $grid_svc2->find_slot( '2030-01-16', '09:00' )->is_selectable() );

		// 2. Service deactivation invalidates hold on S.
		$domain->slot_holds()->acquire_hold( $slot_s, $doctor->doctor_id(), $ctx_a, null, $svc_2->service_id() );
		$conn->lock_log = [];
		$svc_deact_res  = $domain->catalog_impact()->deactivate_service( $svc_2->service_id(), true );
		$this->assertSame( 1, $svc_deact_res->holds_invalidated_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertNotContains( 'hold_context', $conn->lock_log );

		// 3. Re-enable svc_2, re-acquire S, then doctor deactivation invalidates hold on S.
		$domain->services()->update( $svc_2->service_id(), $svc_2->names()->to_array(), true, $svc_2->gender_rule(), $svc_2->min_age(), $svc_2->max_age() );
		$domain->slot_holds()->acquire_hold( $slot_s, $doctor->doctor_id(), $ctx_a, null, $svc_2->service_id() );
		$conn->lock_log = [];
		$doc_deact_res  = $domain->catalog_impact()->deactivate_doctor( $doctor->doctor_id(), true );
		$this->assertSame( 1, $doc_deact_res->holds_invalidated_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertNotContains( 'hold_context', $conn->lock_log );
		$this->assertArrayHasKey( Uuid::to_binary( $slot_s ), $conn->slots );
	}

	/**
	 * Builds wired BookingDomainServices backed by the in-memory DB fake.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn        Fake DB connection.
	 * @param bool                                 $is_admin    Admin capability flag.
	 * @param string                               $wp_timezone WordPress site timezone string.
	 * @param string                               $utc_now     Authoritative UTC now string.
	 * @return BookingDomainServices
	 */
	private function create_domain_services(
		QueryableDatabaseConnectionInterface $conn,
		bool $is_admin,
		string $wp_timezone,
		string $utc_now
	): BookingDomainServices {
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => $wp_timezone,
			'wp_'
		);

		$utc_dt = InstantCodec::parse_db_utc( $utc_now );

		return new BookingDomainServices(
			$conn,
			new CapabilityGuard(
				static fn (): bool => $is_admin,
				static fn (): bool => $is_admin
			),
			$config,
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			new SchedulingMaintenanceStore( static fn ( string $name, $default_value ) => $default_value ),
			static fn (): int => 42,
			static fn (): DateTimeImmutable => $utc_dt
		);
	}

	/**
	 * Builds a FormContext with HMAC-SHA256 derived BINARY(32) context_hash.
	 *
	 * @param string $raw_cookie Raw opaque context secret.
	 * @return FormContext
	 */
	private function make_context( string $raw_cookie ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $raw_cookie, self::TEST_HMAC_SECRET ), false );
	}

	/**
	 * Seeds enabled Didar settings and all 11 required fixed field maps.
	 *
	 * @param object $conn Fake DB connection.
	 * @return void
	 */
	private function seed_ready_didar_config( object $conn ): void {
		$cipher = new DidarSecretCipher( self::TEST_MASTER_KEY );

		$conn->didar_settings = [
			'settings_id'        => 1,
			'is_enabled'         => 1,
			'base_url'           => 'https://app.didar.me',
			'api_key_ciphertext' => $cipher->encrypt( 'secret-api-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
			'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
			'owner_id'           => 'owner-01',
			'pipeline_id'        => 'pipe-01',
			'stage_id'           => 'stage-01',
			'created_at'         => '2030-01-01 00:00:00.000000',
			'updated_at'         => '2030-01-01 00:00:00.000000',
		];

		$registry              = new ApprovedFixedFieldRegistry();
		$conn->didar_field_map = [];
		foreach ( $registry->fixed_definitions() as $definition ) {
			$conn->didar_field_map[ $definition->local_key() ] = [
				'local_key'     => $definition->local_key(),
				'didar_key'     => $definition->didar_key(),
				'expected_type' => $definition->expected_type(),
				'is_required'   => 1,
				'verified_at'   => '2030-01-01 00:00:00.000000',
				'created_at'    => '2030-01-01 00:00:00.000000',
				'updated_at'    => '2030-01-01 00:00:00.000000',
			];
		}
	}

	/**
	 * Creates a full-domain in-memory transactional DB fake supporting catalog, scheduling, availability, holds, and lock-order logging.
	 *
	 * @param string $utc_now Simulated DB UTC_TIMESTAMP(6) instant.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_full_domain_db_fake( string $utc_now ): QueryableDatabaseConnectionInterface {
		return new class( $utc_now ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Simulated DB UTC clock.
			 *
			 * @var string
			 */
			public string $utc_now;

			/**
			 * Session timezone.
			 *
			 * @var string
			 */
			private string $session_tz = '+00:00';

			/**
			 * Global scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Doctors keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Services keyed by binary service_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Assignments list.
			 *
			 * @var array<int, array{service_id:string,doctor_id:string,created_at:string,updated_at:string}>
			 */
			public array $assignments = [];

			/**
			 * Calendar revisions keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Slots keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Hold contexts keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $contexts = [];

			/**
			 * Slot holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Calendar drafts keyed by binary draft_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Didar settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field maps keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_field_map = [];

			/**
			 * Recorded FOR UPDATE lock sequence.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Transaction rollback snapshot.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Simulated DB UTC clock.
			 */
			public function __construct( string $utc_now ) {
				$this->utc_now = $utc_now;
			}

			/**
			 * Executes raw transaction control statements.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'scheduling_settings' => $this->scheduling_settings,
						'doctors'             => $this->doctors,
						'services'            => $this->services,
						'assignments'         => $this->assignments,
						'revisions'           => $this->revisions,
						'slots'               => $this->slots,
						'contexts'            => $this->contexts,
						'holds'               => $this->holds,
						'drafts'              => $this->drafts,
					];

					return true;
				}

				if ( 'COMMIT' === $sql ) {
					$this->snapshot = null;

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->scheduling_settings = $this->snapshot['scheduling_settings'];
						$this->doctors             = $this->snapshot['doctors'];
						$this->services            = $this->snapshot['services'];
						$this->assignments         = $this->snapshot['assignments'];
						$this->revisions           = $this->snapshot['revisions'];
						$this->slots               = $this->snapshot['slots'];
						$this->contexts            = $this->snapshot['contexts'];
						$this->holds               = $this->snapshot['holds'];
						$this->drafts              = $this->snapshot['drafts'];
						$this->snapshot            = null;
					}

					return true;
				}

				return true;
			}

			/**
			 * Toggles error suppression.
			 *
			 * @param bool $suppress Suppress flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Returns scalar database values.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( 'SELECT @@session.time_zone' === $sql ) {
					return $this->session_tz;
				}

				if ( 'SELECT UTC_TIMESTAMP(6)' === $sql ) {
					return $this->utc_now;
				}

				return null;
			}

			/**
			 * Executes parameterized DML statements across all domain tables.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 * @throws DatabaseQueryException On duplicate key constraints.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				// Global scheduling settings.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_scheduling_settings`' ) ) {
					$this->scheduling_settings = [
						'settings_id'      => (int) $params[0],
						'duration_minutes' => (int) $params[1],
						'day_start'        => (string) $params[2],
						'day_end'          => (string) $params[3],
						'site_timezone'    => (string) $params[4],
						'revision'         => 1,
						'created_at'       => $this->utc_now,
						'updated_at'       => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_scheduling_settings` SET `duration_minutes` = ?' ) ) {
					if ( null === $this->scheduling_settings ) {
						return 0;
					}
					$this->scheduling_settings['duration_minutes'] = (int) $params[0];
					$this->scheduling_settings['day_start']        = (string) $params[1];
					$this->scheduling_settings['day_end']          = (string) $params[2];
					++$this->scheduling_settings['revision'];
					$this->scheduling_settings['updated_at'] = $this->utc_now;

					return 1;
				}

				// Doctors & revisions.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctors`' ) ) {
					$id                   = (string) $params[0];
					$this->doctors[ $id ] = [
						'doctor_id'    => $id,
						'name_fa'      => (string) $params[1],
						'name_ar'      => (string) $params[2],
						'name_en'      => (string) $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'created_at'   => $this->utc_now,
						'updated_at'   => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctors`' ) ) {
					$id = (string) $params[5];
					if ( ! isset( $this->doctors[ $id ] ) ) {
						return 0;
					}
					$this->doctors[ $id ]['name_fa']      = (string) $params[0];
					$this->doctors[ $id ]['name_ar']      = (string) $params[1];
					$this->doctors[ $id ]['name_en']      = (string) $params[2];
					$this->doctors[ $id ]['is_active']    = (int) $params[3];
					$this->doctors[ $id ]['thumbnail_id'] = $params[4];
					$this->doctors[ $id ]['updated_at']   = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_revisions`' ) ) {
					$id                     = (string) $params[0];
					$this->revisions[ $id ] = [
						'doctor_id'           => $id,
						'revision'            => 1,
						'scheduling_revision' => (int) $params[1],
						'updated_by_user_id'  => $params[2],
						'updated_at'          => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1, `scheduling_revision` = ?' ) ) {
					$id = (string) $params[2];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						return 0;
					}
					++$this->revisions[ $id ]['revision'];
					$this->revisions[ $id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $id ]['updated_by_user_id']  = $params[1];
					$this->revisions[ $id ]['updated_at']          = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `scheduling_revision` = ?' ) ) {
					$id = (string) $params[2];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						return 0;
					}
					$this->revisions[ $id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $id ]['updated_by_user_id']  = $params[1];
					$this->revisions[ $id ]['updated_at']          = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1, `updated_by_user_id` = ?' ) ) {
					$id = (string) $params[1];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						return 0;
					}
					++$this->revisions[ $id ]['revision'];
					$this->revisions[ $id ]['updated_by_user_id'] = $params[0];
					$this->revisions[ $id ]['updated_at']         = $this->utc_now;

					return 1;
				}

				// Services & assignments.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_services`' ) ) {
					$id                    = (string) $params[0];
					$this->services[ $id ] = [
						'service_id'   => $id,
						'name_fa'      => (string) $params[1],
						'name_ar'      => (string) $params[2],
						'name_en'      => (string) $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'gender_rule'  => (string) $params[6],
						'min_age'      => $params[7],
						'max_age'      => $params[8],
						'fields_json'  => (string) $params[9],
						'created_at'   => $this->utc_now,
						'updated_at'   => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_services`' ) ) {
					$id = (string) $params[9];
					if ( ! isset( $this->services[ $id ] ) ) {
						return 0;
					}
					$this->services[ $id ]['name_fa']      = (string) $params[0];
					$this->services[ $id ]['name_ar']      = (string) $params[1];
					$this->services[ $id ]['name_en']      = (string) $params[2];
					$this->services[ $id ]['is_active']    = (int) $params[3];
					$this->services[ $id ]['thumbnail_id'] = $params[4];
					$this->services[ $id ]['gender_rule']  = (string) $params[5];
					$this->services[ $id ]['min_age']      = $params[6];
					$this->services[ $id ]['max_age']      = $params[7];
					$this->services[ $id ]['fields_json']  = (string) $params[8];
					$this->services[ $id ]['updated_at']   = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_service_doctors`' ) ) {
					$this->assignments[] = [
						'service_id' => (string) $params[0],
						'doctor_id'  => (string) $params[1],
						'created_at' => $this->utc_now,
						'updated_at' => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$svc = (string) $params[0];
					$doc = (string) $params[1];
					foreach ( $this->assignments as $idx => $pair ) {
						if ( $pair['service_id'] === $svc && $pair['doctor_id'] === $doc ) {
							unset( $this->assignments[ $idx ] );
							$this->assignments = array_values( $this->assignments );

							return 1;
						}
					}

					return 0;
				}

				// Doctor slots.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctor_slots`' ) ) {
					$slot_id                 = (string) $params[0];
					$this->slots[ $slot_id ] = [
						'slot_id'           => $slot_id,
						'doctor_id'         => (string) $params[1],
						'local_date'        => (string) $params[2],
						'local_start_time'  => (string) $params[3],
						'starts_at_utc'     => (string) $params[4],
						'ends_at_utc'       => (string) $params[5],
						'state'             => (string) $params[6],
						'enabled'           => (int) $params[7],
						'commit_token_hash' => null,
						'commit_started_at' => null,
						'commit_expires_at' => null,
						'created_at'        => $this->utc_now,
						'updated_at'        => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = ?' ) ) {
					$slot_id = (string) $params[2];
					$state   = (string) $params[3];
					if ( ! isset( $this->slots[ $slot_id ] ) || $this->slots[ $slot_id ]['state'] !== $state ) {
						return 0;
					}
					$this->slots[ $slot_id ]['state']      = (string) $params[0];
					$this->slots[ $slot_id ]['enabled']    = (int) $params[1];
					$this->slots[ $slot_id ]['updated_at'] = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `slot_id` = ? AND `state` IN' ) ) {
					$slot_id = (string) $params[0];
					if ( isset( $this->slots[ $slot_id ] ) && in_array( $this->slots[ $slot_id ]['state'], [ (string) $params[1], (string) $params[2] ], true ) ) {
						unset( $this->slots[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				// Hold contexts.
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

					if ( false !== strpos( $sql, 'AND `current_slot_id` IS NULL' ) && null !== $this->contexts[ $ctx_hash ]['current_slot_id'] ) {
						return 0;
					}

					if ( false !== strpos( $sql, 'AND `current_slot_id` = ?' ) && $this->contexts[ $ctx_hash ]['current_slot_id'] !== $params[3] ) {
						return 0;
					}

					$this->contexts[ $ctx_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $ctx_hash ]['updated_at']      = $updated_at;

					return 1;
				}

				// Slot holds.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					$slot_id   = (string) $params[0];
					$ctx_hash  = (string) $params[1];
					$tok_hash  = (string) $params[2];
					$issued    = (string) $params[3];
					$base_time = (string) $params[4];
					$minutes   = (int) $params[5];

					if ( isset( $this->holds[ $slot_id ] ) ) {
						throw new DatabaseQueryException( 'Duplicate entry', 1062, '23000' );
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

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_slot_holds` SET `slot_id` = ?' ) ) {
					$new_slot_id   = (string) $params[0];
					$new_tok_hash  = (string) $params[1];
					$issued        = (string) $params[2];
					$base_time     = (string) $params[3];
					$minutes       = (int) $params[4];
					$old_slot_id   = (string) $params[5];
					$ctx_hash      = (string) $params[6];
					$old_tok_hash  = (string) $params[7];
					$expiry_cutoff = (string) $params[8];

					if ( ! isset( $this->holds[ $old_slot_id ] ) ) {
						return 0;
					}

					$row = $this->holds[ $old_slot_id ];
					if ( $row['context_hash'] !== $ctx_hash || $row['hold_token_hash'] !== $old_tok_hash || $row['expires_at'] <= $expiry_cutoff ) {
						return 0;
					}

					$expires_dt = InstantCodec::parse_db_utc( $base_time )->modify( '+' . $minutes . ' minutes' );
					unset( $this->holds[ $old_slot_id ] );
					$this->holds[ $new_slot_id ] = [
						'slot_id'         => $new_slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $new_tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => InstantCodec::format_db_utc( $expires_dt ),
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds` WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$tok_hash = (string) $params[2];

					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && $this->holds[ $slot_id ]['hold_token_hash'] === $tok_hash ) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes select and FOR UPDATE locking queries across all domain tables.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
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
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'scheduling_settings';
					}

					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` = ? FOR UPDATE' ) ) {
					$this->lock_log[] = 'hold_context';
					$ctx_hash         = (string) $params[0];

					return isset( $this->contexts[ $ctx_hash ] ) ? [ $this->contexts[ $ctx_hash ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` ORDER BY `doctor_id` ASC FOR UPDATE' ) ) {
					$this->lock_log[] = 'calendar_revisions';

					return array_values( $this->revisions );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'calendar_revisions';
					}
					$doc_id = (string) $params[0];

					return isset( $this->revisions[ $doc_id ] ) ? [ $this->revisions[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'doctors';
					}
					$doc_id = (string) $params[0];

					return isset( $this->doctors[ $doc_id ] ) ? [ $this->doctors[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					$svc_id = (string) $params[0];

					return isset( $this->services[ $svc_id ] ) ? [ $this->services[ $svc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) ) {
					$svc_id = (string) $params[0];
					$doc_id = (string) $params[1];
					if ( ! isset( $this->services[ $svc_id ] ) || 1 !== (int) $this->services[ $svc_id ]['is_active'] ) {
						return [];
					}
					if ( ! isset( $this->doctors[ $doc_id ] ) || 1 !== (int) $this->doctors[ $doc_id ]['is_active'] ) {
						return [];
					}
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $svc_id && $pair['doctor_id'] === $doc_id ) {
							return [ [ 'doctor_id' => $doc_id ] ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$svc_id = (string) $params[0];
					$doc_id = (string) $params[1];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $svc_id && $pair['doctor_id'] === $doc_id ) {
							return [ $pair ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'SELECT `doctor_id` FROM `wp_mc_service_doctors` WHERE `service_id` = ?' ) ) {
					$svc_id = (string) $params[0];
					$rows   = [];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $svc_id ) {
							$rows[] = [ 'doctor_id' => $pair['doctor_id'] ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'INNER JOIN `wp_mc_service_doctors` sd ON sd.`service_id` = s.`service_id` WHERE sd.`doctor_id` = ?' ) ) {
					$doc_id = (string) $params[0];
					$rows   = [];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['doctor_id'] === $doc_id && isset( $this->services[ $pair['service_id'] ] ) ) {
							$rows[] = $this->services[ $pair['service_id'] ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots`' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'doctor_slots';
					}

					if ( false !== strpos( $sql, 'WHERE `slot_id` IN' ) ) {
						$rows = [];
						foreach ( $params as $slot_id ) {
							if ( isset( $this->slots[ (string) $slot_id ] ) ) {
								$rows[] = $this->slots[ (string) $slot_id ];
							}
						}

						return $rows;
					}

					if ( false !== strpos( $sql, 'WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ?' ) ) {
						$doc_id     = (string) $params[0];
						$start_date = (string) $params[1];
						$end_date   = (string) $params[2];
						$is_public  = false !== strpos( $sql, 'AND `enabled` = 1 AND `state` = ? AND `starts_at_utc` > ?' );

						$rows = [];
						foreach ( $this->slots as $row ) {
							if ( $row['doctor_id'] !== $doc_id || $row['local_date'] < $start_date || $row['local_date'] > $end_date ) {
								continue;
							}
							if ( $is_public ) {
								if ( 1 !== (int) $row['enabled'] || $row['state'] !== $params[3] || $row['starts_at_utc'] <= $params[4] ) {
									continue;
								}
							}
							$rows[] = $row;
						}

						return $rows;
					}

					if ( false !== strpos( $sql, 'WHERE `doctor_id` = ? AND `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
						$doc_id = (string) $params[0];
						$rows   = [];
						foreach ( $this->slots as $row ) {
							if ( $row['doctor_id'] === $doc_id && $row['ends_at_utc'] > $this->utc_now ) {
								$rows[] = $row;
							}
						}

						return $rows;
					}

					if ( false !== strpos( $sql, 'WHERE `doctor_id` IN' ) && false !== strpos( $sql, 'AND `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
						$doc_set = array_fill_keys( $params, true );
						$rows    = [];
						foreach ( $this->slots as $row ) {
							if ( isset( $doc_set[ $row['doctor_id'] ] ) && $row['ends_at_utc'] > $this->utc_now ) {
								$rows[] = $row;
							}
						}

						return $rows;
					}

					if ( false !== strpos( $sql, 'WHERE `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
						$rows = [];
						foreach ( $this->slots as $row ) {
							if ( $row['ends_at_utc'] > $this->utc_now ) {
								$rows[] = $row;
							}
						}

						return $rows;
					}
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds`' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'slot_holds';
					}

					if ( false !== strpos( $sql, 'WHERE `slot_id` = ?' ) ) {
						$slot_id = (string) $params[0];

						return isset( $this->holds[ $slot_id ] ) ? [ $this->holds[ $slot_id ] ] : [];
					}

					if ( false !== strpos( $sql, 'WHERE `slot_id` IN' ) ) {
						$has_cutoff = false !== strpos( $sql, 'AND `expires_at` > ?' );
						$has_utc_fn = false !== strpos( $sql, 'AND `expires_at` > UTC_TIMESTAMP(6)' );
						$cutoff     = $has_cutoff ? (string) $params[ count( $params ) - 1 ] : ( $has_utc_fn ? $this->utc_now : null );
						$slot_ids   = $has_cutoff ? array_slice( $params, 0, count( $params ) - 1 ) : $params;
						$id_set     = array_fill_keys( $slot_ids, true );

						$rows = [];
						foreach ( $this->holds as $hold ) {
							if ( ! isset( $id_set[ $hold['slot_id'] ] ) ) {
								continue;
							}
							if ( null !== $cutoff && $hold['expires_at'] <= $cutoff ) {
								continue;
							}
							$rows[] = $hold;
						}

						return $rows;
					}
				}

				return [];
			}
		};
	}
}
