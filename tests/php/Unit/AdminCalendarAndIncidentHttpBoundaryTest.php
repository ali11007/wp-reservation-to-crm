<?php
/**
 * Unit tests for IMP-048 administrator calendar, draft, hold/slot state, and needs-review incident HTTP boundaries.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Admin\AdminCalendarAndIncidentRoutes;
use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Admin\Dto\DraftTabSecretRequest;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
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
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\WpOptionIncidentStore;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies route registration, authorization, C1-C7 calendar CAS, D1-D5 private drafts, hold-owner privacy, and incident finalization.
 */
final class AdminCalendarAndIncidentHttpBoundaryTest extends TestCase {

	/**
	 * Deterministic test HMAC secret.
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-048-calendar-incident-boundary-secret-key';

	/**
	 * Trusted same-origin admin URL.
	 *
	 * @var string
	 */
	private const TEST_ORIGIN = 'https://clinic.example';

	/**
	 * Verifies route registration, manage_options/auth/HTTPS/Origin enforcement, and hold-owner privacy on calendar load.
	 */
	public function test_route_registration_capability_guards_and_hold_privacy_on_calendar_load(): void {
		$actor_id  = 42;
		$logged_in = false;
		$can_admin = false;
		$active    = true;

		$state    = $this->create_shared_state();
		$doc_bin  = Uuid::generate_v4_binary();
		$doc_uuid = Uuid::from_binary( $doc_bin );
		$state->seed_doctor( $doc_bin, 7, 3 );
		$state->add_slot( $doc_bin, '2030-06-02', '09:00:00', SlotState::AVAILABLE, 1, true, 'SecretPatientContext99' );
		$state->add_slot( $doc_bin, '2030-06-02', '09:30:00', SlotState::BOOKED, 1, false );

		$registry = $this->build_route_registry( $state, $actor_id, $logged_in, $can_admin, $active );

		$by_key = [];
		foreach ( $registry->get_routes() as $definition ) {
			$methods = is_array( $definition->methods() ) ? implode( ',', $definition->methods() ) : (string) $definition->methods();
			$by_key[ $methods . ' ' . $definition->route() ] = $definition;
			$this->assertTrue( $definition->is_admin(), 'Every IMP-048 route must require manage_options admin guard.' );
		}

		$expected_routes = [
			'GET /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/calendar',
			'PUT /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/calendar',
			'POST /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/drafts/start',
			'GET /admin/drafts/(?P<draft_id>[0-9a-fA-F-]{36})',
			'PUT /admin/drafts/(?P<draft_id>[0-9a-fA-F-]{36})',
			'POST /admin/drafts/(?P<draft_id>[0-9a-fA-F-]{36})/rebase',
			'DELETE /admin/drafts/(?P<draft_id>[0-9a-fA-F-]{36})',
			'POST /admin/drafts/(?P<draft_id>[0-9a-fA-F-]{36})/save',
			'POST /admin/drafts/cleanup',
			'GET /admin/incidents/needs-review',
			'GET /admin/incidents/needs-review/diagnostics',
			'POST /admin/incidents/needs-review/(?P<slot_id>[0-9a-fA-F-]{36})/finalize',
		];

		foreach ( $expected_routes as $route_key ) {
			$this->assertArrayHasKey( $route_key, $by_key, 'Missing registered route: ' . $route_key );
		}

		// Auth & capability enforcement.
		$cal_route = $by_key['GET /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/calendar'];
		$this->with_https(
			true,
			function () use ( $cal_route, &$logged_in, &$can_admin, $doc_uuid ): void {
				$logged_in = false;
				$can_admin = false;
				$unauth    = ( $cal_route->callback() )( $this->fake_request( 'GET', [], [ 'doctor_id' => $doc_uuid ] ) );
				$this->assertInstanceOf( SafeErrorEnvelope::class, $unauth );
				$this->assertSame( 401, $unauth->status() );

				$logged_in = true;
				$non_admin = ( $cal_route->callback() )( $this->fake_request( 'GET', [], [ 'doctor_id' => $doc_uuid ] ) );
				$this->assertInstanceOf( SafeErrorEnvelope::class, $non_admin );
				$this->assertSame( 403, $non_admin->status() );
			}
		);

		$logged_in = true;
		$can_admin = true;

		// Cross-origin save rejected even for manage_options user.
		$cross_origin = $this->dispatch_route(
			$by_key['PUT /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/calendar'],
			$this->fake_request(
				'PUT',
				[
					'selections'               => [],
					'base_revision'            => 7,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ],
				[ 'Origin' => 'https://attacker.example' ]
			),
			true
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $cross_origin );
		$this->assertSame( 403, $cross_origin->status() );
		$this->assertSame( 'mc_origin_forbidden', $cross_origin->code() );

		// Calendar load distinguishes held vs booked vs unconfigured without leaking drafts or hold-owner identity.
		$loaded = $this->dispatch(
			$registry,
			'GET',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request( 'GET', [], [ 'doctor_id' => $doc_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $loaded );
		$this->assertSame( '"7:3"', $loaded->headers()['ETag'] );
		$this->assertSame( '7', $loaded->headers()['X-MC-Calendar-Revision'] );
		$this->assertSame( '3', $loaded->headers()['X-MC-Scheduling-Revision'] );

		$calendar = $loaded->data()['calendar'];
		$this->assertSame( 7, $calendar['revision'] );
		$this->assertSame( 3, $calendar['scheduling_revision'] );
		$this->assertArrayNotHasKey( 'draft', $loaded->data() );
		$this->assertArrayNotHasKey( 'drafts', $loaded->data() );

		$held_found = false;
		foreach ( $calendar['slots'] as $cell ) {
			if ( '2030-06-02' === $cell['local_date'] && '09:00' === $cell['local_time'] ) {
				$held_found = true;
				$this->assertSame( SlotState::DERIVED_HELD, $cell['effective_state'] );
				$this->assertTrue( $cell['is_held'] );
			}
			$this->assertArrayNotHasKey( 'context_hash', $cell );
			$this->assertArrayNotHasKey( 'hold_token_hash', $cell );
		}
		$this->assertTrue( $held_found );

		$this->assertNoLeaks( $loaded->data(), [ 'SecretPatientContext99', 'context_hash', 'hold_token_hash', 'tab_nonce' ] );
	}

	/**
	 * Verifies C1-C4 and C7 HTTP calendar save CAS revision conflict & no-op semantics.
	 */
	public function test_c1_c4_and_c7_calendar_save_concurrency_and_noop_semantics(): void {
		$actor_id  = 42;
		$logged_in = true;
		$can_admin = true;
		$active    = true;

		$state    = $this->create_shared_state();
		$doc_bin  = Uuid::generate_v4_binary();
		$doc_uuid = Uuid::from_binary( $doc_bin );
		$state->seed_doctor( $doc_bin, 7, 3 );
		$registry = $this->build_route_registry( $state, $actor_id, $logged_in, $can_admin, $active );

		// C1 / C2: Admin X (42) saves against base_revision 7 -> commits revision 8.
		$save_x = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request(
				'PUT',
				[
					'selections'               => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:00',
						],
					],
					'base_revision'            => 7,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $save_x );
		$this->assertTrue( $save_x->data()['changed'] );
		$this->assertSame( 8, $save_x->data()['current_revision'] );
		$this->assertSame( '"8:3"', $save_x->headers()['ETag'] );

		// C7: Saving identical normalized selection against revision 8 returns 200 changed=false without bumping revision.
		$noop = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request(
				'PUT',
				[
					'selections'               => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:00',
							'enabled'    => true,
						],
					],
					'base_revision'            => 8,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $noop );
		$this->assertFalse( $noop->data()['changed'] );
		$this->assertSame( 8, $noop->data()['current_revision'] );

		// C1 / C3: Admin Y (99) delivers stale save with base_revision=7 -> 409 calendar_conflict with reload_path, no slot mutation.
		$actor_id       = 99;
		$slots_snapshot = $state->slots;
		$stale_y        = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request(
				'PUT',
				[
					'selections'               => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:30',
						],
					],
					'base_revision'            => 7,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_y );
		$this->assertSame( 409, $stale_y->status() );
		$this->assertSame( 'mc_calendar_conflict', $stale_y->code() );
		$this->assertSame( 8, $stale_y->data()['current_revision'] );
		$this->assertSame( 3, $stale_y->data()['current_scheduling_revision'] );
		$this->assertSame( '/mahan-clinic/v1/admin/doctors/' . $doc_uuid . '/calendar', $stale_y->data()['reload_path'] );
		$this->assertSame( $slots_snapshot, $state->slots );

		// C4: Bump global scheduling_revision to 4 and doctor revision to 9 -> old scheduling base gets 409.
		$state->scheduling_settings['revision']   = 4;
		$state->revisions[ $doc_bin ]['revision'] = 9;
		$stale_sched                              = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request(
				'PUT',
				[
					'selections'               => [],
					'base_revision'            => 8,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_sched );
		$this->assertSame( 409, $stale_sched->status() );
		$this->assertSame( 'mc_calendar_conflict', $stale_sched->code() );
		$this->assertSame( 9, $stale_sched->data()['current_revision'] );
		$this->assertSame( 4, $stale_sched->data()['current_scheduling_revision'] );
	}

	/**
	 * Verifies C6 and D1-D5 private tab draft lifecycle, If-Match CAS, owner isolation, discard, and expiry cleanup.
	 */
	public function test_c6_and_d1_d5_draft_lifecycle_if_match_isolation_and_expiry(): void {
		$actor_id  = 42;
		$logged_in = true;
		$can_admin = true;
		$active    = true;

		$state    = $this->create_shared_state();
		$doc_bin  = Uuid::generate_v4_binary();
		$doc_uuid = Uuid::from_binary( $doc_bin );
		$state->seed_doctor( $doc_bin, 7, 3 );
		$registry = $this->build_route_registry( $state, $actor_id, $logged_in, $can_admin, $active );

		// D1 + D3: Owner 42 starts Tab 1 draft -> 201 Created, receives X-MC-Draft-Tab-Secret & HttpOnly cookie (never in JSON body!).
		$start_1 = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doc_uuid . '/drafts/start',
			$this->fake_request( 'POST', [], [ 'doctor_id' => $doc_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $start_1 );
		$this->assertSame( 201, $start_1->status() );
		$this->assertFalse( $start_1->data()['resumed'] );
		$draft1_id = $start_1->data()['draft']['draft_id'];
		$secret1   = $start_1->headers()[ DraftTabSecretRequest::HEADER_TAB_SECRET ] ?? '';
		$this->assertNotSame( '', $secret1 );
		$this->assertStringContainsString( 'HttpOnly; SameSite=Strict; Secure', $start_1->headers()['Set-Cookie'] );
		$this->assertSame( '"1"', $start_1->headers()['ETag'] );
		$this->assertNoLeaks( $start_1->data(), [ $secret1, 'tab_nonce_hash' ] );

		// D3: Same user starts Tab 2 without Tab 1 secret -> distinct second draft created.
		$start_2 = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doc_uuid . '/drafts/start',
			$this->fake_request( 'POST', [], [ 'doctor_id' => $doc_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $start_2 );
		$draft2_id = $start_2->data()['draft']['draft_id'];
		$secret2   = $start_2->headers()[ DraftTabSecretRequest::HEADER_TAB_SECRET ] ?? '';
		$this->assertNotSame( $draft1_id, $draft2_id );
		$this->assertNotSame( $secret1, $secret2 );

		// D3: Missing If-Match header on update fails 400 mc_invalid_if_match.
		$no_if_match = $this->dispatch(
			$registry,
			'PUT',
			'/admin/drafts/' . $draft1_id,
			$this->fake_request(
				'PUT',
				[
					'selection' => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:00',
							'enabled'    => true,
						],
					],
				],
				[ 'draft_id' => $draft1_id ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1 ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $no_if_match );
		$this->assertSame( 400, $no_if_match->status() );
		$this->assertSame( 'mc_invalid_if_match', $no_if_match->code() );

		// D1: Update Tab 1 with If-Match: "1" succeeds -> draft_revision = 2, saved calendar still untouched.
		$updated_1 = $this->dispatch(
			$registry,
			'PUT',
			'/admin/drafts/' . $draft1_id,
			$this->fake_request(
				'PUT',
				[
					'selection' => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:00',
							'enabled'    => true,
						],
					],
				],
				[ 'draft_id' => $draft1_id ],
				[
					DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1,
					'If-Match' => '"1"',
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $updated_1 );
		$this->assertSame( 2, $updated_1->data()['draft']['draft_revision'] );
		$this->assertSame( '"2"', $updated_1->headers()['ETag'] );
		$this->assertSame( [], $state->slots, 'Public/saved slots must stay untouched while draft is edited.' );

		// D3: Stale same-tab autosave using If-Match: "1" returns 409 mc_draft_conflict.
		$stale_autosave = $this->dispatch(
			$registry,
			'PUT',
			'/admin/drafts/' . $draft1_id,
			$this->fake_request(
				'PUT',
				[ 'selection' => [] ],
				[ 'draft_id' => $draft1_id ],
				[
					DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1,
					'If-Match' => '"1"',
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_autosave );
		$this->assertSame( 409, $stale_autosave->status() );
		$this->assertSame( 'mc_draft_conflict', $stale_autosave->code() );
		$this->assertSame( 2, $stale_autosave->data()['current_draft_revision'] );

		// D1: Simulated page refresh in Tab 1 with same secret resumes existing draft (200 resumed=true) without touching Tab 2.
		$resumed_1 = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doc_uuid . '/drafts/start',
			$this->fake_request(
				'POST',
				[],
				[ 'doctor_id' => $doc_uuid ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1 ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $resumed_1 );
		$this->assertSame( 200, $resumed_1->status() );
		$this->assertTrue( $resumed_1->data()['resumed'] );
		$this->assertSame( $draft1_id, $resumed_1->data()['draft']['draft_id'] );
		$this->assertCount( 1, $resumed_1->data()['draft']['selection'] );

		// D4: Admin Y (99) trying to read/update/discard Admin X's draft EVEN with secret1 gets 404 mc_draft_not_found.
		$actor_id   = 99;
		$other_load = $this->dispatch(
			$registry,
			'GET',
			'/admin/drafts/' . $draft1_id,
			$this->fake_request(
				'GET',
				[],
				[ 'draft_id' => $draft1_id ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1 ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $other_load );
		$this->assertSame( 404, $other_load->status() );
		$this->assertSame( 'mc_draft_not_found', $other_load->code() );

		// C6: Admin Y saves D8 -> Owner X attempts POST /save on draft1 -> 409 calendar_conflict, draft1 stays private.
		$save_y = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doc_uuid . '/calendar',
			$this->fake_request(
				'PUT',
				[
					'selections'               => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:30',
						],
					],
					'base_revision'            => 7,
					'base_scheduling_revision' => 3,
				],
				[ 'doctor_id' => $doc_uuid ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $save_y );
		$this->assertSame( 8, $save_y->data()['current_revision'] );

		$actor_id         = 42;
		$stale_draft_save = $this->dispatch(
			$registry,
			'POST',
			'/admin/drafts/' . $draft1_id . '/save',
			$this->fake_request(
				'POST',
				[],
				[ 'draft_id' => $draft1_id ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1 ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_draft_save );
		$this->assertSame( 409, $stale_draft_save->status() );
		$this->assertSame( 'mc_calendar_conflict', $stale_draft_save->code() );

		// Draft 1 still loads for owner X via per-draft cookie and shows stale on resume.
		$reloaded_1 = $this->dispatch(
			$registry,
			'GET',
			'/admin/drafts/' . $draft1_id,
			$this->fake_request(
				'GET',
				[],
				[ 'draft_id' => $draft1_id ],
				[],
				[ DraftTabSecretRequest::cookie_name( $draft1_id ) => $secret1 ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $reloaded_1 );
		$this->assertSame( 2, $reloaded_1->data()['draft']['draft_revision'] );

		// C6: Owner X rebases Draft 1 onto D8 / sched 3 with If-Match: "2" -> draft_revision = 3, then saves -> deletes Draft 1 only.
		$rebased_1 = $this->dispatch(
			$registry,
			'POST',
			'/admin/drafts/' . $draft1_id . '/rebase',
			$this->fake_request(
				'POST',
				[
					'selection'                => [
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:00',
							'enabled'    => true,
						],
						[
							'local_date' => '2030-06-02',
							'local_time' => '09:30',
							'enabled'    => true,
						],
					],
					'base_revision'            => 8,
					'base_scheduling_revision' => 3,
				],
				[ 'draft_id' => $draft1_id ],
				[
					DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1,
					'If-Match' => '"2"',
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $rebased_1 );
		$this->assertSame( 3, $rebased_1->data()['draft']['draft_revision'] );
		$this->assertSame( 8, $rebased_1->data()['draft']['base_revision'] );

		$saved_from_draft = $this->dispatch(
			$registry,
			'POST',
			'/admin/drafts/' . $draft1_id . '/save',
			$this->fake_request(
				'POST',
				[],
				[ 'draft_id' => $draft1_id ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret1 ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $saved_from_draft );
		$this->assertTrue( $saved_from_draft->data()['draft_deleted'] );
		$this->assertSame( 9, $saved_from_draft->data()['current_revision'] );

		// Tab 2 draft remained completely untouched by Tab 1 save and can be discarded cleanly (D2) without affecting slots.
		$slots_before_discard = $state->slots;
		$discarded_2          = $this->dispatch(
			$registry,
			'DELETE',
			'/admin/drafts/' . $draft2_id,
			$this->fake_request(
				'DELETE',
				[],
				[ 'draft_id' => $draft2_id ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $secret2 ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $discarded_2 );
		$this->assertTrue( $discarded_2->data()['discarded'] );
		$this->assertSame( $slots_before_discard, $state->slots );

		// D5: Expired draft cleanup deletes expired row idempotently without affecting saved slots.
		$exp_start                              = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doc_uuid . '/drafts/start',
			$this->fake_request( 'POST', [], [ 'doctor_id' => $doc_uuid ] )
		);
		$exp_id                                 = Uuid::to_binary( $exp_start->data()['draft']['draft_id'] );
		$exp_sec                                = $exp_start->headers()[ DraftTabSecretRequest::HEADER_TAB_SECRET ];
		$state->drafts[ $exp_id ]['expires_at'] = '2029-01-01 00:00:00.000000';

		$cleanup_1 = $this->dispatch( $registry, 'POST', '/admin/drafts/cleanup', $this->fake_request( 'POST' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $cleanup_1 );
		$this->assertSame( 1, $cleanup_1->data()['deleted_count'] );

		$cleanup_2 = $this->dispatch( $registry, 'POST', '/admin/drafts/cleanup', $this->fake_request( 'POST' ) );
		$this->assertSame( 0, $cleanup_2->data()['deleted_count'] );
		$this->assertSame( $slots_before_discard, $state->slots );

		// Resuming with old secret after expiry creates a fresh draft cleanly.
		$restarted = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doc_uuid . '/drafts/start',
			$this->fake_request(
				'POST',
				[],
				[ 'doctor_id' => $doc_uuid ],
				[ DraftTabSecretRequest::HEADER_TAB_SECRET => $exp_sec ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $restarted );
		$this->assertSame( 201, $restarted->status() );
		$this->assertFalse( $restarted->data()['resumed'] );
	}

	/**
	 * Verifies needs_review_locked list, redacted diagnostics, booked|unavailable-only finalization, and conflict guards.
	 */
	public function test_needs_review_diagnostics_and_strict_booked_or_unavailable_finalization(): void {
		$actor_id  = 42;
		$logged_in = true;
		$can_admin = true;
		$active    = true;

		$state    = $this->create_shared_state();
		$doc_bin  = Uuid::generate_v4_binary();
		$doc_uuid = Uuid::from_binary( $doc_bin );
		$state->seed_doctor( $doc_bin, 7, 3 );

		$slot1_bin  = $state->add_slot( $doc_bin, '2030-06-03', '10:00:00', SlotState::NEEDS_REVIEW_LOCKED, 1, false );
		$slot1_uuid = Uuid::from_binary( $slot1_bin );
		$slot2_bin  = $state->add_slot( $doc_bin, '2029-01-01', '10:00:00', SlotState::NEEDS_REVIEW_LOCKED, 1, false );
		$slot2_uuid = Uuid::from_binary( $slot2_bin );

		$registry = $this->build_route_registry( $state, $actor_id, $logged_in, $can_admin, $active );

		// List future + past needs_review_locked slots.
		$all_res = $this->dispatch(
			$registry,
			'GET',
			'/admin/incidents/needs-review',
			$this->fake_request( 'GET', [], [], [], [], [ 'doctor_id' => $doc_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $all_res );
		$this->assertSame( 2, $all_res->data()['total_count'] );
		$this->assertSame( [ SlotState::BOOKED, SlotState::UNAVAILABLE ], $all_res->data()['slots'][0]['allowed_final_states'] );

		// Filter include_past=false returns future unresolved slot only.
		$future_only = $this->dispatch(
			$registry,
			'GET',
			'/admin/incidents/needs-review',
			$this->fake_request(
				'GET',
				[],
				[],
				[],
				[],
				[
					'doctor_id'    => $doc_uuid,
					'include_past' => 'false',
				]
			)
		);
		$this->assertSame( 1, $future_only->data()['total_count'] );
		$this->assertSame( $slot1_uuid, $future_only->data()['slots'][0]['slot_id'] );

		// Diagnostics returns counts without any customer or CRM secrets.
		$diag = $this->dispatch(
			$registry,
			'GET',
			'/admin/incidents/needs-review/diagnostics',
			$this->fake_request( 'GET', [], [], [], [], [ 'doctor_id' => $doc_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $diag );
		$this->assertSame( 2, $diag->data()['diagnostics']['total_locked_count'] );
		$this->assertSame( 1, $diag->data()['diagnostics']['future_locked_count'] );
		$this->assertSame( 1, $diag->data()['diagnostics']['past_pending_cleanup_count'] );

		// Attempt to reopen to 'available' strictly rejected (400 mc_invalid_target_state).
		foreach ( [ SlotState::AVAILABLE, 'held', 'delete', SlotState::BOOKING_IN_PROGRESS ] as $invalid_state ) {
			$rejected = $this->dispatch(
				$registry,
				'POST',
				'/admin/incidents/needs-review/' . $slot1_uuid . '/finalize',
				$this->fake_request( 'POST', [ 'target_state' => $invalid_state ], [ 'slot_id' => $slot1_uuid ] )
			);
			$this->assertInstanceOf( SafeErrorEnvelope::class, $rejected );
			$this->assertSame( 400, $rejected->status() );
			$this->assertSame( 'mc_invalid_target_state', $rejected->code() );
		}

		// Finalize slot 1 to booked -> succeeds 200, increments doctor revision, logs redacted audit entry.
		$final_booked = $this->dispatch(
			$registry,
			'POST',
			'/admin/incidents/needs-review/' . $slot1_uuid . '/finalize',
			$this->fake_request(
				'POST',
				[
					'target_state' => SlotState::BOOKED,
					'doctor_id'    => $doc_uuid,
				],
				[ 'slot_id' => $slot1_uuid ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $final_booked );
		$this->assertSame( SlotState::BOOKED, $final_booked->data()['result']['final_state'] );
		$this->assertTrue( $final_booked->data()['result']['enabled'] );
		$this->assertSame( 8, $final_booked->data()['result']['doctor_revision'] );

		// Re-finalizing slot 1 rejected cleanly with 409 mc_slot_not_needs_review.
		$refinal = $this->dispatch(
			$registry,
			'POST',
			'/admin/incidents/needs-review/' . $slot1_uuid . '/finalize',
			$this->fake_request( 'POST', [ 'target_state' => SlotState::UNAVAILABLE ], [ 'slot_id' => $slot1_uuid ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $refinal );
		$this->assertSame( 409, $refinal->status() );
		$this->assertSame( 'mc_slot_not_needs_review', $refinal->code() );

		// Finalize slot 2 to unavailable -> succeeds 200 with enabled=false.
		$final_unavail = $this->dispatch(
			$registry,
			'POST',
			'/admin/incidents/needs-review/' . $slot2_uuid . '/finalize',
			$this->fake_request( 'POST', [ 'target_state' => SlotState::UNAVAILABLE ], [ 'slot_id' => $slot2_uuid ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $final_unavail );
		$this->assertSame( SlotState::UNAVAILABLE, $final_unavail->data()['result']['final_state'] );
		$this->assertFalse( $final_unavail->data()['result']['enabled'] );
	}

	/**
	 * Dispatches a simulated HTTP request against a matching RouteRegistry definition.
	 *
	 * @param RouteRegistry $registry Route registry.
	 * @param string        $method   HTTP method.
	 * @param string        $path     Concrete path under /mahan-clinic/v1.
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
	 * Executes route handler under controlled HTTPS environment.
	 *
	 * @param RouteDefinition $definition Route definition.
	 * @param object          $request    Fake request.
	 * @param bool            $is_https   Whether HTTPS is active.
	 * @return mixed
	 */
	private function dispatch_route( RouteDefinition $definition, object $request, bool $is_https ) {
		return $this->with_https(
			$is_https,
			static function () use ( $definition, $request ) {
				$prev_cookie = $_COOKIE;
				if ( method_exists( $request, 'get_cookies' ) ) {
					$_COOKIE = array_merge( $_COOKIE, $request->get_cookies() );
				}

				try {
					$perm = ( $definition->permission_callback() )( $request );
					if ( true !== $perm ) {
						return $perm;
					}

					return ( $definition->callback() )( $request );
				} finally {
					$_COOKIE = $prev_cookie;
				}
			}
		);
	}

	/**
	 * Runs callback while temporarily toggling $_SERVER['HTTPS'] and restoring it cleanly.
	 *
	 * @param bool     $is_https HTTPS state.
	 * @param callable $callback Callback to invoke.
	 * @return mixed
	 */
	private function with_https( bool $is_https, callable $callback ) {
		$previous_https = $_SERVER['HTTPS'] ?? null;
		if ( $is_https ) {
			$_SERVER['HTTPS'] = 'on';
		} else {
			unset( $_SERVER['HTTPS'] );
		}

		try {
			return $callback();
		} finally {
			if ( null === $previous_https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $previous_https;
			}
		}
	}

	/**
	 * Builds a WP_REST_Request-compatible request stub including optional cookies and query parameters.
	 *
	 * @param string                $method       HTTP method.
	 * @param array<string, mixed>  $json_params  JSON payload body.
	 * @param array<string, string> $url_params   URL route params.
	 * @param array<string, string> $headers      Extra HTTP headers.
	 * @param array<string, string> $cookies      HTTP cookies map.
	 * @param array<string, string> $query_params HTTP query params.
	 * @return object
	 */
	private function fake_request(
		string $method,
		array $json_params = [],
		array $url_params = [],
		array $headers = [],
		array $cookies = [],
		array $query_params = []
	): object {
		$merged_headers = array_merge(
			[
				'Origin' => self::TEST_ORIGIN,
			],
			$headers
		);

		if ( [] !== $cookies ) {
			$cookie_pairs = [];
			foreach ( $cookies as $name => $val ) {
				$cookie_pairs[] = $name . '=' . rawurlencode( $val );
			}
			$merged_headers['Cookie'] = implode( '; ', $cookie_pairs );
		}

		return new class( $method, $json_params, $url_params, $query_params, $merged_headers, $cookies ) {
			/**
			 * HTTP method.
			 *
			 * @var string
			 */
			private string $method;

			/**
			 * JSON payload params.
			 *
			 * @var array<string, mixed>
			 */
			private array $json_params;

			/**
			 * Route URL params.
			 *
			 * @var array<string, string>
			 */
			private array $url_params;

			/**
			 * Query params.
			 *
			 * @var array<string, string>
			 */
			private array $query_params;

			/**
			 * HTTP headers.
			 *
			 * @var array<string, string>
			 */
			private array $headers;

			/**
			 * HTTP cookies map.
			 *
			 * @var array<string, string>
			 */
			private array $cookies;

			/**
			 * Constructor.
			 *
			 * @param string                $method       HTTP method.
			 * @param array<string, mixed>  $json_params  JSON params.
			 * @param array<string, string> $url_params   URL params.
			 * @param array<string, string> $query_params Query params.
			 * @param array<string, string> $headers      HTTP headers.
			 * @param array<string, string> $cookies      HTTP cookies.
			 */
			public function __construct(
				string $method,
				array $json_params,
				array $url_params,
				array $query_params,
				array $headers,
				array $cookies
			) {
				$this->method       = $method;
				$this->json_params  = $json_params;
				$this->url_params   = $url_params;
				$this->query_params = $query_params;
				$this->headers      = $headers;
				$this->cookies      = $cookies;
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
			 * Returns HTTP headers map.
			 *
			 * @return array<string, string>
			 */
			public function get_headers(): array {
				return $this->headers;
			}

			/**
			 * Returns JSON body params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_json_params(): array {
				return $this->json_params;
			}

			/**
			 * Returns URL route params.
			 *
			 * @return array<string, string>
			 */
			public function get_url_params(): array {
				return $this->url_params;
			}

			/**
			 * Returns HTTP cookies map.
			 *
			 * @return array<string, string>
			 */
			public function get_cookies(): array {
				return $this->cookies;
			}

			/**
			 * Returns merged route, query, and JSON params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_params(): array {
				return array_merge( $this->query_params, $this->json_params, $this->url_params );
			}
		};
	}

	/**
	 * Verifies that none of the sensitive strings appear anywhere in encoded HTTP output.
	 *
	 * @param mixed    $payload    Response payload.
	 * @param string[] $substrings Sensitive values.
	 * @return void
	 */
	private function assertNoLeaks( $payload, array $substrings ): void {
		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload )
			: json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone unit-test fallback.
		$this->assertIsString( $encoded );

		foreach ( $substrings as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded );
		}
	}

	/**
	 * Wires IMP-048 calendar, draft, and needs-review controllers onto RouteRegistry.
	 *
	 * @param object $state     Shared in-memory DB state.
	 * @param int    $actor_id  Acting WordPress user ID reference.
	 * @param bool   $logged_in Authentication flag reference.
	 * @param bool   $can_admin manage_options capability reference.
	 * @param bool   $active    Plugin active flag reference.
	 * @return RouteRegistry
	 */
	private function build_route_registry( object $state, int &$actor_id, bool &$logged_in, bool &$can_admin, bool &$active ): RouteRegistry {
		$cap_guard = new CapabilityGuard(
			static function ( string $cap ) use ( &$can_admin ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $can_admin;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$active_check = static function () use ( &$active ): bool {
			return $active;
		};

		$middleware = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::TEST_ORIGIN ] ),
			new FormContextManager( self::TEST_SECRET ),
			new RateLimiter( new InMemoryRateLimitStore() ),
			new SingleUseCaptchaBinding( new InMemoryChallengeStore() ),
			$active_check
		);

		$config = new NonSecretConfig(
			static function ( string $name, $fallback = null ) use ( $state ) {
				if ( NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ) {
					return $state->maintenance_mode;
				}
				return $fallback;
			},
			static function () use ( $state ): string {
				return $state->wp_timezone;
			},
			'wp_'
		);

		$transactions  = new TransactionRunner( $state );
		$doctor_repo   = new DoctorRepository( $state, $config );
		$settings_repo = new SchedulingSettingsRepository( $state, $config );
		$slot_repo     = new DoctorSlotRepository( $state, $config );
		$hold_repo     = new SlotHoldRepository( $state, $config );
		$draft_repo    = new CalendarDraftRepository( $state, $config );
		$invalidator   = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $transactions, $doctor_repo );
		$tz_authority  = new TimezoneAuthority( $config );

		$actor_provider = static function () use ( &$actor_id ): int {
			return $actor_id;
		};
		$utc_provider   = static function () use ( $state ): DateTimeImmutable {
			return new DateTimeImmutable( $state->utc_now, new DateTimeZone( 'UTC' ) );
		};

		$calendar_service = new DoctorCalendarService(
			$state,
			$doctor_repo,
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$invalidator,
			$transactions,
			$cap_guard,
			$tz_authority,
			$actor_provider,
			$utc_provider,
			$draft_repo
		);

		$draft_service = new CalendarDraftService(
			$state,
			$draft_repo,
			$calendar_service,
			$settings_repo,
			$transactions,
			$cap_guard,
			$tz_authority,
			$actor_provider,
			$utc_provider
		);

		$incident_logger  = new IncidentLogger( new WpOptionIncidentStore() );
		$incident_service = new NeedsReviewIncidentService(
			$state,
			$transactions,
			$slot_repo,
			$doctor_repo,
			$settings_repo,
			$cap_guard,
			$tz_authority,
			$incident_logger,
			$actor_provider,
			$utc_provider
		);

		$routes = new RouteRegistry( $cap_guard, $active_check );

		$registrar = new AdminCalendarAndIncidentRoutes(
			$middleware,
			new AdminCalendarController( $middleware, $calendar_service ),
			new AdminCalendarDraftsController( $middleware, $draft_service ),
			new AdminNeedsReviewController( $middleware, $incident_service )
		);

		$registrar->register_routes( $routes );

		return $routes;
	}

	/**
	 * Creates an in-memory database fake supporting calendar revisions, slots, holds, drafts, and scheduling settings.
	 *
	 * @return object
	 */
	private function create_shared_state(): object {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Simulated WordPress timezone string.
			 *
			 * @var string
			 */
			public string $wp_timezone = 'Asia/Tehran';

			/**
			 * Simulated maintenance mode flag.
			 *
			 * @var bool
			 */
			public bool $maintenance_mode = false;

			/**
			 * Simulated current UTC instant.
			 *
			 * @var string
			 */
			public string $utc_now = '2030-06-01 04:00:00.000000';

			/**
			 * Scheduling settings singleton row.
			 *
			 * @var array<string, mixed>
			 */
			public array $scheduling_settings = [
				'settings_id'      => 1,
				'duration_minutes' => 30,
				'day_start'        => '09:00',
				'day_end'          => '11:00',
				'site_timezone'    => 'Asia/Tehran',
				'revision'         => 3,
				'created_at'       => '2030-05-01 00:00:00.000000',
				'updated_at'       => '2030-05-01 00:00:00.000000',
			];

			/**
			 * Doctors table indexed by binary UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Calendar revisions indexed by binary doctor UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Doctor slots indexed by binary slot UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Slot holds indexed by binary slot UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Calendar drafts indexed by binary draft UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Active transaction depth.
			 *
			 * @var int
			 */
			private int $tx_depth = 0;

			/**
			 * Seeds a doctor row and calendar revision record.
			 *
			 * @param string $doctor_bin Doctor 16-byte binary UUID.
			 * @param int    $revision   Doctor calendar revision.
			 * @param int    $sched_rev  Global scheduling revision.
			 * @return void
			 */
			public function seed_doctor( string $doctor_bin, int $revision, int $sched_rev ): void {
				$this->doctors[ $doctor_bin ]   = [
					'doctor_id'  => $doctor_bin,
					'name_fa'    => 'دکتر',
					'name_ar'    => 'طبيب',
					'name_en'    => 'Dr. Test',
					'is_active'  => 1,
					'created_at' => $this->utc_now,
					'updated_at' => $this->utc_now,
				];
				$this->revisions[ $doctor_bin ] = [
					'doctor_id'           => $doctor_bin,
					'revision'            => $revision,
					'scheduling_revision' => $sched_rev,
					'updated_by_user_id'  => 42,
					'updated_at'          => $this->utc_now,
				];
			}

			/**
			 * Seeds a slot row and optional active hold row.
			 *
			 * @param string      $doctor_bin   Doctor binary UUID.
			 * @param string      $local_date   YYYY-MM-DD local date.
			 * @param string      $local_time   HH:mm:ss local start time.
			 * @param string      $state        Persisted SlotState value.
			 * @param int         $enabled      Enabled flag (1 or 0).
			 * @param bool        $with_hold    Whether to create an unexpired hold.
			 * @param string|null $secret_ctx   Optional context secret seed (must never leak via HTTP).
			 * @return string Binary slot UUID.
			 */
			public function add_slot(
				string $doctor_bin,
				string $local_date,
				string $local_time,
				string $state,
				int $enabled,
				bool $with_hold,
				?string $secret_ctx = null
			): string {
				$slot_bin = Uuid::generate_v4_binary();
				$tz       = new DateTimeZone( $this->wp_timezone );
				$start    = new DateTimeImmutable( $local_date . ' ' . $local_time, $tz );
				$end      = $start->modify( '+30 minutes' );

				$this->slots[ $slot_bin ] = [
					'slot_id'           => $slot_bin,
					'doctor_id'         => $doctor_bin,
					'local_date'        => $local_date,
					'local_start_time'  => $local_time,
					'starts_at_utc'     => $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ),
					'ends_at_utc'       => $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ),
					'state'             => $state,
					'enabled'           => $enabled,
					'commit_token_hash' => SlotState::BOOKING_IN_PROGRESS === $state ? str_repeat( "\x01", 32 ) : null,
					'commit_started_at' => SlotState::BOOKING_IN_PROGRESS === $state ? $this->utc_now : null,
					'commit_expires_at' => SlotState::BOOKING_IN_PROGRESS === $state ? '2030-06-01 04:05:00.000000' : null,
					'created_at'        => $this->utc_now,
					'updated_at'        => $this->utc_now,
				];

				if ( $with_hold ) {
					$this->holds[ $slot_bin ] = [
						'slot_id'         => $slot_bin,
						'context_hash'    => hash( 'sha256', $secret_ctx ?? 'hold-context', true ),
						'hold_token_hash' => hash( 'sha256', 'hold-token', true ),
						'issued_at'       => $this->utc_now,
						'expires_at'      => '2030-06-01 04:10:00.000000',
					];
				}

				return $slot_bin;
			}

			/**
			 * Executes raw SQL statements cleanly.
			 *
			 * @param string $sql SQL statement.
			 * @return int
			 */
			public function query( string $sql ): int {
				return $this->execute( $sql, [] );
			}

			/**
			 * Queries scalar value.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				$norm = $this->normalize_sql( $sql );
				if ( false !== stripos( $norm, '@@session.time_zone' ) ) {
					return '+00:00';
				}
				if ( false !== stripos( $norm, 'UTC_TIMESTAMP' ) ) {
					return $this->utc_now;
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
				unset( $suppress );
				return false;
			}

			/**
			 * Executes parameterized INSERT, UPDATE, DELETE, and transaction SQL.
			 *
			 * @param string            $sql    Parameterized SQL statement.
			 * @param array<int, mixed> $params Positional bound values.
			 * @return int Affected rows.
			 */
			public function execute( string $sql, array $params = [] ): int {
				$norm = $this->normalize_sql( $sql );

				if ( $this->starts_with( $norm, 'START TRANSACTION' ) || 'BEGIN' === strtoupper( $norm ) ) {
					++$this->tx_depth;
					return 0;
				}
				if ( $this->starts_with( $norm, 'COMMIT' ) || $this->starts_with( $norm, 'ROLLBACK' ) ) {
					$this->tx_depth = max( 0, $this->tx_depth - 1 );
					return 0;
				}
				if ( $this->starts_with( $norm, 'SET TIME_ZONE' ) ) {
					return 0;
				}

				// Calendar revisions writes.
				if ( false !== stripos( $norm, 'UPDATE wp_mc_calendar_revisions ' ) ) {
					$actor = $params[0] ?? null;
					$doc   = (string) $params[1];
					if ( isset( $this->revisions[ $doc ] ) ) {
						++$this->revisions[ $doc ]['revision'];
						$this->revisions[ $doc ]['updated_by_user_id'] = $actor;
						$this->revisions[ $doc ]['updated_at']         = $this->utc_now;
						return 1;
					}
					return 0;
				}

				// Slots writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_doctor_slots ' ) ) {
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
				if ( false !== stripos( $norm, 'UPDATE wp_mc_doctor_slots SET state =' ) ) {
					$next_state = (string) $params[0];
					$enabled    = (int) $params[1];
					$slot_id    = (string) $params[2];
					$prev_state = (string) $params[3];
					if ( isset( $this->slots[ $slot_id ] ) && $this->slots[ $slot_id ]['state'] === $prev_state ) {
						$this->slots[ $slot_id ]['state']      = $next_state;
						$this->slots[ $slot_id ]['enabled']    = $enabled;
						$this->slots[ $slot_id ]['updated_at'] = $this->utc_now;
						return 1;
					}
					return 0;
				}
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_doctor_slots ' ) ) {
					$slot_id = (string) $params[0];
					if ( isset( $this->slots[ $slot_id ] ) ) {
						unset( $this->slots[ $slot_id ] );
						return 1;
					}
					return 0;
				}

				// Holds writes.
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_slot_holds ' ) ) {
					$count = 0;
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ $slot_id ] ) ) {
							unset( $this->holds[ $slot_id ] );
							++$count;
						}
					}
					return $count;
				}

				// Calendar drafts writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_calendar_drafts ' ) ) {
					$draft_id                  = (string) $params[0];
					$expires                   = ( new DateTimeImmutable( $this->utc_now, new DateTimeZone( 'UTC' ) ) )->modify( '+' . (int) $params[7] . ' days' )->format( 'Y-m-d H:i:s.u' );
					$this->drafts[ $draft_id ] = [
						'draft_id'                 => $draft_id,
						'doctor_id'                => (string) $params[1],
						'owner_user_id'            => (int) $params[2],
						'tab_nonce_hash'           => (string) $params[3],
						'base_revision'            => (int) $params[4],
						'base_scheduling_revision' => (int) $params[5],
						'draft_revision'           => 1,
						'selection_json'           => (string) $params[6],
						'created_at'               => $this->utc_now,
						'updated_at'               => $this->utc_now,
						'expires_at'               => $expires,
					];
					return 1;
				}
				if ( false !== stripos( $norm, 'UPDATE wp_mc_calendar_drafts ' ) ) {
					$draft_id = (string) $params[4];
					$owner    = (int) $params[5];
					$tab_hash = (string) $params[6];
					$expected = (int) $params[7];
					if ( ! isset( $this->drafts[ $draft_id ] ) ) {
						return 0;
					}
					$row = $this->drafts[ $draft_id ];
					if ( $row['owner_user_id'] !== $owner || $row['tab_nonce_hash'] !== $tab_hash || $row['draft_revision'] !== $expected || $row['expires_at'] <= $this->utc_now ) {
						return 0;
					}
					$expires                                     = ( new DateTimeImmutable( $this->utc_now, new DateTimeZone( 'UTC' ) ) )->modify( '+' . (int) $params[3] . ' days' )->format( 'Y-m-d H:i:s.u' );
					$this->drafts[ $draft_id ]['selection_json'] = (string) $params[0];
					$this->drafts[ $draft_id ]['base_revision']  = (int) $params[1];
					$this->drafts[ $draft_id ]['base_scheduling_revision'] = (int) $params[2];
					++$this->drafts[ $draft_id ]['draft_revision'];
					$this->drafts[ $draft_id ]['updated_at'] = $this->utc_now;
					$this->drafts[ $draft_id ]['expires_at'] = $expires;
					return 1;
				}
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_calendar_drafts ' ) ) {
					if ( false !== stripos( $norm, 'WHERE expires_at <=' ) ) {
						$limit = (int) ( $params[0] ?? 100 );
						$count = 0;
						foreach ( $this->drafts as $id => $row ) {
							if ( $row['expires_at'] <= $this->utc_now && $count < $limit ) {
								unset( $this->drafts[ $id ] );
								++$count;
							}
						}
						return $count;
					}
					if ( 4 === count( $params ) ) {
						$id = (string) $params[0];
						if ( isset( $this->drafts[ $id ] )
							&& $this->drafts[ $id ]['doctor_id'] === $params[1]
							&& $this->drafts[ $id ]['owner_user_id'] === (int) $params[2]
							&& $this->drafts[ $id ]['tab_nonce_hash'] === $params[3]
						) {
							unset( $this->drafts[ $id ] );
							return 1;
						}
						return 0;
					}
					if ( 3 === count( $params ) && false !== stripos( $norm, 'WHERE draft_id =' ) ) {
						$id = (string) $params[0];
						if ( isset( $this->drafts[ $id ] )
							&& $this->drafts[ $id ]['owner_user_id'] === (int) $params[1]
							&& $this->drafts[ $id ]['tab_nonce_hash'] === $params[2]
						) {
							unset( $this->drafts[ $id ] );
							return 1;
						}
						return 0;
					}
					if ( 3 === count( $params ) ) {
						$count    = 0;
						$only_exp = false !== stripos( $norm, 'expires_at <=' );
						foreach ( $this->drafts as $id => $row ) {
							if ( $row['owner_user_id'] === (int) $params[0]
								&& $row['doctor_id'] === $params[1]
								&& $row['tab_nonce_hash'] === $params[2]
								&& ( ! $only_exp || $row['expires_at'] <= $this->utc_now )
							) {
								unset( $this->drafts[ $id ] );
								++$count;
							}
						}
						return $count;
					}
				}

				return 0;
			}

			/**
			 * Executes parameterized SELECT queries against in-memory state.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional bound values.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				$norm = $this->normalize_sql( $sql );

				if ( false !== stripos( $norm, 'FROM wp_mc_scheduling_settings' ) ) {
					return [ $this->scheduling_settings ];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_doctors' ) ) {
					return isset( $this->doctors[ $params[0] ] ) ? [ $this->doctors[ $params[0] ] ] : [];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_calendar_revisions' ) ) {
					return isset( $this->revisions[ $params[0] ] ) ? [ $this->revisions[ $params[0] ] ] : [];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_doctor_slots' ) ) {
					if ( false !== stripos( $norm, 'WHERE slot_id =' ) ) {
						return isset( $this->slots[ $params[0] ] ) ? [ $this->slots[ $params[0] ] ] : [];
					}
					if ( false !== stripos( $norm, 'WHERE state =' ) ) {
						$rows = [];
						foreach ( $this->slots as $slot ) {
							if ( $slot['state'] !== $params[0] ) {
								continue;
							}
							if ( false !== stripos( $norm, 'doctor_id =' ) && $slot['doctor_id'] !== $params[1] ) {
								continue;
							}
							if ( false !== stripos( $norm, 'ends_at_utc >' ) && $slot['ends_at_utc'] <= $this->utc_now ) {
								continue;
							}
							$rows[] = $slot;
						}
						return $rows;
					}
					if ( false !== stripos( $norm, 'WHERE slot_id IN' ) ) {
						$rows = [];
						foreach ( $this->slots as $slot ) {
							if ( in_array( $slot['slot_id'], $params, true ) ) {
								$rows[] = $slot;
							}
						}
						return $rows;
					}
					if ( false !== stripos( $norm, 'WHERE doctor_id = ? AND local_date BETWEEN' ) ) {
						$rows = [];
						foreach ( $this->slots as $slot ) {
							if ( $slot['doctor_id'] === $params[0]
								&& $slot['local_date'] >= $params[1]
								&& $slot['local_date'] <= $params[2]
							) {
								$rows[] = $slot;
							}
						}
						return $rows;
					}
					if ( false !== stripos( $norm, 'WHERE doctor_id = ? AND ends_at_utc >' ) ) {
						$rows = [];
						foreach ( $this->slots as $slot ) {
							if ( $slot['doctor_id'] === $params[0] && $slot['ends_at_utc'] > $this->utc_now ) {
								$rows[] = $slot;
							}
						}
						return $rows;
					}
					return array_values( $this->slots );
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_slot_holds' ) ) {
					$rows = [];
					foreach ( $this->holds as $hold ) {
						if ( false !== stripos( $norm, 'WHERE slot_id IN' ) && ! in_array( $hold['slot_id'], $params, true ) ) {
							continue;
						}
						if ( false !== stripos( $norm, 'expires_at >' ) && $hold['expires_at'] <= $this->utc_now ) {
							continue;
						}
						$rows[] = $hold;
					}
					return $rows;
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_calendar_drafts' ) ) {
					$rows = [];
					if ( false !== stripos( $norm, 'WHERE draft_id =' ) ) {
						$row = $this->drafts[ $params[0] ] ?? null;
						if ( null !== $row
							&& $row['owner_user_id'] === (int) $params[1]
							&& $row['tab_nonce_hash'] === $params[2]
							&& $row['expires_at'] > $this->utc_now
						) {
							$rows[] = $row;
						}
						return $rows;
					}
					if ( false !== stripos( $norm, 'WHERE owner_user_id =' ) ) {
						foreach ( $this->drafts as $row ) {
							if ( $row['owner_user_id'] === (int) $params[0]
								&& $row['doctor_id'] === $params[1]
								&& $row['tab_nonce_hash'] === $params[2]
							) {
								$rows[] = $row;
							}
						}
						return $rows;
					}
				}

				return [];
			}

			/**
			 * Returns schema prefix.
			 *
			 * @return string
			 */
			public function prefix(): string {
				return 'wp_';
			}

			/**
			 * Returns transaction depth.
			 *
			 * @return int
			 */
			public function transaction_depth(): int {
				return $this->tx_depth;
			}

			/**
			 * Strips SQL backticks and collapses whitespace cleanly.
			 *
			 * @param string $sql Raw SQL query.
			 * @return string
			 */
			private function normalize_sql( string $sql ): string {
				$clean = str_replace( '`', '', $sql );

				return (string) preg_replace( '/\s+/', ' ', trim( $clean ) );
			}

			/**
			 * Case-insensitive prefix helper.
			 *
			 * @param string $haystack Source string.
			 * @param string $prefix   Expected prefix.
			 * @return bool
			 */
			private function starts_with( string $haystack, string $prefix ): bool {
				return 0 === strncasecmp( $haystack, $prefix, strlen( $prefix ) );
			}
		};
	}
}
