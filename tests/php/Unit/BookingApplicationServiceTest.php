<?php
/**
 * Unit and acceptance-matrix tests for BookingApplicationService using MockDidarAdapter (IMP-031).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\BookingApplicationResult;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies AC-001, AC-003-005, AC-009, AC-012, MockDidarAdapter application matrix, and duplicate-submit protection.
 */
final class BookingApplicationServiceTest extends TestCase {

	/**
	 * Deterministic cipher master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-031-app-service';

	/**
	 * Deterministic HMAC secret.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-031-context-captcha';

	/**
	 * AC-001: Full successful booking flow from hold -> CAPTCHA -> commit lease -> Person resolution -> Deal creation -> booked.
	 */
	public function test_ac001_successful_booking_commits_lease_creates_deal_marks_booked_and_persists_no_customer_data(): void {
		$env       = $this->create_environment( '2030-01-15 06:00:00.000000' );
		$ctx       = $this->make_context( 'visitor-a' );
		$hold      = $env['hold_service']->acquire_hold( $env['slot_uuid'], $env['doctor_uuid'], $ctx, null, $env['service_uuid'], 7 );
		$challenge = $env['captcha']->create_challenge( $ctx, 'fa' );

		$env['adapter']
			->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none() )
			->queue_create_person_result( CreatePersonResult::created( 'person-created-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-confirmed-1' ) );

		$result = $env['app_service']->submit_booking(
			[
				'slot_id'              => $env['slot_uuid'],
				'doctor_id'            => $env['doctor_uuid'],
				'service_id'           => $env['service_uuid'],
				'hold_token'           => $hold->hold_token(),
				'scheduling_revision'  => 7,
				'locale'               => 'fa',
				'customer'             => [
					'firstName' => 'سارا',
					'lastName'  => 'احمدی',
					'mobile'    => '۰۹۱۲۱۲۳۴۵۶۷',
					'age'       => '۲۹',
					'gender'    => 'زن',
					'extras'    => [],
				],
				'terms_accepted'       => true,
				'captcha_challenge_id' => $challenge->challenge_id(),
				'captcha_answer'       => '۱۷',
			],
			$ctx
		);

		$this->assertTrue( $result->is_booked() );
		$this->assertTrue( $result->is_local_persisted() );
		$this->assertFalse( $result->requires_recovery() );
		$this->assertSame( 200, $result->http_status() );
		$this->assertSame(
			[
				'submission' => 'booked',
				'message'    => 'Appointment booked.',
			],
			$result->to_public_array()
		);

		// Verify exact Didar sequence and that terms/CAPTCHA/secrets never reached Deal payload.
		$this->assertSame(
			[
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_PERSON,
				MockDidarAdapter::OP_CREATE_DEAL,
			],
			$env['adapter']->call_sequence()
		);
		$deal_call    = $env['adapter']->recorded_calls()[3]['request'];
		$deal_payload = $deal_call->to_didar_payload();
		$this->assertSame( 'person-created-1', $deal_payload['Deal']['PersonId'] );
		$this->assertArrayNotHasKey( 'SourceId', $deal_payload['Deal'] );
		$this->assertArrayNotHasKey( 'Description', $deal_payload['Deal'] );
		$this->assertArrayNotHasKey( 'DealItems', $deal_payload['Deal'] );

		// Local slot is booked, hold is deleted, and zero customer/CRM records exist in DB or logs.
		$slot_row = $env['conn']->slots[ $env['slot_bin'] ];
		$this->assertSame( SlotState::BOOKED, $slot_row['state'] );
		$this->assertNull( $slot_row['commit_token_hash'] );
		$this->assertCount( 0, $env['conn']->holds );
		$this->assertSame( 0, $env['incident_logger']->count_active_incidents() );
		$this->assertFalse( $env['adapter']->has_persisted_state() );
	}

	/**
	 * AC-012: Integration-disabled or missing-map state creates no hold and performs zero Didar calls.
	 */
	public function test_ac012_disabled_integration_and_missing_map_create_no_hold_and_call_zero_didar(): void {
		$env = $this->create_environment( '2030-01-15 06:00:00.000000' );
		$ctx = $this->make_context( 'visitor-disabled' );

		// Delete one required fixed map -> booking must disable.
		$env['map_repo']->delete_by_local_key( ApprovedFixedFieldRegistry::KEY_APPOINTMENT_TIME );

		try {
			$env['hold_service']->acquire_hold( $env['slot_uuid'], $env['doctor_uuid'], $ctx, null, $env['service_uuid'], 7 );
			$this->fail( 'Expected SlotHoldException when required fixed map is missing.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_BOOKING_UNAVAILABLE, $exception->error_code() );
		}

		$this->assertCount( 0, $env['conn']->holds );

		$challenge = $env['captcha']->create_challenge( $ctx, 'en' );
		$res       = $env['app_service']->submit_booking(
			$this->build_valid_submission( $env, 'unused-hold-token', $challenge->challenge_id() ),
			$ctx
		);

		$this->assertSame( BookingApplicationResult::OUTCOME_BOOKING_UNAVAILABLE, $res->outcome() );
		$this->assertSame( 503, $res->http_status() );
		$this->assertSame( 0, $env['adapter']->call_count() );
	}

	/**
	 * AC-003 / AC-004 / Duplicate-submit: Hold loss, mismatch, expiry, bad CAPTCHA, and duplicate submit perform zero Didar HTTP calls.
	 */
	public function test_ac003_ac004_and_duplicate_submit_never_contact_didar(): void {
		$env = $this->create_environment( '2030-01-15 06:00:00.000000' );

		$ctx_a = $this->make_context( 'visitor-a' );
		$ctx_b = $this->make_context( 'visitor-b' );
		$hold  = $env['hold_service']->acquire_hold( $env['slot_uuid'], $env['doctor_uuid'], $ctx_a, null, $env['service_uuid'], 7 );

		// 1. Visitor B cannot submit Visitor A's hold token -> hold_expired, 0 Didar calls.
		$cap_b = $env['captcha']->create_challenge( $ctx_b, 'en' );
		$res_b = $env['app_service']->submit_booking(
			$this->build_valid_submission( $env, $hold->hold_token(), $cap_b->challenge_id() ),
			$ctx_b
		);
		$this->assertSame( BookingApplicationResult::OUTCOME_HOLD_EXPIRED, $res_b->outcome() );
		$this->assertSame( 409, $res_b->http_status() );
		$this->assertSame( 0, $env['adapter']->call_count() );

		// 2. Bad CAPTCHA on Visitor A fails with 400 captcha_invalid without calling Didar or consuming hold.
		$cap_a_bad = $env['captcha']->create_challenge( $ctx_a, 'en' );
		$bad_sub   = $this->build_valid_submission( $env, $hold->hold_token(), $cap_a_bad->challenge_id(), '999' );
		$res_cap   = $env['app_service']->submit_booking( $bad_sub, $ctx_a );
		$this->assertSame( BookingApplicationResult::OUTCOME_CAPTCHA_INVALID, $res_cap->outcome() );
		$this->assertSame( 400, $res_cap->http_status() );
		$this->assertSame( 0, $env['adapter']->call_count() );
		$this->assertCount( 1, $env['conn']->holds );

		// 3. Successful submit by Visitor A, followed by duplicate submit with same hold token -> duplicate fails with 0 extra Didar calls.
		$env['adapter']
			->queue_find_person_result( FindPersonResult::one( 'person-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-1' ) );

		$cap_a1 = $env['captcha']->create_challenge( $ctx_a, 'en' );
		$res_ok = $env['app_service']->submit_booking(
			$this->build_valid_submission( $env, $hold->hold_token(), $cap_a1->challenge_id() ),
			$ctx_a
		);
		$this->assertTrue( $res_ok->is_booked() );
		$this->assertSame( 2, $env['adapter']->call_count() );

		// Duplicate submit with fresh CAPTCHA and same hold token must fail before Didar HTTP.
		$cap_a2  = $env['captcha']->create_challenge( $ctx_a, 'en' );
		$res_dup = $env['app_service']->submit_booking(
			$this->build_valid_submission( $env, $hold->hold_token(), $cap_a2->challenge_id() ),
			$ctx_a
		);
		$this->assertContains(
			$res_dup->outcome(),
			[ BookingApplicationResult::OUTCOME_HOLD_EXPIRED, BookingApplicationResult::OUTCOME_SLOT_UNAVAILABLE ]
		);
		$this->assertSame( 2, $env['adapter']->call_count() );

		// 4. Expired hold on another slot -> hold_expired, 0 Didar calls.
		$env2  = $this->create_environment( '2030-01-15 06:00:00.000000' );
		$ctx2  = $this->make_context( 'visitor-expired' );
		$hold2 = $env2['hold_service']->acquire_hold( $env2['slot_uuid'], $env2['doctor_uuid'], $ctx2, null, $env2['service_uuid'], 7 );
		$env2['advance_seconds']( 601 );
		$cap2    = $env2['captcha']->create_challenge( $ctx2, 'en' );
		$res_exp = $env2['app_service']->submit_booking(
			$this->build_valid_submission( $env2, $hold2->hold_token(), $cap2->challenge_id() ),
			$ctx2
		);
		$this->assertSame( BookingApplicationResult::OUTCOME_HOLD_EXPIRED, $res_exp->outcome() );
		$this->assertSame( 0, $env2['adapter']->call_count() );
	}

	/**
	 * AC-005: MockDidarAdapter application-service failure/ambiguity matrix releases matching commit lease, logs redacted mobile, and supports safe retry / loss detection.
	 */
	public function test_ac005_mock_adapter_failure_matrix_releases_lease_and_supports_safe_retry(): void {
		$failure_scenarios = [
			'find_multiple'      => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::multiple() );
			},
			'find_failure'       => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::failure( DidarOutcomeReason::AUTH_FAILED ) );
			},
			'find_unknown'       => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT ) );
			},
			'create_person_fail' => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none() )
					->queue_create_person_result( CreatePersonResult::failure( DidarOutcomeReason::MISSING_ID ) );
			},
			'race_unresolved'    => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none(), FindPersonResult::none() )
					->queue_create_person_result( CreatePersonResult::duplicate_mobile_race() );
			},
			'deal_rejected'      => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::one( 'person-1' ) )
					->queue_create_deal_result( CreateDealResult::rejected() );
			},
			'deal_timeout'       => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::one( 'person-1' ) )
					->queue_create_deal_result( CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT ) );
			},
			'deal_no_id'         => static function ( MockDidarAdapter $adapter ): void {
				$adapter->queue_find_person_result( FindPersonResult::one( 'person-1' ) )
					->queue_create_deal_result( CreateDealResult::missing_id() );
			},
		];

		foreach ( $failure_scenarios as $name => $configure_adapter ) {
			$env = $this->create_environment( '2030-01-15 06:00:00.000000' );
			$ctx = $this->make_context( 'visitor-' . $name );
			$configure_adapter( $env['adapter'] );

			$hold      = $env['hold_service']->acquire_hold( $env['slot_uuid'], $env['doctor_uuid'], $ctx, null, $env['service_uuid'], 7 );
			$challenge = $env['captcha']->create_challenge( $ctx, 'en' );

			$result = $env['app_service']->submit_booking(
				$this->build_valid_submission( $env, $hold->hold_token(), $challenge->challenge_id() ),
				$ctx
			);

			$this->assertSame( BookingApplicationResult::OUTCOME_DIDAR_UNAVAILABLE, $result->outcome(), $name );
			$this->assertSame( 503, $result->http_status(), $name );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $env['adapter']->current_phase(), $name );

			// Matching commit lease released back to available; no active hold remains.
			$slot_row = $env['conn']->slots[ $env['slot_bin'] ];
			$this->assertSame( SlotState::AVAILABLE, $slot_row['state'], $name );
			$this->assertNull( $slot_row['commit_token_hash'], $name );
			$this->assertCount( 0, $env['conn']->holds, $name );

			// Redacted incident log contains only encrypted mobile (never plaintext customer fields or CRM payload).
			$incidents = $env['incident_logger']->recent_incidents( 5 );
			$this->assertCount( 1, $incidents, $name );
			$json = $incidents[0]->to_json();
			$this->assertIsString( $incidents[0]->encrypted_mobile(), $name );
			$this->assertStringNotContainsString( '+989121234567', $json, $name );
			$this->assertStringNotContainsString( 'Sara', $json, $name );
			$this->assertStringNotContainsString( 'Ahmadi', $json, $name );
		}

		// Verify safe retry succeeds when Visitor A re-acquires the released slot, and loses cleanly if Visitor B books first.
		$retry_env = $this->create_environment( '2030-01-15 06:00:00.000000', true );
		$ctx_a     = $this->make_context( 'visitor-retry-a' );
		$ctx_b     = $this->make_context( 'visitor-retry-b' );

		$retry_env['adapter']
			->queue_find_person_result(
				FindPersonResult::one( 'person-1' ),
				FindPersonResult::one( 'person-1' )
			)
			->queue_create_deal_result(
				CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT ),
				CreateDealResult::created( 'deal-retry-2' )
			);

		$hold_a1 = $retry_env['hold_service']->acquire_hold( $retry_env['slot_uuid'], $retry_env['doctor_uuid'], $ctx_a, null, $retry_env['service_uuid'], 7 );
		$cap_a1  = $retry_env['captcha']->create_challenge( $ctx_a, 'en' );
		$first   = $retry_env['app_service']->submit_booking(
			$this->build_valid_submission( $retry_env, $hold_a1->hold_token(), $cap_a1->challenge_id() ),
			$ctx_a
		);
		$this->assertSame( BookingApplicationResult::OUTCOME_DIDAR_UNAVAILABLE, $first->outcome() );
		$this->assertSame( SlotState::AVAILABLE, $retry_env['conn']->slots[ $retry_env['slot_bin'] ]['state'] );

		// Visitor B grabs the released slot and books it first -> Visitor A cannot re-acquire it!
		$hold_b = $retry_env['hold_service']->acquire_hold( $retry_env['slot_uuid'], $retry_env['doctor_uuid'], $ctx_b, null, $retry_env['service_uuid'], 7 );
		$cap_b  = $retry_env['captcha']->create_challenge( $ctx_b, 'en' );
		$win_b  = $retry_env['app_service']->submit_booking(
			$this->build_valid_submission( $retry_env, $hold_b->hold_token(), $cap_b->challenge_id() ),
			$ctx_b
		);
		$this->assertTrue( $win_b->is_booked() );

		$this->expectException( SlotHoldException::class );
		$retry_env['hold_service']->acquire_hold( $retry_env['slot_uuid'], $retry_env['doctor_uuid'], $ctx_a, null, $retry_env['service_uuid'], 7 );
	}

	/**
	 * AC-009: Confirmed Deal persistence failure still returns visitor booked and recovers to needs_review_locked; worker crash/expiry recovers to needs_review_locked with zero customer payload.
	 */
	public function test_ac009_confirmed_deal_persistence_failure_and_worker_crash_recover_to_needs_review_locked(): void {
		// 1. Confirmed Deal + final DB update outage -> visitor sees booked, slot stays booking_in_progress, then recovery locks to needs_review_locked.
		$env       = $this->create_environment( '2030-01-15 06:00:00.000000' );
		$ctx       = $this->make_context( 'visitor-db-outage' );
		$hold      = $env['hold_service']->acquire_hold( $env['slot_uuid'], $env['doctor_uuid'], $ctx, null, $env['service_uuid'], 7 );
		$challenge = $env['captcha']->create_challenge( $ctx, 'en' );

		$env['adapter']
			->queue_find_person_result( FindPersonResult::one( 'person-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-confirmed-outage' ) );
		$env['conn']->fail_booked_update = true;

		$result = $env['app_service']->submit_booking(
			$this->build_valid_submission( $env, $hold->hold_token(), $challenge->challenge_id() ),
			$ctx
		);

		$this->assertTrue( $result->is_booked() );
		$this->assertFalse( $result->is_local_persisted() );
		$this->assertTrue( $result->requires_recovery() );
		$this->assertSame( 'booked', $result->to_public_array()['submission'] );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $env['conn']->slots[ $env['slot_bin'] ]['state'] );

		// Advance past 120s commit lease and run recovery -> needs_review_locked, zero customer/CRM data stored.
		$env['advance_seconds']( 121 );
		$recovery = $env['cleanup_recovery']->recover_expired_commit_leases();
		$this->assertSame( 1, $recovery->recovered_count() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $env['conn']->slots[ $env['slot_bin'] ]['state'] );

		// 2. Worker crash / lease expiry before external outcome -> recovery transitions to needs_review_locked (never available).
		$crash_env = $this->create_environment( '2030-01-15 06:00:00.000000' );
		$crash_ctx = $this->make_context( 'visitor-crash' );
		$hold_c    = $crash_env['hold_service']->acquire_hold( $crash_env['slot_uuid'], $crash_env['doctor_uuid'], $crash_ctx, null, $crash_env['service_uuid'], 7 );
		$crash_env['commit_service']->start_commit_lease( $crash_env['slot_uuid'], $crash_env['doctor_uuid'], $crash_env['service_uuid'], $crash_ctx, $hold_c->hold_token(), 7 );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $crash_env['conn']->slots[ $crash_env['slot_bin'] ]['state'] );

		$crash_env['advance_seconds']( 121 );
		$crash_rec = $crash_env['cleanup_recovery']->recover_expired_commit_leases();
		$this->assertSame( 1, $crash_rec->recovered_count() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $crash_env['conn']->slots[ $crash_env['slot_bin'] ]['state'] );
	}

	/**
	 * Builds a valid public booking submission payload.
	 *
	 * @param array<string, mixed> $env          Environment map.
	 * @param string               $hold_token   Opaque hold token.
	 * @param string               $challenge_id CAPTCHA challenge ID.
	 * @param string               $answer       CAPTCHA answer.
	 * @return array<string, mixed>
	 */
	private function build_valid_submission(
		array $env,
		string $hold_token,
		string $challenge_id,
		string $answer = '17'
	): array {
		return [
			'slot_id'              => $env['slot_uuid'],
			'doctor_id'            => $env['doctor_uuid'],
			'service_id'           => $env['service_uuid'],
			'hold_token'           => $hold_token,
			'scheduling_revision'  => 7,
			'locale'               => 'en',
			'first_name'           => 'Sara',
			'last_name'            => 'Ahmadi',
			'mobile'               => '+989121234567',
			'age'                  => 30,
			'gender'               => 'female',
			'extras'               => [],
			'terms_accepted'       => true,
			'captcha_challenge_id' => $challenge_id,
			'captcha_answer'       => $answer,
		];
	}

	/**
	 * Creates a deterministic FormContext from a test identifier.
	 *
	 * @param string $seed Context seed string.
	 * @return FormContext
	 */
	private function make_context( string $seed ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $seed, self::TEST_HMAC_SECRET ), false );
	}

	/**
	 * Creates a full in-memory wired booking application environment with MockDidarAdapter.
	 *
	 * @param string $initial_utc_now           Initial UTC DATETIME(6) string.
	 * @param bool   $allow_sequential_attempts Whether MockDidarAdapter permits retry attempts.
	 * @return array<string, mixed>
	 */
	private function create_environment( string $initial_utc_now, bool $allow_sequential_attempts = false ): array {
		$conn = new class( $initial_utc_now ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Current database UTC clock string.
			 *
			 * @var string
			 */
			public string $utc_now;

			/**
			 * Stored scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_row = null;

			/**
			 * Stored doctors keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Stored calendar revisions keyed by binary doctor ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Stored services keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Stored service-doctor assignments.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $assignments = [];

			/**
			 * Stored slots keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Stored contexts keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $contexts = [];

			/**
			 * Stored holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Stored mc_didar_settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Stored mc_didar_field_map rows keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_maps = [];

			/**
			 * Stored mc_booking_terms_settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $terms_row = [
				'settings_id' => 1,
				'terms_fa'    => 'قوانین رزرو نوبت',
				'terms_ar'    => 'شروط الحجز',
				'terms_en'    => 'Booking terms',
				'created_at'  => '2030-01-01 00:00:00.000000',
				'updated_at'  => '2030-01-01 00:00:00.000000',
			];

			/**
			 * Forces final `booked` update to fail with DB outage error.
			 *
			 * @var bool
			 */
			public bool $fail_booked_update = false;

			/**
			 * Active transaction snapshot for rollback.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Initial UTC timestamp.
			 */
			public function __construct( string $utc_now ) {
				$this->utc_now = $utc_now;
			}

			/**
			 * Executes transaction control statements.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 */
			public function query( string $sql ): bool {
				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'slots'    => $this->slots,
						'contexts' => $this->contexts,
						'holds'    => $this->holds,
					];
				} elseif ( 'COMMIT' === $sql ) {
					$this->snapshot = null;
				} elseif ( 'ROLLBACK' === $sql && null !== $this->snapshot ) {
					$this->slots    = $this->snapshot['slots'];
					$this->contexts = $this->snapshot['contexts'];
					$this->holds    = $this->snapshot['holds'];
					$this->snapshot = null;
				}

				return true;
			}

			/**
			 * Returns UTC session timezone or current UTC clock.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				if ( false !== stripos( $sql, 'SELECT UTC_TIMESTAMP(6)' ) ) {
					return $this->utc_now;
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
				return $suppress;
			}

			/**
			 * Executes write statements against in-memory tables.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulating booked persistence outage.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_settings`' ) ) {
					$this->didar_settings = [
						'settings_id'        => (int) $params[0],
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => $this->utc_now,
						'updated_at'         => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_field_map`' ) ) {
					$local_key                      = (string) $params[0];
					$this->didar_maps[ $local_key ] = [
						'local_key'     => $local_key,
						'didar_key'     => (string) $params[1],
						'expected_type' => (string) $params[2],
						'is_required'   => (int) $params[3],
						'verified_at'   => (string) $params[4],
						'created_at'    => $this->utc_now,
						'updated_at'    => $this->utc_now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					unset( $this->didar_maps[ (string) $params[0] ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_hold_contexts`' ) ) {
					$hash = (string) $params[0];
					if ( ! isset( $this->contexts[ $hash ] ) ) {
						$this->contexts[ $hash ] = [
							'context_hash'    => $hash,
							'current_slot_id' => null,
							'created_at'      => $this->utc_now,
							'updated_at'      => $this->utc_now,
						];
					} else {
						$this->contexts[ $hash ]['updated_at'] = $this->utc_now;
					}

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_hold_contexts`' ) ) {
					$new_slot_id  = $params[0];
					$context_hash = (string) $params[2];
					if ( ! isset( $this->contexts[ $context_hash ] ) ) {
						return 0;
					}

					$this->contexts[ $context_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $context_hash ]['updated_at']      = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					$slot_id                 = (string) $params[0];
					$ctx_hash                = (string) $params[1];
					$tok_hash                = (string) $params[2];
					$issued                  = (string) $params[3];
					$base_time               = (string) $params[4];
					$ttl_min                 = (int) $params[5];
					$expires                 = InstantCodec::format_db_utc(
						InstantCodec::parse_db_utc( $base_time )->modify( "+{$ttl_min} minutes" )
					);
					$this->holds[ $slot_id ] = [
						'slot_id'         => $slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => $expires,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `hold_token_hash` = ?' ) ) {
					$slot_id = (string) $params[0];
					if (
						isset( $this->holds[ $slot_id ] )
						&& $this->holds[ $slot_id ]['context_hash'] === (string) $params[1]
						&& hash_equals( $this->holds[ $slot_id ]['hold_token_hash'], (string) $params[2] )
					) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = ?' ) ) {
					$new_state   = (string) $params[0];
					$commit_hash = (string) $params[1];
					$lease_sec   = (int) $params[2];
					$slot_id     = (string) $params[3];
					$req_state   = (string) $params[4];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| 1 !== (int) $this->slots[ $slot_id ]['enabled']
					) {
						return 0;
					}

					$expires                                      = InstantCodec::format_db_utc(
						InstantCodec::parse_db_utc( $this->utc_now )->modify( "+{$lease_sec} seconds" )
					);
					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = $commit_hash;
					$this->slots[ $slot_id ]['commit_started_at'] = $this->utc_now;
					$this->slots[ $slot_id ]['commit_expires_at'] = $expires;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				if (
					false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = NULL' )
					&& false !== strpos( $sql, 'AND `commit_token_hash` = ?' )
				) {
					if ( $this->fail_booked_update ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test DB failure simulation.
						throw new DatabaseQueryException( 'Simulated final DB outage during booked persistence.', 2006, 'HY000' );
					}

					$new_state   = (string) $params[0];
					$slot_id     = (string) $params[1];
					$req_state   = (string) $params[2];
					$commit_hash = (string) $params[3];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| ! hash_equals( (string) $this->slots[ $slot_id ]['commit_token_hash'], $commit_hash )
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

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = 1, `commit_token_hash` = NULL' ) ) {
					$new_state   = (string) $params[0];
					$slot_id     = (string) $params[1];
					$req_state   = (string) $params[2];
					$commit_hash = (string) $params[3];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| ! hash_equals( (string) $this->slots[ $slot_id ]['commit_token_hash'], $commit_hash )
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['enabled']           = 1;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				if (
					false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = NULL' )
					&& false !== strpos( $sql, '`commit_expires_at` <=' )
				) {
					$new_state = (string) $params[0];
					$slot_id   = (string) $params[2];
					$req_state = (string) $params[3];
					$now_str   = (string) $params[4];
					if (
						isset( $this->slots[ $slot_id ] )
						&& $this->slots[ $slot_id ]['state'] === $req_state
						&& $this->slots[ $slot_id ]['commit_expires_at'] <= $now_str
					) {
						$this->slots[ $slot_id ]['state']             = $new_state;
						$this->slots[ $slot_id ]['commit_token_hash'] = null;
						$this->slots[ $slot_id ]['commit_started_at'] = null;
						$this->slots[ $slot_id ]['commit_expires_at'] = null;
						$this->slots[ $slot_id ]['updated_at']        = $now_str;

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries against in-memory tables.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null === $this->didar_settings ? [] : [ $this->didar_settings ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					$local_key = (string) $params[0];

					return isset( $this->didar_maps[ $local_key ] ) ? [ $this->didar_maps[ $local_key ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` WHERE `didar_key` = ?' ) ) {
					$target = strtolower( (string) $params[0] );
					foreach ( $this->didar_maps as $row ) {
						if ( strtolower( (string) $row['didar_key'] ) === $target ) {
							return [ $row ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` ORDER BY `local_key` ASC' ) ) {
					return array_values( $this->didar_maps );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_booking_terms_settings`' ) ) {
					return null === $this->terms_row ? [] : [ $this->terms_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null === $this->scheduling_row ? [] : [ $this->scheduling_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$id = (string) $params[0];

					return isset( $this->doctors[ $id ] ) ? [ $this->doctors[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$id = (string) $params[0];

					return isset( $this->revisions[ $id ] ) ? [ $this->revisions[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					$id = (string) $params[0];

					return isset( $this->services[ $id ] ) ? [ $this->services[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors`' ) && false !== strpos( $sql, '`service_id` = ? AND' ) ) {
					$key = (string) $params[0] . '|' . (string) $params[1];

					return isset( $this->assignments[ $key ] ) ? [ $this->assignments[ $key ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` = ?' ) ) {
					$hash = (string) $params[0];

					return isset( $this->contexts[ $hash ] ) ? [ $this->contexts[ $hash ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$id = (string) $params[0];

					return isset( $this->slots[ $id ] ) ? [ $this->slots[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` IN' ) ) {
					$rows = [];
					foreach ( $params as $id ) {
						if ( isset( $this->slots[ $id ] ) ) {
							$rows[] = $this->slots[ $id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `state` = ? AND `commit_expires_at` <=' ) ) {
					$rows = [];
					foreach ( $this->slots as $row ) {
						if ( SlotState::BOOKING_IN_PROGRESS === $row['state'] && $row['commit_expires_at'] <= $this->utc_now ) {
							$rows[] = $row;
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->holds[ $slot_id ] ) ? [ $this->holds[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) ) {
					$rows = [];
					foreach ( $params as $id ) {
						if ( isset( $this->holds[ $id ] ) ) {
							$rows[] = $this->holds[ $id ];
						}
					}

					return $rows;
				}

				return [];
			}
		};

		$config = new NonSecretConfig(
			null,
			static fn (): string => 'Asia/Tehran',
			'wp_'
		);

		$tx    = new TransactionRunner( $conn );
		$guard = new CapabilityGuard(
			static fn ( string $cap ): bool => 'manage_options' === $cap,
			static fn (): bool => true
		);

		$didar_settings_repo = new DidarSettingsRepository( $conn, $config );
		$didar_settings_svc  = new DidarSettingsService(
			$didar_settings_repo,
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			$tx,
			$guard
		);
		$didar_settings_svc->save_settings(
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'synthetic-didar-key',
				'owner_id'    => 'owner-1',
				'pipeline_id' => 'pipeline-1',
				'stage_id'    => 'stage-1',
			]
		);

		$map_repo    = new DidarFieldMapRepository( $conn, $config );
		$map_service = new DidarFieldMapService( $map_repo, $tx, $guard );
		$map_service->seed_approved_mappings();

		$readiness    = new IntegrationReadinessEvaluator( $didar_settings_svc, $map_repo, $guard );
		$tz_authority = new TimezoneAuthority( $config );

		$doctor_uuid  = '44444444-4444-4444-8444-444444444444';
		$service_uuid = '33333333-3333-4333-8333-333333333333';
		$slot_uuid    = '55555555-5555-4555-8555-555555555555';
		$doctor_bin   = Uuid::to_binary( $doctor_uuid );
		$service_bin  = Uuid::to_binary( $service_uuid );
		$slot_bin     = Uuid::to_binary( $slot_uuid );

		$conn->scheduling_row                                  = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '09:00:00',
			'day_end'          => '15:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 7,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];
		$conn->doctors[ $doctor_bin ]                          = [
			'doctor_id'  => $doctor_bin,
			'name_fa'    => 'دکتر مریم نوری',
			'name_ar'    => 'د. مريم نوري',
			'name_en'    => 'Dr. Maryam Nouri',
			'is_active'  => 1,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$conn->revisions[ $doctor_bin ]                        = [
			'doctor_id'           => $doctor_bin,
			'revision'            => 1,
			'scheduling_revision' => 7,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];
		$conn->services[ $service_bin ]                        = [
			'service_id'  => $service_bin,
			'name_fa'     => 'قلب',
			'name_ar'     => 'القلب',
			'name_en'     => 'Cardiology',
			'is_active'   => 1,
			'gender_rule' => 'any',
			'min_age'     => null,
			'max_age'     => null,
			'fields_json' => '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];
		$conn->assignments[ $service_bin . '|' . $doctor_bin ] = [
			'service_id' => $service_bin,
			'doctor_id'  => $doctor_bin,
			'created_at' => '2030-01-01 00:00:00.000000',
		];
		$conn->slots[ $slot_bin ]                              = [
			'slot_id'           => $slot_bin,
			'doctor_id'         => $doctor_bin,
			'local_date'        => '2030-01-16',
			'local_start_time'  => '14:30:00',
			'starts_at_utc'     => '2030-01-16 11:00:00.000000',
			'ends_at_utc'       => '2030-01-16 11:30:00.000000',
			'state'             => SlotState::AVAILABLE,
			'enabled'           => 1,
			'commit_token_hash' => null,
			'commit_started_at' => null,
			'commit_expires_at' => null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		$unix_clock = static function () use ( $conn ): int {
			return (int) InstantCodec::parse_db_utc( $conn->utc_now )->format( 'U' );
		};
		$utc_clock  = static function () use ( $conn ): DateTimeImmutable {
			return InstantCodec::parse_db_utc( $conn->utc_now );
		};

		$doctor_repo     = new DoctorRepository( $conn, $config );
		$service_repo    = new ServiceRepository( $conn, $config );
		$assignment_repo = new ServiceDoctorAssignmentRepository( $conn, $config );
		$settings_repo   = new SchedulingSettingsRepository( $conn, $config );
		$slot_repo       = new DoctorSlotRepository( $conn, $config );
		$hold_repo       = new SlotHoldRepository( $conn, $config );
		$context_repo    = new HoldContextRepository( $conn, $config );
		$draft_repo      = new CalendarDraftRepository( $conn, $config );
		$tombstone_repo  = new BookedTombstoneRepository( $conn, $config );
		$terms_repo      = new BookingTermsRepository( $conn, $config );

		$maintenance     = new SchedulingMaintenanceStore();
		$hold_service    = new SlotHoldService(
			$conn,
			$tx,
			$context_repo,
			$slot_repo,
			$hold_repo,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$readiness,
			$tz_authority,
			$maintenance,
			$utc_clock
		);
		$commit_service  = new BookingCommitService(
			$conn,
			$tx,
			$context_repo,
			$slot_repo,
			$hold_repo,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$readiness,
			$tz_authority,
			$maintenance,
			$utc_clock
		);
		$incident_logger = new IncidentLogger(
			new InMemoryIncidentStore(),
			new DataRetentionPolicy( self::TEST_MASTER_KEY ),
			$utc_clock
		);
		$cleanup         = new BookingCleanupAndRecoveryService(
			$conn,
			$tx,
			$slot_repo,
			$hold_repo,
			$context_repo,
			$draft_repo,
			$tombstone_repo,
			$settings_repo,
			$tz_authority,
			$incident_logger,
			null,
			$utc_clock
		);

		$challenge_store = new InMemoryChallengeStore( $unix_clock );
		$captcha_binding = new SingleUseCaptchaBinding( $challenge_store, self::TEST_HMAC_SECRET, $unix_clock );
		$captcha         = new ArithmeticCaptchaService(
			$captcha_binding,
			static fn (): array => [
				'left'  => 12,
				'op'    => '+',
				'right' => 5,
			],
			$unix_clock
		);

		$terms_service = new BookingTermsService( $terms_repo, $tx, $guard );
		$validator     = new PublicBookingDetailsValidator(
			$captcha,
			new DidarExtraFieldMappingChecker( $map_repo ),
			$terms_service
		);

		$adapter         = new MockDidarAdapter( $allow_sequential_attempts );
		$person_resolver = new PersonResolutionService( $adapter );
		$deal_mapper     = new DealPayloadMapper( $readiness, $didar_settings_svc, $tz_authority, $map_repo );
		$app_service     = new BookingApplicationService(
			$readiness,
			$doctor_repo,
			$service_repo,
			$validator,
			$commit_service,
			$person_resolver,
			$deal_mapper,
			$adapter,
			$incident_logger
		);

		$advance_seconds = static function ( int $seconds ) use ( $conn ): void {
			$next          = InstantCodec::parse_db_utc( $conn->utc_now )->modify( "+{$seconds} seconds" );
			$conn->utc_now = InstantCodec::format_db_utc( $next );
		};

		return [
			'conn'             => $conn,
			'map_repo'         => $map_repo,
			'hold_service'     => $hold_service,
			'commit_service'   => $commit_service,
			'cleanup_recovery' => $cleanup,
			'captcha'          => $captcha,
			'adapter'          => $adapter,
			'app_service'      => $app_service,
			'incident_logger'  => $incident_logger,
			'doctor_uuid'      => $doctor_uuid,
			'service_uuid'     => $service_uuid,
			'slot_uuid'        => $slot_uuid,
			'slot_bin'         => $slot_bin,
			'advance_seconds'  => $advance_seconds,
		];
	}
}
