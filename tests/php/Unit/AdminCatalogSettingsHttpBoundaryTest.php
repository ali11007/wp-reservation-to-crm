<?php
/**
 * Unit tests for IMP-047 administrator catalog and settings HTTP boundaries.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Admin\AdminCatalogSettingsRoutes;
use MahanClinic\Booking\Admin\Controller\AdminAssignmentsController;
use MahanClinic\Booking\Admin\Controller\AdminDidarController;
use MahanClinic\Booking\Admin\Controller\AdminDoctorsController;
use MahanClinic\Booking\Admin\Controller\AdminSchedulingController;
use MahanClinic\Booking\Admin\Controller\AdminServicesController;
use MahanClinic\Booking\Admin\Controller\AdminTermsController;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRecord;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\CatalogSlotInvalidationHook;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFieldDefinition;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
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
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies route registration, manage_options/origin/HTTPS enforcement, DTO validation,
 * secret/mapping-ID non-rendering, and preview/confirmation gates for IMP-047.
 */
final class AdminCatalogSettingsHttpBoundaryTest extends TestCase {

	/**
	 * Deterministic test master key for Didar cipher and HTTP context signing.
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-047-admin-http-boundary-unit-secret-key';

	/**
	 * Verified HTTPS origin URL for admin boundary tests.
	 *
	 * @var string
	 */
	private const TEST_ORIGIN = 'https://clinic.example';

	/**
	 * Verifies all admin catalog and settings routes register onto RouteRegistry with manage_options guards.
	 */
	public function test_route_registration_covers_all_admin_boundaries_with_capability_guards(): void {
		$logged_in = true;
		$can_admin = false;
		$active    = true;
		$state     = $this->create_shared_state();
		$registry  = $this->build_route_registry( $state, $logged_in, $can_admin, $active );

		$routes = $registry->get_routes();
		$by_key = [];
		foreach ( $routes as $definition ) {
			$methods_list = is_array( $definition->methods() ) ? implode( ',', $definition->methods() ) : (string) $definition->methods();
			$by_key[ $methods_list . ' ' . $definition->route() ] = $definition;
			$this->assertTrue( $definition->is_admin(), 'Every IMP-047 route must be marked admin.' );
		}

		$expected_keys = [
			'GET /admin/doctors',
			'POST /admin/doctors',
			'GET /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})',
			'PUT,PATCH /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})',
			'POST /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/deactivate/preview',
			'POST /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/deactivate',
			'POST /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/delete/preview',
			'DELETE /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})',
			'GET /admin/tombstones',
			'GET /admin/services',
			'GET /admin/services/mapped-extras',
			'POST /admin/services',
			'GET /admin/services/(?P<service_id>[0-9a-fA-F-]{36})',
			'PUT,PATCH /admin/services/(?P<service_id>[0-9a-fA-F-]{36})',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/deactivate/preview',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/deactivate',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/delete/preview',
			'DELETE /admin/services/(?P<service_id>[0-9a-fA-F-]{36})',
			'GET /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
			'GET /admin/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/services',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors/assign',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/unassign/preview',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/unassign',
			'POST /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors/sync/preview',
			'PUT /admin/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
			'GET /admin/terms',
			'PUT /admin/terms',
			'GET /admin/didar/settings',
			'PUT /admin/didar/settings',
			'GET /admin/didar/readiness',
			'GET /admin/didar/field-maps',
			'POST /admin/didar/field-maps/sync',
			'GET /admin/scheduling',
			'POST /admin/scheduling/grid/preview',
			'PUT /admin/scheduling/grid',
			'GET /admin/scheduling/timezone/gate',
			'POST /admin/scheduling/timezone/preview',
			'POST /admin/scheduling/timezone/migrate',
		];

		foreach ( $expected_keys as $key ) {
			$this->assertArrayHasKey( $key, $by_key, 'Missing expected route: ' . $key );
		}

		// Capability & middleware denials across permission callback and wrapped handler.
		$read_route     = $by_key['GET /admin/doctors'];
		$mutation_route = $by_key['POST /admin/doctors'];

		$logged_in = false;
		$can_admin = false;
		try {
			( $read_route->permission_callback() )( $this->fake_request( 'GET' ) );
			$this->fail( 'Expected unauthenticated permission callback rejection.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 401, (int) $exception->getCode() );
		}

		$previous_https   = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		try {
			$unauth_handler = ( $read_route->callback() )( $this->fake_request( 'GET' ) );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $unauth_handler );
			$this->assertSame( 401, $unauth_handler->status() );

			$logged_in = true;
			try {
				( $read_route->permission_callback() )( $this->fake_request( 'GET' ) );
				$this->fail( 'Expected non-admin permission callback rejection.' );
			} catch ( \RuntimeException $exception ) {
				$this->assertSame( 403, (int) $exception->getCode() );
			}

			$non_admin_handler = ( $read_route->callback() )( $this->fake_request( 'GET' ) );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $non_admin_handler );
			$this->assertSame( 403, $non_admin_handler->status() );
			$can_admin = true;
			$this->assertTrue( ( $read_route->permission_callback() )( $this->fake_request( 'GET' ) ) );
		} finally {
			if ( null === $previous_https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $previous_https;
			}
		}

		// Cross-origin mutation denied even for admin.
		$cross_origin = $this->dispatch_route(
			$mutation_route,
			$this->fake_request(
				'POST',
				[
					'names' => [
						'fa' => 'دکتر',
						'ar' => 'طبيب',
						'en' => 'Dr. One',
					],
				],
				[],
				[ 'Origin' => 'https://evil.example' ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $cross_origin );
		$this->assertSame( 403, $cross_origin->status() );
		$this->assertSame( 'mc_origin_forbidden', $cross_origin->code() );

		// Plain HTTP denied even for admin.
		$http_only = $this->dispatch_route(
			$read_route,
			$this->fake_request( 'GET' ),
			false
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $http_only );
		$this->assertSame( 403, $http_only->status() );
		$this->assertSame( 'mc_https_required', $http_only->code() );
	}

	/**
	 * Verifies doctor CRUD, strict DTO validation, deactivation/deletion preview & confirmation, and tombstones.
	 */
	public function test_doctors_crud_dto_validation_impact_gates_and_tombstones(): void {
		$logged_in = true;
		$can_admin = true;
		$active    = true;
		$state     = $this->create_shared_state();
		$registry  = $this->build_route_registry( $state, $logged_in, $can_admin, $active );

		// Invalid DTO: string "true" for is_active rejected strictly.
		$bad_create = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors',
			$this->fake_request(
				'POST',
				[
					'names'     => [
						'fa' => 'دکتر الف',
						'ar' => 'دكتور أ',
						'en' => 'Dr. A',
					],
					'is_active' => 'true',
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_create );
		$this->assertSame( 400, $bad_create->status() );

		// Create doctor (201).
		$created = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors',
			$this->fake_request(
				'POST',
				[
					'names' => [
						'fa' => 'دکتر سارا',
						'ar' => 'د. سارة',
						'en' => 'Dr. Sara',
					],
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $created );
		$this->assertSame( 201, $created->status() );
		$doctor_id = $created->data()['doctor']['doctor_id'];
		$this->assertTrue( $created->data()['doctor']['is_active'] );

		// Fetch single + missing 404.
		$fetched = $this->dispatch(
			$registry,
			'GET',
			'/admin/doctors/' . $doctor_id,
			$this->fake_request( 'GET', [], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $fetched );
		$this->assertSame( 'Dr. Sara', $fetched->data()['doctor']['names']['en'] );

		$missing_uuid = Uuid::generate_v4();
		$missing      = $this->dispatch(
			$registry,
			'GET',
			'/admin/doctors/' . $missing_uuid,
			$this->fake_request( 'GET', [], [ 'doctor_id' => $missing_uuid ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $missing );
		$this->assertSame( 404, $missing->status() );

		// Update doctor.
		$updated = $this->dispatch(
			$registry,
			'PUT',
			'/admin/doctors/' . $doctor_id,
			$this->fake_request(
				'PUT',
				[
					'names'     => [
						'fa' => 'دکتر سارا ویرایش',
						'ar' => 'د. سارة محدث',
						'en' => 'Dr. Sara Updated',
					],
					'is_active' => true,
				],
				[ 'doctor_id' => $doctor_id ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $updated );
		$this->assertSame( 'Dr. Sara Updated', $updated->data()['doctor']['names']['en'] );

		// Seed one active hold + one future booked slot + one booking_in_progress slot to test warnings & blocking.
		$doctor_binary = Uuid::to_binary( $doctor_id );
		$state->add_slot( $doctor_binary, '2030-07-01', '10:00:00', SlotState::AVAILABLE, true );
		$booked_slot_id = $state->add_slot( $doctor_binary, '2030-07-02', '10:00:00', SlotState::BOOKED, false );
		$in_prog_id     = $state->add_slot( $doctor_binary, '2030-07-03', '10:00:00', SlotState::BOOKING_IN_PROGRESS, false );

		// Preview deactivation.
		$deact_preview = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doctor_id . '/deactivate/preview',
			$this->fake_request( 'POST', [], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf(
			AdminRestResponse::class,
			$deact_preview,
			$deact_preview instanceof SafeErrorEnvelope ? $deact_preview->code() . ': ' . $deact_preview->message() : ''
		);
		$this->assertTrue( $deact_preview->data()['warning']['requires_confirmation'] );
		$this->assertSame( 1, $deact_preview->data()['warning']['active_holds_to_invalidate_count'] );

		// Unconfirmed deactivation blocked (409).
		$unconfirmed_deact = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doctor_id . '/deactivate',
			$this->fake_request( 'POST', [ 'confirm_impact' => false ], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_deact );
		$this->assertSame( 409, $unconfirmed_deact->status() );
		$this->assertSame( 'mc_catalog_impact_confirmation_required', $unconfirmed_deact->code() );

		// Confirmed deactivation succeeds and invalidates active hold.
		$confirmed_deact = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doctor_id . '/deactivate',
			$this->fake_request( 'POST', [ 'confirm_impact' => true ], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_deact );
		$this->assertSame( 1, $confirmed_deact->data()['result']['holds_invalidated_count'] );
		$this->assertTrue( $confirmed_deact->data()['result']['mutated'] );
		$after_deact = $this->dispatch(
			$registry,
			'GET',
			'/admin/doctors/' . $doctor_id,
			$this->fake_request( 'GET', [], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertFalse( $after_deact->data()['doctor']['is_active'] );

		// Preview delete shows blocked_by booking_in_progress.
		$del_preview = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors/' . $doctor_id . '/delete/preview',
			$this->fake_request( 'POST', [], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $del_preview );
		$this->assertFalse( $del_preview->data()['warning']['can_proceed'] );

		// Confirmed delete while booking_in_progress fails 409 blocked.
		$blocked_del = $this->dispatch(
			$registry,
			'DELETE',
			'/admin/doctors/' . $doctor_id,
			$this->fake_request( 'DELETE', [ 'confirm_impact' => true ], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $blocked_del );
		$this->assertSame( 409, $blocked_del->status() );
		$this->assertSame( 'mc_booking_in_progress_blocked', $blocked_del->code() );

		// Resolve booking_in_progress -> confirmed delete creates tombstone.
		unset( $booked_slot_id );
		$state->slots[ $in_prog_id ]['state']             = SlotState::AVAILABLE;
		$state->slots[ $in_prog_id ]['commit_token_hash'] = null;
		$state->slots[ $in_prog_id ]['commit_started_at'] = null;
		$state->slots[ $in_prog_id ]['commit_expires_at'] = null;

		$confirmed_del = $this->dispatch(
			$registry,
			'DELETE',
			'/admin/doctors/' . $doctor_id,
			$this->fake_request( 'DELETE', [ 'confirm_impact' => true ], [ 'doctor_id' => $doctor_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_del );
		$this->assertSame( 1, $confirmed_del->data()['result']['tombstones_created_count'] );

		$tombstones = $this->dispatch( $registry, 'GET', '/admin/tombstones', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $tombstones );
		$this->assertCount( 1, $tombstones->data()['tombstones'] );
	}

	/**
	 * Verifies services CRUD, extra-field mapping gate, mapped-extras list, assignment sync/unassign gates, and non-exposure of didar_key.
	 */
	public function test_services_mapped_extras_and_assignments_enforce_validation_and_confirmation(): void {
		$logged_in = true;
		$can_admin = true;
		$active    = true;
		$state     = $this->create_shared_state();
		$registry  = $this->build_route_registry( $state, $logged_in, $can_admin, $active );

		// Seed approved extra field map WITHOUT exposing didar_key in HTTP output.
		$state->seed_field_map( 'company_name', 'Field_9999_SecretCompany', ApprovedFieldDefinition::TYPE_TEXTBOX, false, false );

		// Mapped extras discovery endpoint reports safe metadata only.
		$mapped_res = $this->dispatch( $registry, 'GET', '/admin/services/mapped-extras', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $mapped_res );
		$this->assertCount( 1, $mapped_res->data()['mapped_extras'] );
		$this->assertSame( 'company_name', $mapped_res->data()['mapped_extras'][0]['local_key'] );
		$this->assertNoSecretsOrMappingIds( $mapped_res->data(), [ 'Field_9999_SecretCompany' ] );

		// Unmapped public extra rejected (400).
		$unmapped_create = $this->dispatch(
			$registry,
			'POST',
			'/admin/services',
			$this->fake_request(
				'POST',
				[
					'names'       => [
						'fa' => 'دندان',
						'ar' => 'أسنان',
						'en' => 'Dental',
					],
					'gender_rule' => 'any',
					'extras'      => [
						[
							'key'       => 'unmapped_note',
							'type'      => 'text',
							'labels'    => [
								'fa' => 'یادداشت',
								'ar' => 'ملاحظة',
								'en' => 'Note',
							],
							'required'  => false,
							'is_public' => true,
						],
					],
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unmapped_create );
		$this->assertSame( 400, $unmapped_create->status() );

		// Age inversion rejected at DTO layer.
		$bad_age = $this->dispatch(
			$registry,
			'POST',
			'/admin/services',
			$this->fake_request(
				'POST',
				[
					'names'       => [
						'fa' => 'دندان',
						'ar' => 'أسنان',
						'en' => 'Dental',
					],
					'gender_rule' => 'female',
					'min_age'     => 50,
					'max_age'     => 10,
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_age );
		$this->assertSame( 400, $bad_age->status() );

		// Valid service with mapped public extra succeeds (201).
		$svc_res = $this->dispatch(
			$registry,
			'POST',
			'/admin/services',
			$this->fake_request(
				'POST',
				[
					'names'       => [
						'fa' => 'جراحی',
						'ar' => 'جراحة',
						'en' => 'Surgery',
					],
					'gender_rule' => 'any',
					'min_age'     => 18,
					'max_age'     => 65,
					'extras'      => [
						[
							'key'       => 'company_name',
							'type'      => 'text',
							'labels'    => [
								'fa' => 'شرکت',
								'ar' => 'الشركة',
								'en' => 'Company',
							],
							'required'  => false,
							'is_public' => true,
						],
					],
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $svc_res );
		$this->assertSame( 201, $svc_res->status() );
		$service_id = $svc_res->data()['service']['service_id'];
		$this->assertSame( [ 'company_name' ], $svc_res->data()['service']['published_extra_keys'] );
		$this->assertNoSecretsOrMappingIds( $svc_res->data(), [ 'Field_9999_SecretCompany' ] );

		// Create two doctors and assign them to the service.
		$doc1 = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors',
			$this->fake_request(
				'POST',
				[
					'names' => [
						'fa' => 'الف',
						'ar' => 'أ',
						'en' => 'Doc 1',
					],
				]
			)
		)->data()['doctor']['doctor_id'];

		$doc2 = $this->dispatch(
			$registry,
			'POST',
			'/admin/doctors',
			$this->fake_request(
				'POST',
				[
					'names' => [
						'fa' => 'ب',
						'ar' => 'ب',
						'en' => 'Doc 2',
					],
				]
			)
		)->data()['doctor']['doctor_id'];

		$assign1 = $this->dispatch(
			$registry,
			'POST',
			'/admin/services/' . $service_id . '/doctors/assign',
			$this->fake_request( 'POST', [ 'doctor_id' => $doc1 ], [ 'service_id' => $service_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $assign1 );
		$this->assertTrue( $assign1->data()['assigned'] );

		$sync_add = $this->dispatch(
			$registry,
			'PUT',
			'/admin/services/' . $service_id . '/doctors',
			$this->fake_request( 'PUT', [ 'doctor_ids' => [ $doc1, $doc2 ] ], [ 'service_id' => $service_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $sync_add );
		$this->assertCount( 1, $sync_add->data()['result']['added_doctor_ids'] );

		// Sync removing $doc2 without confirmation blocked with 409 warning.
		$unconfirmed_sync = $this->dispatch(
			$registry,
			'PUT',
			'/admin/services/' . $service_id . '/doctors',
			$this->fake_request(
				'PUT',
				[
					'doctor_ids'     => [ $doc1 ],
					'confirm_impact' => false,
				],
				[ 'service_id' => $service_id ]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_sync );
		$this->assertSame( 409, $unconfirmed_sync->status() );
		$this->assertSame( 'mc_catalog_impact_confirmation_required', $unconfirmed_sync->code() );

		// Confirmed sync removes $doc2.
		$confirmed_sync = $this->dispatch(
			$registry,
			'PUT',
			'/admin/services/' . $service_id . '/doctors',
			$this->fake_request(
				'PUT',
				[
					'doctor_ids'     => [ $doc1 ],
					'confirm_impact' => true,
				],
				[ 'service_id' => $service_id ]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_sync );
		$this->assertSame( [ $doc2 ], $confirmed_sync->data()['result']['removed_doctor_ids'] );

		// Verify service list for doctor still includes $doc1 link.
		$doc1_services = $this->dispatch(
			$registry,
			'GET',
			'/admin/doctors/' . $doc1 . '/services',
			$this->fake_request( 'GET', [], [ 'doctor_id' => $doc1 ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $doc1_services );
		$this->assertCount( 1, $doc1_services->data()['services'] );

		// Unconfirmed service deletion blocked 409; confirmed succeeds.
		$unconfirmed_svc_del = $this->dispatch(
			$registry,
			'DELETE',
			'/admin/services/' . $service_id,
			$this->fake_request( 'DELETE', [], [ 'service_id' => $service_id ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_svc_del );
		$this->assertSame( 409, $unconfirmed_svc_del->status() );

		$confirmed_svc_del = $this->dispatch(
			$registry,
			'DELETE',
			'/admin/services/' . $service_id,
			$this->fake_request( 'DELETE', [ 'confirm_impact' => true ], [ 'service_id' => $service_id ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_svc_del );
		$this->assertTrue( $confirmed_svc_del->data()['result']['mutated'] );
	}

	/**
	 * Verifies per-locale plain-text booking terms and secret-free Didar settings/readiness/field-maps boundaries.
	 */
	public function test_terms_and_didar_settings_readiness_never_expose_secrets_or_mapping_ids(): void {
		$logged_in = true;
		$can_admin = true;
		$active    = true;
		$state     = $this->create_shared_state();
		$registry  = $this->build_route_registry( $state, $logged_in, $can_admin, $active );

		// Unconfigured terms state.
		$terms_empty = $this->dispatch( $registry, 'GET', '/admin/terms', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $terms_empty );
		$this->assertFalse( $terms_empty->data()['configured'] );

		// Reject HTML tags in plain-text terms DTO.
		$html_terms = $this->dispatch(
			$registry,
			'PUT',
			'/admin/terms',
			$this->fake_request(
				'PUT',
				[
					'terms' => [
						'fa' => 'شرایط <b>کلینیک</b>',
						'ar' => 'الشروط',
						'en' => 'Terms',
					],
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $html_terms );
		$this->assertSame( 400, $html_terms->status() );

		// Save valid plain-text terms.
		$saved_terms = $this->dispatch(
			$registry,
			'PUT',
			'/admin/terms',
			$this->fake_request(
				'PUT',
				[
					'terms' => [
						'fa' => 'قوانین کلینیک ماهان',
						'ar' => 'شروط عيادة ماهان',
						'en' => 'Mahan Clinic plain booking terms.',
					],
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $saved_terms );
		$this->assertTrue( $saved_terms->data()['configured'] );
		$this->assertSame( 'Mahan Clinic plain booking terms.', $saved_terms->data()['terms']['en'] );

		// Reject SourceId in Didar settings payload.
		$source_rejected = $this->dispatch(
			$registry,
			'PUT',
			'/admin/didar/settings',
			$this->fake_request(
				'PUT',
				[
					'is_enabled'  => true,
					'base_url'    => 'https://app.didar.me',
					'api_key'     => 'secret-api-key-value-12345',
					'owner_id'    => 'owner-uuid',
					'pipeline_id' => 'pipe-uuid',
					'stage_id'    => 'stage-uuid',
					'SourceId'    => 'forbidden-source',
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $source_rejected );
		$this->assertSame( 400, $source_rejected->status() );
		$this->assertSame( 'mc_didar_source_id_forbidden', $source_rejected->code() );
		$this->assertNoSecretsOrMappingIds( $source_rejected->to_array(), [ 'secret-api-key-value-12345' ] );

		// Save valid encrypted Didar settings -> response never renders raw API key or ciphertext.
		$raw_api_key = 'super-secret-didar-prod-key-987654';
		$saved_didar = $this->dispatch(
			$registry,
			'PUT',
			'/admin/didar/settings',
			$this->fake_request(
				'PUT',
				[
					'is_enabled'  => true,
					'base_url'    => 'https://app.didar.me',
					'api_key'     => $raw_api_key,
					'owner_id'    => 'owner-001',
					'pipeline_id' => 'pipeline-001',
					'stage_id'    => 'stage-001',
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $saved_didar );
		$this->assertTrue( $saved_didar->data()['settings']['is_enabled'] );
		$this->assertTrue( $saved_didar->data()['settings']['has_api_key'] );
		$this->assertArrayNotHasKey( 'api_key', $saved_didar->data()['settings'] );
		$this->assertArrayNotHasKey( 'api_key_ciphertext', $saved_didar->data()['settings'] );
		$this->assertNoSecretsOrMappingIds(
			$saved_didar->data(),
			[ $raw_api_key, $state->didar_settings['api_key_ciphertext'] ?? '' ]
		);

		// Seed approved field mappings via POST /admin/didar/field-maps/sync -> never leaks didar_key.
		$seeded_maps = $this->dispatch(
			$registry,
			'POST',
			'/admin/didar/field-maps/sync',
			$this->fake_request( 'POST', [ 'include_approved_extras' => false ] )
		);
		$this->assertInstanceOf( AdminRestResponse::class, $seeded_maps );
		$this->assertNotEmpty( $seeded_maps->data()['field_reviews'] );
		$this->assertNoSecretsOrMappingIds(
			$seeded_maps->data(),
			[ $raw_api_key, 'Field_8783_', 'api_key_ciphertext' ]
		);

		// Readiness endpoint reflects overall ready status without exposing secrets or mapping IDs.
		$readiness = $this->dispatch( $registry, 'GET', '/admin/didar/readiness', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $readiness );
		$this->assertTrue( $readiness->data()['readiness']['is_booking_enabled'] );
		$this->assertTrue( $readiness->data()['readiness']['settings_ready'] );
		$this->assertTrue( $readiness->data()['readiness']['fixed_maps_ready'] );
		$this->assertNoSecretsOrMappingIds(
			$readiness->data(),
			[ $raw_api_key, $state->didar_settings['api_key_ciphertext'] ?? '', 'Field_8783_' ]
		);
	}

	/**
	 * Verifies global grid preview/confirmation gates, CAS checks, and confirmed UTC-preserving timezone migration.
	 */
	public function test_scheduling_grid_and_timezone_migration_cannot_bypass_preview_or_confirmation(): void {
		$logged_in = true;
		$can_admin = true;
		$active    = true;
		$state     = $this->create_shared_state();
		$registry  = $this->build_route_registry( $state, $logged_in, $can_admin, $active );

		// Initial global grid setup succeeds with revision 1.
		$init = $this->dispatch(
			$registry,
			'PUT',
			'/admin/scheduling/grid',
			$this->fake_request(
				'PUT',
				[
					'slot_duration_minutes' => 30,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
				]
			)
		);
		$this->assertInstanceOf(
			AdminRestResponse::class,
			$init,
			$init instanceof SafeErrorEnvelope ? $init->code() . ': ' . $init->message() : ''
		);
		$this->assertSame( 1, $init->data()['settings']['revision'] );

		// Seed a doctor with 1 future held slot and 1 future booked slot.
		$doc_id = Uuid::generate_v4();
		$state->add_doctor_raw( Uuid::to_binary( $doc_id ), 'Dr. Grid', 1 );
		$state->add_slot( Uuid::to_binary( $doc_id ), '2030-08-01', '09:00:00', SlotState::AVAILABLE, true );
		$state->add_slot( Uuid::to_binary( $doc_id ), '2030-08-02', '09:00:00', SlotState::BOOKED, false );

		// Preview global grid change returns prominent non-sensitive counts.
		$preview_grid = $this->dispatch(
			$registry,
			'POST',
			'/admin/scheduling/grid/preview',
			$this->fake_request(
				'POST',
				[
					'slot_duration_minutes' => 45,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $preview_grid );
		$this->assertTrue( $preview_grid->data()['warning']['requires_confirmation'] );
		$this->assertSame( 1, $preview_grid->data()['warning']['active_holds_to_invalidate_count'] );
		$this->assertSame( 1, $preview_grid->data()['warning']['booked_slots_preserved_count'] );

		// Unconfirmed save attempt is rejected with 409 warning.
		$unconfirmed_grid = $this->dispatch(
			$registry,
			'PUT',
			'/admin/scheduling/grid',
			$this->fake_request(
				'PUT',
				[
					'slot_duration_minutes' => 45,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
					'expected_revision'     => 1,
					'confirm_impact'        => false,
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_grid );
		$this->assertSame( 409, $unconfirmed_grid->status() );
		$this->assertSame( 'mc_global_change_confirmation_required', $unconfirmed_grid->code() );

		// String coercion attempt ("confirm_impact": "true") rejected by strict DTO check (400).
		$coerced_grid = $this->dispatch(
			$registry,
			'PUT',
			'/admin/scheduling/grid',
			$this->fake_request(
				'PUT',
				[
					'slot_duration_minutes' => 45,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
					'confirm_impact'        => 'true',
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $coerced_grid );
		$this->assertSame( 400, $coerced_grid->status() );

		// Stale expected_revision rejected with 409 conflict.
		$stale_grid = $this->dispatch(
			$registry,
			'PUT',
			'/admin/scheduling/grid',
			$this->fake_request(
				'PUT',
				[
					'slot_duration_minutes' => 45,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
					'expected_revision'     => 99,
					'confirm_impact'        => true,
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_grid );
		$this->assertSame( 409, $stale_grid->status() );
		$this->assertSame( 'mc_scheduling_conflict', $stale_grid->code() );

		// Confirmed save updates revision to 2 and serializes canonical doctor UUIDs (valid JSON).
		$confirmed_grid = $this->dispatch(
			$registry,
			'PUT',
			'/admin/scheduling/grid',
			$this->fake_request(
				'PUT',
				[
					'slot_duration_minutes' => 45,
					'day_start_hm'          => '09:00',
					'day_end_hm'            => '12:00',
					'expected_revision'     => 1,
					'confirm_impact'        => true,
				]
			)
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_grid );
		$this->assertSame( 2, $confirmed_grid->data()['settings']['revision'] );
		$this->assertSame( [ $doc_id ], $confirmed_grid->data()['invalidation']['affected_doctor_ids'] );
		$this->assertNotFalse( $this->encode_json( $confirmed_grid->data() ) );

		// Change WordPress timezone -> timezone gate shows mismatch.
		$state->wp_timezone = 'Europe/Berlin';

		$gate = $this->dispatch( $registry, 'GET', '/admin/scheduling/timezone/gate', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $gate );
		$this->assertFalse( $gate->data()['gate']['open'] );
		$this->assertSame( 'mirror_mismatch', $gate->data()['gate']['timezone_gate']['reason'] );

		// Preview timezone migration returns target timezone & notice without customer PII.
		$tz_preview = $this->dispatch( $registry, 'POST', '/admin/scheduling/timezone/preview', $this->fake_request( 'POST' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $tz_preview );
		$this->assertSame( 'Europe/Berlin', $tz_preview->data()['preview']['target_wp_timezone'] );
		$this->assertTrue( $tz_preview->data()['preview']['can_migrate'] );

		// Migration without confirm_migration=true blocked with 409 preview envelope.
		$unconfirmed_tz = $this->dispatch(
			$registry,
			'POST',
			'/admin/scheduling/timezone/migrate',
			$this->fake_request( 'POST', [ 'confirm_migration' => false ] )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_tz );
		$this->assertSame( 409, $unconfirmed_tz->status() );
		$this->assertSame( 'mc_timezone_migration_confirmation_required', $unconfirmed_tz->code() );
		$this->assertSame( 'Europe/Berlin', $unconfirmed_tz->data()['preview']['target_wp_timezone'] );

		// Stale target_wp_timezone mismatch rejected with 409 conflict.
		$wrong_tz = $this->dispatch(
			$registry,
			'POST',
			'/admin/scheduling/timezone/migrate',
			$this->fake_request(
				'POST',
				[
					'confirm_migration'            => true,
					'expected_scheduling_revision' => 2,
					'target_wp_timezone'           => 'America/New_York',
				]
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrong_tz );
		$this->assertSame( 409, $wrong_tz->status() );
		$this->assertSame( 'mc_scheduling_conflict', $wrong_tz->code() );

		// Confirmed migration executes UTC-preserving re-projection cleanly.
		$migrated = $this->dispatch(
			$registry,
			'POST',
			'/admin/scheduling/timezone/migrate',
			$this->fake_request(
				'POST',
				[
					'confirm_migration'            => true,
					'expected_scheduling_revision' => 2,
					'target_wp_timezone'           => 'Europe/Berlin',
				]
			)
		);
		$this->assertInstanceOf(
			AdminRestResponse::class,
			$migrated,
			$migrated instanceof SafeErrorEnvelope ? $migrated->code() . ': ' . $migrated->message() : ''
		);
		$this->assertSame( 'Europe/Berlin', $migrated->data()['migration']['new_timezone'] );
		$this->assertSame( 3, $migrated->data()['migration']['new_scheduling_revision'] );

		// Scheduling overview reflects healed gate and new mirror timezone.
		$overview = $this->dispatch( $registry, 'GET', '/admin/scheduling', $this->fake_request( 'GET' ) );
		$this->assertInstanceOf( AdminRestResponse::class, $overview );
		$this->assertTrue( $overview->data()['gate']['open'] );
		$this->assertSame( 'Europe/Berlin', $overview->data()['settings']['site_timezone'] );
	}

	/**
	 * Dispatches a simulated HTTP request against a matching route in RouteRegistry.
	 *
	 * @param RouteRegistry $registry Route registry.
	 * @param string        $method   HTTP method.
	 * @param string        $path     Concrete path under /mahan-clinic/v1.
	 * @param object        $request  Fake REST request object.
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
	 * Runs permission check and handler callback under controlled HTTPS server state.
	 *
	 * @param RouteDefinition $definition Route definition.
	 * @param object          $request    Fake REST request.
	 * @param bool            $is_https   Whether HTTPS server state is active.
	 * @return mixed
	 */
	private function dispatch_route( RouteDefinition $definition, object $request, bool $is_https = true ) {
		$previous_https = $_SERVER['HTTPS'] ?? null;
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
			if ( null === $previous_https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $previous_https;
			}
		}
	}

	/**
	 * Builds a WP_REST_Request-compatible request stub for boundary testing.
	 *
	 * @param string                $method       HTTP method.
	 * @param array<string, mixed>  $json_params  JSON payload body.
	 * @param array<string, string> $url_params   URL route params.
	 * @param array<string, string> $headers      Extra headers overriding default Origin.
	 * @return object
	 */
	private function fake_request(
		string $method,
		array $json_params = [],
		array $url_params = [],
		array $headers = []
	): object {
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
			 * JSON params.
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
			 * HTTP headers.
			 *
			 * @var array<string, string>
			 */
			private array $headers;

			/**
			 * Constructor.
			 *
			 * @param string                $method      HTTP method.
			 * @param array<string, mixed>  $json_params JSON params.
			 * @param array<string, string> $url_params  URL route params.
			 * @param array<string, string> $headers     HTTP headers.
			 */
			public function __construct( string $method, array $json_params, array $url_params, array $headers ) {
				$this->method      = $method;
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
			 * Returns HTTP headers map.
			 *
			 * @return array<string, string>
			 */
			public function get_headers(): array {
				return $this->headers;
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
			 * Returns URL route params.
			 *
			 * @return array<string, string>
			 */
			public function get_url_params(): array {
				return $this->url_params;
			}

			/**
			 * Returns merged params map.
			 *
			 * @return array<string, mixed>
			 */
			public function get_params(): array {
				return array_merge( $this->json_params, $this->url_params );
			}
		};
	}

	/**
	 * Asserts recursively that no forbidden secret or Didar mapping key appears anywhere in payload.
	 *
	 * @param mixed    $payload    Response payload.
	 * @param string[] $substrings Forbidden secret/key fragments.
	 * @return void
	 */
	private function assertNoSecretsOrMappingIds( $payload, array $substrings ): void {
		$encoded = $this->encode_json( $payload );
		$this->assertIsString( $encoded );

		foreach ( $substrings as $secret ) {
			if ( '' === $secret ) {
				continue;
			}
			$this->assertStringNotContainsString( $secret, $encoded, 'Forbidden secret/key leaked into HTTP output.' );
		}
	}

	/**
	 * Encodes payload using wp_json_encode when loaded inside WordPress or json_encode in unit tests.
	 *
	 * @param mixed $data Arbitrary value.
	 * @return string|false
	 */
	private function encode_json( $data ) {
		if ( function_exists( 'wp_json_encode' ) ) {
			return wp_json_encode( $data );
		}

		return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone PHPUnit fallback.
	}

	/**
	 * Wires all IMP-047 controllers and routes onto a RouteRegistry backed by in-memory storage.
	 *
	 * @param object $state     Shared in-memory database state.
	 * @param bool   $logged_in Authentication flag reference.
	 * @param bool   $can_admin manage_options capability flag reference.
	 * @param bool   $active    Plugin active flag reference.
	 * @return RouteRegistry
	 */
	private function build_route_registry( object $state, bool &$logged_in, bool &$can_admin, bool &$active ): RouteRegistry {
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

		$transactions = new TransactionRunner( $state );

		$doctor_repo     = new DoctorRepository( $state, $config );
		$service_repo    = new ServiceRepository( $state, $config );
		$assignment_repo = new ServiceDoctorAssignmentRepository( $state, $config );
		$slot_repo       = new DoctorSlotRepository( $state, $config );
		$hold_repo       = new SlotHoldRepository( $state, $config );
		$tombstone_repo  = new BookedTombstoneRepository( $state, $config );
		$draft_repo      = new CalendarDraftRepository( $state, $config );
		$sched_repo      = new SchedulingSettingsRepository( $state, $config );
		$terms_repo      = new BookingTermsRepository( $state, $config );
		$didar_repo      = new DidarSettingsRepository( $state, $config );
		$field_map_repo  = new DidarFieldMapRepository( $state, $config );

		$cipher = new DidarSecretCipher( self::TEST_SECRET );

		$field_registry = new ApprovedFixedFieldRegistry(
			[
				'company_name' => new ApprovedFieldDefinition(
					'company_name',
					'Field_9999_SecretCompany',
					'Company Name',
					ApprovedFieldDefinition::TYPE_TEXTBOX,
					false,
					false
				),
			]
		);

		$mapping_checker = new DidarExtraFieldMappingChecker( $field_map_repo, $field_registry );
		$invalidator     = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $transactions, $doctor_repo );
		$impact_hook     = new CatalogSlotInvalidationHook( $assignment_repo, $doctor_repo, $slot_repo, $invalidator, static fn (): int => 42 );

		$doctor_service     = new DoctorService( $doctor_repo, $slot_repo, $transactions, $cap_guard, $impact_hook, static fn (): int => 42 );
		$service_domain     = new ServiceDomainService( $service_repo, $transactions, $cap_guard, $mapping_checker, $impact_hook );
		$assignment_service = new ServiceDoctorAssignmentService(
			$assignment_repo,
			$service_repo,
			$doctor_repo,
			$transactions,
			$cap_guard,
			$impact_hook,
			static fn (): int => 42
		);

		$impact_service = new CatalogImpactService(
			$doctor_service,
			$service_domain,
			$assignment_service,
			$doctor_repo,
			$service_repo,
			$assignment_repo,
			$slot_repo,
			$hold_repo,
			$tombstone_repo,
			$cap_guard,
			$impact_hook
		);

		$terms_service     = new BookingTermsService( $terms_repo, $transactions, $cap_guard );
		$didar_service     = new DidarSettingsService( $didar_repo, $cipher, $transactions, $cap_guard );
		$field_map_service = new DidarFieldMapService( $field_map_repo, $transactions, $cap_guard, $field_registry );
		$readiness_eval    = new IntegrationReadinessEvaluator( $didar_service, $field_map_repo, $cap_guard, $field_registry );

		$tz_authority = new TimezoneAuthority( $config );
		$maint_store  = new SchedulingMaintenanceStore(
			static function ( string $name, bool $fallback = false ) use ( $state ): bool {
				unset( $name, $fallback );

				return $state->maintenance_mode;
			},
			static function ( string $name, bool $flag, bool $autoload = false ) use ( $state ): bool {
				unset( $name, $autoload );
				$state->maintenance_mode = $flag;

				return true;
			}
		);

		$sched_service = new SchedulingSettingsService(
			$sched_repo,
			$slot_repo,
			$hold_repo,
			$invalidator,
			$transactions,
			$cap_guard,
			$tz_authority,
			static fn (): int => 42
		);

		$tz_migration_service = new TimezoneMigrationService(
			$state,
			$sched_repo,
			$slot_repo,
			$hold_repo,
			$draft_repo,
			$invalidator,
			$transactions,
			$cap_guard,
			$tz_authority,
			$maint_store,
			static fn (): int => 42,
			static function () use ( $state ): DateTimeImmutable {
				return new DateTimeImmutable( $state->utc_now, new DateTimeZone( 'UTC' ) );
			}
		);

		$routes = new RouteRegistry(
			$cap_guard,
			static function () use ( &$active ): bool {
				return $active;
			}
		);

		$registrar = new AdminCatalogSettingsRoutes(
			$middleware,
			new AdminDoctorsController( $middleware, $doctor_service, $impact_service ),
			new AdminServicesController( $middleware, $service_domain, $impact_service, $field_map_service, $mapping_checker ),
			new AdminAssignmentsController( $middleware, $assignment_service, $impact_service, $mapping_checker ),
			new AdminTermsController( $middleware, $terms_service ),
			new AdminDidarController( $middleware, $didar_service, $readiness_eval, $field_map_service ),
			new AdminSchedulingController( $middleware, $sched_service, $tz_migration_service )
		);

		$registrar->register_routes( $routes );

		return $routes;
	}

	/**
	 * Creates a unified in-memory QueryableDatabaseConnectionInterface supporting all catalog, terms, Didar, and scheduling tables.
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
			 * Simulated UTC clock string.
			 *
			 * @var string
			 */
			public string $utc_now = '2030-06-01 06:00:00.000000';

			/**
			 * Doctors table indexed by binary UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Services table indexed by binary UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Assignments pairs keyed by service_bin . ':' . doctor_bin.
			 *
			 * @var array<string, array{service_id:string,doctor_id:string,created_at_utc:string}>
			 */
			public array $assignments = [];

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
			 * Active holds indexed by binary slot UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Booked tombstones list.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $tombstones = [];

			/**
			 * Private calendar drafts list.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Booking terms singleton row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $terms = null;

			/**
			 * Didar settings singleton row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field map rows keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $field_maps = [];

			/**
			 * Scheduling settings singleton row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Current transaction depth.
			 *
			 * @var int
			 */
			private int $tx_depth = 0;

			/**
			 * Seeds a raw doctor row + calendar revision for scheduling/migration tests.
			 *
			 * @param string $doctor_binary 16-byte doctor UUID.
			 * @param string $name_en       English display name.
			 * @param int    $revision      Initial calendar revision.
			 * @return void
			 */
			public function add_doctor_raw( string $doctor_binary, string $name_en, int $revision = 1 ): void {
				$this->doctors[ $doctor_binary ]   = [
					'doctor_id'  => $doctor_binary,
					'name_fa'    => 'دکتر',
					'name_ar'    => 'طبيب',
					'name_en'    => $name_en,
					'is_active'  => 1,
					'created_at' => $this->utc_now,
					'updated_at' => $this->utc_now,
				];
				$this->revisions[ $doctor_binary ] = [
					'doctor_id'           => $doctor_binary,
					'revision'            => $revision,
					'scheduling_revision' => $this->scheduling_settings ? (int) $this->scheduling_settings['revision'] : 1,
					'updated_by_user_id'  => 42,
					'updated_at'          => $this->utc_now,
				];
			}

			/**
			 * Seeds a future slot and optional active hold cleanly.
			 *
			 * @param string $doctor_binary Doctor binary UUID.
			 * @param string $local_date    YYYY-MM-DD local date.
			 * @param string $local_time    HH:mm:ss local start time.
			 * @param string $slot_state    SlotState constant.
			 * @param bool   $with_hold     Whether to seed an unexpired hold row.
			 * @return string Binary slot UUID.
			 */
			public function add_slot( string $doctor_binary, string $local_date, string $local_time, string $slot_state, bool $with_hold ): string {
				$slot_bin = Uuid::to_binary( Uuid::generate_v4() );
				$tz       = new DateTimeZone( $this->wp_timezone );
				$start    = new DateTimeImmutable( $local_date . ' ' . $local_time, $tz );
				$end      = $start->modify( '+30 minutes' );

				$this->slots[ $slot_bin ] = [
					'slot_id'           => $slot_bin,
					'doctor_id'         => $doctor_binary,
					'starts_at_utc'     => $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ),
					'ends_at_utc'       => $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ),
					'local_date'        => $local_date,
					'local_start_time'  => $local_time,
					'state'             => $slot_state,
					'enabled'           => SlotState::UNAVAILABLE === $slot_state ? 0 : 1,
					'commit_token_hash' => SlotState::BOOKING_IN_PROGRESS === $slot_state ? str_repeat( "\x01", 32 ) : null,
					'commit_started_at' => SlotState::BOOKING_IN_PROGRESS === $slot_state ? $this->utc_now : null,
					'commit_expires_at' => SlotState::BOOKING_IN_PROGRESS === $slot_state ? '2030-06-01 06:05:00.000000' : null,
					'created_at'        => $this->utc_now,
					'updated_at'        => $this->utc_now,
				];

				if ( $with_hold ) {
					$this->holds[ $slot_bin ] = [
						'slot_id'         => $slot_bin,
						'context_hash'    => hash( 'sha256', 'secret-ctx', true ),
						'hold_token_hash' => hash( 'sha256', 'secret-hold', true ),
						'issued_at'       => $this->utc_now,
						'expires_at'      => '2030-06-01 06:10:00.000000',
					];
				}

				return $slot_bin;
			}

			/**
			 * Seeds a field map row directly.
			 *
			 * @param string $local_key     Local key.
			 * @param string $didar_key     Technical Didar key (must never leak via HTTP).
			 * @param string $expected_type Expected ControlType.
			 * @param bool   $is_required   Required flag.
			 * @param bool   $is_fixed      Fixed flag.
			 * @return void
			 */
			public function seed_field_map(
				string $local_key,
				string $didar_key,
				string $expected_type,
				bool $is_required,
				bool $is_fixed
			): void {
				unset( $is_fixed );

				$this->field_maps[ $local_key ] = [
					'local_key'     => $local_key,
					'didar_key'     => $didar_key,
					'expected_type' => $expected_type,
					'is_required'   => $is_required ? 1 : 0,
					'verified_at'   => $this->utc_now,
					'created_at'    => $this->utc_now,
					'updated_at'    => $this->utc_now,
				];
			}

			/**
			 * Executes a raw SQL statement cleanly for transaction and session setup.
			 *
			 * @param string $sql Complete SQL statement.
			 * @return int
			 */
			public function query( string $sql ): int {
				return $this->execute( $sql, [] );
			}

			/**
			 * Executes a SQL query returning a single scalar string or null.
			 *
			 * @param string $sql Complete SQL statement.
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
				$row = $this->fetch_row( $sql, [] );
				if ( null === $row || [] === $row ) {
					return null;
				}
				$first = reset( $row );

				return null === $first ? null : (string) $first;
			}

			/**
			 * Toggles database error suppression flag.
			 *
			 * @param bool $suppress Suppression state.
			 * @return bool Prior suppression state.
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Executes parameterized SELECT returning rows.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Bound parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				return $this->fetch_all( $sql, $params );
			}

			/**
			 * Executes write SQL statements against the in-memory tables.
			 *
			 * @param string            $sql    Parameterized SQL statement.
			 * @param array<int, mixed> $params Bound parameter list.
			 * @return int Affected rows.
			 */
			public function execute( string $sql, array $params = [] ): int {
				$norm = $this->normalize_sql( $sql );

				if ( $this->starts_with( $norm, 'START TRANSACTION' ) || 'BEGIN' === strtoupper( trim( $norm ) ) ) {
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

				// Doctors writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_doctors ' ) ) {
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
				if ( false !== stripos( $norm, 'UPDATE wp_mc_doctors SET' ) ) {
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
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_doctors ' ) ) {
					$id = (string) $params[0];
					unset( $this->doctors[ $id ] );
					return 1;
				}

				// Calendar revisions writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_calendar_revisions ' ) ) {
					$id = (string) $params[0];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						$this->revisions[ $id ] = [
							'doctor_id'           => $id,
							'revision'            => 1,
							'scheduling_revision' => (int) ( $params[1] ?? 1 ),
							'updated_by_user_id'  => $params[2] ?? null,
							'updated_at'          => $this->utc_now,
						];
					}
					return 1;
				}
				if ( false !== stripos( $norm, 'UPDATE wp_mc_calendar_revisions ' ) ) {
					if ( false !== stripos( $norm, 'revision = revision + 1, scheduling_revision =' ) ) {
						$sched_rev = (int) $params[0];
						$actor     = $params[1] ?? null;
						$doc_id    = (string) $params[2];
						if ( isset( $this->revisions[ $doc_id ] ) ) {
							++$this->revisions[ $doc_id ]['revision'];
							$this->revisions[ $doc_id ]['scheduling_revision'] = $sched_rev;
							$this->revisions[ $doc_id ]['updated_by_user_id']  = $actor;
							return 1;
						}
						return 0;
					}
					if ( false !== stripos( $norm, 'SET scheduling_revision =' ) ) {
						$sched_rev = (int) $params[0];
						$actor     = $params[1] ?? null;
						$doc_id    = (string) $params[2];
						if ( isset( $this->revisions[ $doc_id ] ) ) {
							$this->revisions[ $doc_id ]['scheduling_revision'] = $sched_rev;
							$this->revisions[ $doc_id ]['updated_by_user_id']  = $actor;
							return 1;
						}
						return 0;
					}
					$actor = $params[0] ?? null;
					$id    = (string) $params[1];
					if ( isset( $this->revisions[ $id ] ) ) {
						++$this->revisions[ $id ]['revision'];
						$this->revisions[ $id ]['updated_by_user_id'] = $actor;
						return 1;
					}
					return 0;
				}
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_calendar_revisions ' ) ) {
					$id = (string) $params[0];
					unset( $this->revisions[ $id ] );
					return 1;
				}

				// Services writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_services ' ) ) {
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
				if ( false !== stripos( $norm, 'UPDATE wp_mc_services SET' ) ) {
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
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_services ' ) ) {
					$id = (string) $params[0];
					unset( $this->services[ $id ] );
					return 1;
				}

				// Assignments writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_service_doctors ' ) ) {
					$key                       = (string) $params[0] . ':' . (string) $params[1];
					$this->assignments[ $key ] = [
						'service_id' => (string) $params[0],
						'doctor_id'  => (string) $params[1],
						'created_at' => $this->utc_now,
					];
					return 1;
				}
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_service_doctors ' ) ) {
					if ( 2 === count( $params ) ) {
						$key = (string) $params[0] . ':' . (string) $params[1];
						$ex  = isset( $this->assignments[ $key ] ) ? 1 : 0;
						unset( $this->assignments[ $key ] );
						return $ex;
					}
					$target = (string) $params[0];
					$count  = 0;
					foreach ( $this->assignments as $key => $row ) {
						if ( $row['service_id'] === $target || $row['doctor_id'] === $target ) {
							unset( $this->assignments[ $key ] );
							++$count;
						}
					}
					return $count;
				}

				// Tombstones, holds, slots, drafts writes.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_booked_tombstones ' ) ) {
					$this->tombstones[] = [
						'tombstone_id'    => $params[0],
						'slot_id'         => $params[1],
						'doctor_id'       => $params[2],
						'service_id'      => null,
						'doctor_name_fa'  => $params[3],
						'doctor_name_ar'  => $params[4],
						'doctor_name_en'  => $params[5],
						'service_name_fa' => null,
						'service_name_ar' => null,
						'service_name_en' => null,
						'starts_at_utc'   => $params[6],
						'ends_at_utc'     => $params[7],
						'terminal_state'  => $params[8],
						'created_at'      => $this->utc_now,
					];
					return 1;
				}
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
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_doctor_slots ' ) ) {
					if ( false !== stripos( $norm, 'WHERE slot_id =' ) && isset( $this->slots[ $params[0] ] ) ) {
						unset( $this->slots[ $params[0] ] );
						return 1;
					}
					$count = 0;
					foreach ( $this->slots as $slot_id => $row ) {
						if ( 1 === count( $params ) && $row['doctor_id'] === $params[0] ) {
							unset( $this->slots[ $slot_id ] );
							++$count;
						} elseif ( in_array( $slot_id, $params, true ) ) {
							unset( $this->slots[ $slot_id ] );
							++$count;
						}
					}
					return $count;
				}
				if ( false !== stripos( $norm, 'UPDATE wp_mc_doctor_slots SET state =' ) ) {
					$new_state = (string) $params[0];
					$enabled   = (int) $params[1];
					$sid       = (string) $params[2];
					if ( isset( $this->slots[ $sid ] ) ) {
						$this->slots[ $sid ]['state']   = $new_state;
						$this->slots[ $sid ]['enabled'] = $enabled;
						return 1;
					}
					return 0;
				}
				if ( false !== stripos( $norm, 'UPDATE wp_mc_doctor_slots SET local_date =' ) ) {
					$local_date = (string) $params[0];
					$local_time = (string) $params[1];
					$sid        = (string) $params[2];
					if ( isset( $this->slots[ $sid ] ) ) {
						$this->slots[ $sid ]['local_date']       = $local_date;
						$this->slots[ $sid ]['local_start_time'] = $local_time;
						return 1;
					}
					return 0;
				}
				if ( false !== stripos( $norm, 'DELETE FROM wp_mc_calendar_drafts ' ) ) {
					if ( [] === $params ) {
						$count        = count( $this->drafts );
						$this->drafts = [];
						return $count;
					}
					$doc_id = (string) $params[0];
					$count  = 0;
					foreach ( $this->drafts as $idx => $draft ) {
						if ( $draft['doctor_id'] === $doc_id ) {
							unset( $this->drafts[ $idx ] );
							++$count;
						}
					}
					return $count;
				}

				// Terms, Didar settings, Didar field maps, Scheduling settings.
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_booking_terms ' ) ) {
					$this->terms = [
						'settings_id' => 1,
						'terms_fa'    => (string) $params[1],
						'terms_ar'    => (string) $params[2],
						'terms_en'    => (string) $params[3],
						'created_at'  => $this->terms['created_at'] ?? $this->utc_now,
						'updated_at'  => $this->utc_now,
					];
					return 1;
				}
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_didar_settings ' ) ) {
					$this->didar_settings = [
						'settings_id'        => 1,
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => $this->didar_settings['created_at'] ?? $this->utc_now,
						'updated_at'         => $this->utc_now,
					];
					return 1;
				}
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_didar_field_map ' ) ) {
					$key                      = (string) $params[0];
					$this->field_maps[ $key ] = [
						'local_key'     => $key,
						'didar_key'     => (string) $params[1],
						'expected_type' => (string) $params[2],
						'is_required'   => (int) $params[3],
						'verified_at'   => (string) $params[4],
						'created_at'    => $this->field_maps[ $key ]['created_at'] ?? $this->utc_now,
						'updated_at'    => $this->utc_now,
					];
					return 1;
				}
				if ( false !== stripos( $norm, 'INSERT INTO wp_mc_scheduling_settings ' ) ) {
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
				if ( false !== stripos( $norm, 'UPDATE wp_mc_scheduling_settings ' ) ) {
					if ( null === $this->scheduling_settings ) {
						return 0;
					}
					if ( false !== stripos( $norm, 'site_timezone =' ) ) {
						$this->scheduling_settings['site_timezone'] = (string) $params[0];
					} else {
						$this->scheduling_settings['duration_minutes'] = (int) $params[0];
						$this->scheduling_settings['day_start']        = (string) $params[1];
						$this->scheduling_settings['day_end']          = (string) $params[2];
					}
					++$this->scheduling_settings['revision'];
					$this->scheduling_settings['updated_at'] = $this->utc_now;
					return 1;
				}

				return 0;
			}

			/**
			 * Queries single row.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Bound parameters.
			 * @return array<string, mixed>|null
			 */
			private function fetch_row( string $sql, array $params = [] ): ?array {
				$rows = $this->fetch_all( $sql, $params );

				return $rows[0] ?? null;
			}

			/**
			 * Queries multiple rows.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Bound parameters.
			 * @return array<int, array<string, mixed>>
			 */
			private function fetch_all( string $sql, array $params = [] ): array {
				$norm = $this->normalize_sql( $sql );

				if ( false !== stripos( $norm, 'FROM wp_mc_calendar_revisions' ) ) {
					if ( [] !== $params && false !== stripos( $norm, 'WHERE doctor_id =' ) ) {
						return isset( $this->revisions[ $params[0] ] ) ? [ $this->revisions[ $params[0] ] ] : [];
					}
					return array_values( $this->revisions );
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_scheduling_settings' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_booking_terms' ) ) {
					return null !== $this->terms ? [ $this->terms ] : [];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_didar_settings' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_didar_field_map' ) ) {
					if ( [] !== $params && false !== stripos( $norm, 'WHERE local_key =' ) ) {
						return isset( $this->field_maps[ $params[0] ] ) ? [ $this->field_maps[ $params[0] ] ] : [];
					}
					if ( [] !== $params && false !== stripos( $norm, 'WHERE didar_key =' ) ) {
						$rows = [];
						foreach ( $this->field_maps as $row ) {
							if ( $row['didar_key'] === $params[0] ) {
								$rows[] = $row;
							}
						}
						return $rows;
					}
					return array_values( $this->field_maps );
				}

				if ( false !== stripos( $norm, 'COUNT(*)' ) && false !== stripos( $norm, 'wp_mc_calendar_drafts' ) ) {
					return [ [ 'draft_count' => count( $this->drafts ) ] ];
				}

				if ( false !== stripos( $norm, 'INNER JOIN wp_mc_service_doctors' ) && false !== stripos( $norm, 'FROM wp_mc_doctors' ) ) {
					$service_id = (string) $params[0];
					$rows       = [];
					foreach ( $this->assignments as $link ) {
						if ( $link['service_id'] === $service_id && isset( $this->doctors[ $link['doctor_id'] ] ) ) {
							$rows[] = $this->doctors[ $link['doctor_id'] ];
						}
					}
					return $rows;
				}

				if ( false !== stripos( $norm, 'INNER JOIN wp_mc_service_doctors' ) && false !== stripos( $norm, 'FROM wp_mc_services' ) ) {
					$doctor_id = (string) $params[0];
					$rows      = [];
					foreach ( $this->assignments as $link ) {
						if ( $link['doctor_id'] === $doctor_id && isset( $this->services[ $link['service_id'] ] ) ) {
							$rows[] = $this->services[ $link['service_id'] ];
						}
					}
					return $rows;
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_service_doctors' ) ) {
					if ( 2 === count( $params ) ) {
						$key = (string) $params[0] . ':' . (string) $params[1];
						return isset( $this->assignments[ $key ] ) ? [ $this->assignments[ $key ] ] : [];
					}
					$service_id = (string) $params[0];
					$rows       = [];
					foreach ( $this->assignments as $link ) {
						if ( $link['service_id'] === $service_id ) {
							$rows[] = [ 'doctor_id' => $link['doctor_id'] ];
						}
					}
					return $rows;
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_doctors' ) ) {
					if ( [] !== $params && false !== stripos( $norm, 'WHERE doctor_id =' ) ) {
						return isset( $this->doctors[ $params[0] ] ) ? [ $this->doctors[ $params[0] ] ] : [];
					}
					return array_values( $this->doctors );
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_services' ) ) {
					if ( [] !== $params && false !== stripos( $norm, 'WHERE service_id =' ) ) {
						return isset( $this->services[ $params[0] ] ) ? [ $this->services[ $params[0] ] ] : [];
					}
					return array_values( $this->services );
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_booked_tombstones' ) ) {
					if ( [] !== $params && false !== stripos( $norm, 'WHERE slot_id =' ) ) {
						$rows = [];
						foreach ( $this->tombstones as $row ) {
							if ( $row['slot_id'] === $params[0] ) {
								$rows[] = $row;
							}
						}
						return $rows;
					}
					return $this->tombstones;
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_doctor_slots' ) ) {
					$rows = [];
					foreach ( $this->slots as $slot ) {
						if ( [] !== $params && false !== stripos( $norm, 'WHERE doctor_id =' ) && $slot['doctor_id'] !== $params[0] ) {
							continue;
						}
						if ( [] !== $params && false !== stripos( $norm, 'WHERE slot_id IN' ) && ! in_array( $slot['slot_id'], $params, true ) ) {
							continue;
						}
						if ( [] !== $params && false !== stripos( $norm, 'WHERE doctor_id IN' ) && ! in_array( $slot['doctor_id'], $params, true ) ) {
							continue;
						}
						$rows[] = $slot;
					}
					return $rows;
				}

				if ( false !== stripos( $norm, 'FROM wp_mc_slot_holds' ) ) {
					$rows = [];
					foreach ( $this->holds as $hold ) {
						if ( [] !== $params && false !== stripos( $norm, 'WHERE slot_id IN' ) && ! in_array( $hold['slot_id'], $params, true ) ) {
							continue;
						}
						$rows[] = $hold;
					}
					return $rows;
				}

				return [];
			}

			/**
			 * Normalizes SQL whitespace and backticks cleanly.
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
			 * @param string $prefix   Prefix string.
			 * @return bool
			 */
			private function starts_with( string $haystack, string $prefix ): bool {
				return 0 === strncasecmp( $haystack, $prefix, strlen( $prefix ) );
			}
		};
	}
}
