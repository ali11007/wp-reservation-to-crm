<?php
/**
 * Unit tests for ServiceDoctorAssignmentService, ServiceDoctorAssignmentRepository, and eligibility queries (IMP-013).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\AssignmentInvalidationHookInterface;
use MahanClinic\Booking\Booking\Catalog\AssignmentRevisionImpactRequest;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies M:N assignment integrity, public active filtering, calendar-revision bumps, and invalidation events.
 */
final class ServiceDoctorAssignmentTest extends TestCase {

	/**
	 * Verifies assignment validation, duplicate prevention, parent checks, and transactional revision bump.
	 */
	public function test_assign_validates_parents_prevents_duplicates_and_increments_calendar_revision(): void {
		$conn               = $this->create_assignment_db_fake();
		$assignment_service = $this->create_assignment_service( $conn, true );
		$doctor_service     = $this->create_doctor_service( $conn, true );
		$catalog_service    = $this->create_catalog_service( $conn, true );

		$service = $catalog_service->create(
			[
				'fa' => 'دندانپزشکی',
				'ar' => 'طب الأسنان',
				'en' => 'Dental',
			],
			true
		);
		$doctor  = $doctor_service->create(
			[
				'fa' => 'دکتر رضایی',
				'ar' => 'د. رضائي',
				'en' => 'Dr. Rezaei',
			],
			true
		);

		$this->assertSame( 1, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );

		$assignment_service->assign( $service->service_id(), $doctor->doctor_id() );

		$this->assertTrue( $conn->revision_bumped_inside_transaction );
		$this->assertSame( 2, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );
		$this->assertSame( 42, $conn->revisions[ $doctor->doctor_id_binary() ]['updated_by_user_id'] );
		$this->assertCount( 1, $assignment_service->list_assigned_doctors_for_admin( $service->service_id() ) );
		$this->assertCount( 1, $assignment_service->list_assigned_services_for_admin( $doctor->doctor_id() ) );

		// Duplicate assignment is rejected without incrementing revision.
		try {
			$assignment_service->assign( $service->service_id(), $doctor->doctor_id() );
			$this->fail( 'Expected CatalogValidationException on duplicate assignment.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'already assigned', strtolower( $exception->getMessage() ) );
		}
		$this->assertSame( 2, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );

		// Missing service parent fails inside transaction.
		$missing_uuid = Uuid::generate_v4();
		try {
			$assignment_service->assign( $missing_uuid, $doctor->doctor_id() );
			$this->fail( 'Expected CatalogValidationException for missing service.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'service', strtolower( $exception->getMessage() ) );
		}

		// Missing doctor parent fails inside transaction.
		try {
			$assignment_service->assign( $service->service_id(), $missing_uuid );
			$this->fail( 'Expected CatalogValidationException for missing doctor.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'doctor', strtolower( $exception->getMessage() ) );
		}

		// Repository layer also translates SQL 1062 duplicate key race errors cleanly on a fresh pair.
		$repo                  = new ServiceDoctorAssignmentRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$conn->force_next_1062 = true;
		$this->expectException( CatalogValidationException::class );
		$repo->insert_assignment( $service->service_id_binary(), Uuid::generate_v4_binary() );
	}

	/**
	 * Verifies public queries filter inactive services, inactive doctors, and unassigned active doctors.
	 */
	public function test_public_eligibility_queries_filter_active_services_active_doctors_and_assignments(): void {
		$conn               = $this->create_assignment_db_fake();
		$assignment_service = $this->create_assignment_service( $conn, true );
		$doctor_service     = $this->create_doctor_service( $conn, true );
		$catalog_service    = $this->create_catalog_service( $conn, true );

		$active_service   = $catalog_service->create(
			[
				'fa' => 'قلب و عروق',
				'ar' => 'القلب',
				'en' => 'Cardiology',
			],
			true
		);
		$inactive_service = $catalog_service->create(
			[
				'fa' => 'پوست',
				'ar' => 'الجلدية',
				'en' => 'Dermatology',
			],
			false
		);

		$active_assigned_doctor   = $doctor_service->create(
			[
				'fa' => 'دکتر الف',
				'ar' => 'د. ألف',
				'en' => 'Dr. Alpha',
			],
			true
		);
		$inactive_assigned_doctor = $doctor_service->create(
			[
				'fa' => 'دکتر ب',
				'ar' => 'د. باء',
				'en' => 'Dr. Beta',
			],
			false
		);
		$active_unassigned_doctor = $doctor_service->create(
			[
				'fa' => 'دکتر ج',
				'ar' => 'د. جيم',
				'en' => 'Dr. Gamma',
			],
			true
		);

		$assignment_service->assign( $active_service->service_id(), $active_assigned_doctor->doctor_id() );
		$assignment_service->assign( $active_service->service_id(), $inactive_assigned_doctor->doctor_id() );
		$assignment_service->assign( $inactive_service->service_id(), $active_assigned_doctor->doctor_id() );

		// Public active services include only active services.
		$public_services = $assignment_service->list_active_services_for_public();
		$this->assertCount( 1, $public_services );
		$this->assertSame( $active_service->service_id(), $public_services[0]->service_id() );

		// Admin service->doctors includes both active and inactive assigned doctors.
		$this->assertCount( 2, $assignment_service->list_assigned_doctors_for_admin( $active_service->service_id() ) );

		// Public service->doctors excludes inactive and unassigned doctors.
		$public_doctors = $assignment_service->list_eligible_doctors_for_service_public( $active_service->service_id() );
		$this->assertCount( 1, $public_doctors );
		$this->assertSame( $active_assigned_doctor->doctor_id(), $public_doctors[0]->doctor_id() );

		// Inactive service returns zero public eligible doctors even if active doctor is assigned.
		$this->assertSame( [], $assignment_service->list_eligible_doctors_for_service_public( $inactive_service->service_id() ) );

		// Pair eligibility matches active service + active doctor + active assignment.
		$this->assertTrue( $assignment_service->is_pair_eligible_for_public_booking( $active_service->service_id(), $active_assigned_doctor->doctor_id() ) );
		$this->assertFalse( $assignment_service->is_pair_eligible_for_public_booking( $active_service->service_id(), $inactive_assigned_doctor->doctor_id() ) );
		$this->assertFalse( $assignment_service->is_pair_eligible_for_public_booking( $active_service->service_id(), $active_unassigned_doctor->doctor_id() ) );
		$this->assertFalse( $assignment_service->is_pair_eligible_for_public_booking( $inactive_service->service_id(), $active_assigned_doctor->doctor_id() ) );

		// Deactivating doctor immediately drops public eligibility.
		$doctor_service->deactivate( $active_assigned_doctor->doctor_id() );
		$this->assertSame( [], $assignment_service->list_eligible_doctors_for_service_public( $active_service->service_id() ) );
		$this->assertFalse( $assignment_service->is_pair_eligible_for_public_booking( $active_service->service_id(), $active_assigned_doctor->doctor_id() ) );

		// Deactivating service immediately drops it from public services.
		$catalog_service->update(
			$active_service->service_id(),
			[
				'fa' => 'قلب و عروق',
				'ar' => 'القلب',
				'en' => 'Cardiology',
			],
			false,
			'any',
			null,
			null
		);
		$this->assertSame( [], $assignment_service->list_active_services_for_public() );
	}

	/**
	 * Verifies unassign and sync bump calendar revisions and invoke AssignmentInvalidationHookInterface inside transaction.
	 */
	public function test_unassign_and_sync_increment_revision_and_invoke_invalidation_hook_inside_transaction(): void {
		$conn                      = $this->create_assignment_db_fake();
		$conn->scheduling_revision = 5;
		$events                    = [];
		$hook                      = $this->create_recording_hook( $conn, $events );
		$assignment_service        = $this->create_assignment_service( $conn, true, $hook );
		$doctor_service            = $this->create_doctor_service( $conn, true );
		$catalog_service           = $this->create_catalog_service( $conn, true );

		$service = $catalog_service->create(
			[
				'fa' => 'چشم پزشکی',
				'ar' => 'طب العيون',
				'en' => 'Ophthalmology',
			],
			true
		);
		$doctor1 = $doctor_service->create(
			[
				'fa' => 'دکتر یک',
				'ar' => 'د. واحد',
				'en' => 'Dr. One',
			],
			true
		);
		$doctor2 = $doctor_service->create(
			[
				'fa' => 'دکتر دو',
				'ar' => 'د. اثنان',
				'en' => 'Dr. Two',
			],
			true
		);
		$doctor3 = $doctor_service->create(
			[
				'fa' => 'دکتر سه',
				'ar' => 'د. ثلاثة',
				'en' => 'Dr. Three',
			],
			true
		);

		$assignment_service->assign( $service->service_id(), $doctor1->doctor_id() );
		$assignment_service->assign( $service->service_id(), $doctor2->doctor_id() );
		$this->assertSame( 2, $conn->revisions[ $doctor1->doctor_id_binary() ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $doctor2->doctor_id_binary() ]['revision'] );
		$this->assertSame( [], $events );

		// Unassign fires revision increment (2 -> 3) and invalidation hook in the same transaction.
		$removed = $assignment_service->unassign( $service->service_id(), $doctor1->doctor_id() );
		$this->assertTrue( $removed );
		$this->assertSame( 3, $conn->revisions[ $doctor1->doctor_id_binary() ]['revision'] );
		$this->assertCount( 1, $events );
		$this->assertTrue( $events[0]['in_transaction'] );
		$this->assertSame( AssignmentRevisionImpactRequest::REASON_ASSIGNMENT_REMOVED, $events[0]['impact']->reason() );
		$this->assertSame( $service->service_id(), $events[0]['impact']->service_id() );
		$this->assertSame( $doctor1->doctor_id(), $events[0]['impact']->doctor_id() );
		$this->assertSame( $service->service_id_binary(), $events[0]['impact']->service_id_binary() );
		$this->assertSame( $doctor1->doctor_id_binary(), $events[0]['impact']->doctor_id_binary() );
		$this->assertSame( 2, $events[0]['impact']->previous_doctor_revision() );
		$this->assertSame( 3, $events[0]['impact']->new_doctor_revision() );
		$this->assertSame( 5, $events[0]['impact']->scheduling_revision() );

		// Idempotent unassign when pair does not exist returns false without side effects.
		$this->assertFalse( $assignment_service->unassign( $service->service_id(), $doctor1->doctor_id() ) );
		$this->assertSame( 3, $conn->revisions[ $doctor1->doctor_id_binary() ]['revision'] );
		$this->assertCount( 1, $events );

		// Sync adds doctor3 while preserving doctor2 without bumping doctor2's revision.
		$sync_add = $assignment_service->sync_service_doctors(
			$service->service_id(),
			[ $doctor2->doctor_id(), $doctor3->doctor_id() ]
		);
		$this->assertSame( [ $doctor3->doctor_id() ], $sync_add['added'] );
		$this->assertSame( [], $sync_add['removed'] );
		$this->assertSame( 2, $conn->revisions[ $doctor2->doctor_id_binary() ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $doctor3->doctor_id_binary() ]['revision'] );
		$this->assertCount( 1, $events );

		// Sync removing doctor2 deletes assignment, bumps doctor2 revision (2 -> 3), and triggers hook.
		$sync_remove = $assignment_service->sync_service_doctors(
			$service->service_id(),
			[ $doctor3->doctor_id() ]
		);
		$this->assertSame( [], $sync_remove['added'] );
		$this->assertSame( [ $doctor2->doctor_id() ], $sync_remove['removed'] );
		$this->assertSame( 3, $conn->revisions[ $doctor2->doctor_id_binary() ]['revision'] );
		$this->assertSame( 2, $conn->revisions[ $doctor3->doctor_id_binary() ]['revision'] );
		$this->assertCount( 2, $events );
		$this->assertSame( $doctor2->doctor_id(), $events[1]['impact']->doctor_id() );
		$this->assertSame( 2, $events[1]['impact']->previous_doctor_revision() );
		$this->assertSame( 3, $events[1]['impact']->new_doctor_revision() );

		// Duplicate doctor UUIDs inside sync payload are rejected cleanly.
		$this->expectException( CatalogValidationException::class );
		$assignment_service->sync_service_doctors(
			$service->service_id(),
			[ $doctor3->doctor_id(), $doctor3->doctor_id() ]
		);
	}

	/**
	 * Verifies non-admin requests fail with HTTP 403 while public queries remain accessible.
	 */
	public function test_non_admin_is_rejected_on_assignment_mutations_and_admin_listings(): void {
		$conn              = $this->create_assignment_db_fake();
		$admin_assignments = $this->create_assignment_service( $conn, true );
		$guest_assignments = $this->create_assignment_service( $conn, false );
		$doctor_service    = $this->create_doctor_service( $conn, true );
		$catalog_service   = $this->create_catalog_service( $conn, true );

		$service = $catalog_service->create(
			[
				'fa' => 'ارتوپدی',
				'ar' => 'العظام',
				'en' => 'Orthopedics',
			],
			true
		);
		$doctor  = $doctor_service->create(
			[
				'fa' => 'دکتر امیری',
				'ar' => 'د. أميري',
				'en' => 'Dr. Amiri',
			],
			true
		);
		$admin_assignments->assign( $service->service_id(), $doctor->doctor_id() );

		// Public read queries succeed without admin login.
		$this->assertCount( 1, $guest_assignments->list_active_services_for_public() );
		$this->assertCount( 1, $guest_assignments->list_eligible_doctors_for_service_public( $service->service_id() ) );
		$this->assertTrue( $guest_assignments->is_pair_eligible_for_public_booking( $service->service_id(), $doctor->doctor_id() ) );

		// Admin operations fail with 403.
		$guarded_calls = [
			static fn () => $guest_assignments->assign( $service->service_id(), $doctor->doctor_id() ),
			static fn () => $guest_assignments->unassign( $service->service_id(), $doctor->doctor_id() ),
			static fn () => $guest_assignments->sync_service_doctors( $service->service_id(), [ $doctor->doctor_id() ] ),
			static fn () => $guest_assignments->list_assigned_doctors_for_admin( $service->service_id() ),
			static fn () => $guest_assignments->list_assigned_services_for_admin( $doctor->doctor_id() ),
		];

		foreach ( $guarded_calls as $call ) {
			try {
				$call();
				$this->fail( 'Expected CatalogValidationException for non-admin user.' );
			} catch ( CatalogValidationException $exception ) {
				$this->assertSame( 403, $exception->getCode() );
			}
		}
	}

	/**
	 * Builds ServiceDoctorAssignmentService for tests.
	 *
	 * @param QueryableDatabaseConnectionInterface     $conn     Connection fake.
	 * @param bool                                     $is_admin Whether actor has manage_options.
	 * @param AssignmentInvalidationHookInterface|null $hook     Optional hook spy.
	 * @return ServiceDoctorAssignmentService
	 */
	private function create_assignment_service(
		QueryableDatabaseConnectionInterface $conn,
		bool $is_admin,
		?AssignmentInvalidationHookInterface $hook = null
	): ServiceDoctorAssignmentService {
		$config = new NonSecretConfig( null, null, 'wp_' );

		return new ServiceDoctorAssignmentService(
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new ServiceRepository( $conn, $config ),
			new DoctorRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			$this->create_admin_guard( $is_admin ),
			$hook,
			static fn (): int => 42
		);
	}

	/**
	 * Builds DoctorService for test fixture setup.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Connection fake.
	 * @param bool                                 $is_admin Whether actor has manage_options.
	 * @return DoctorService
	 */
	private function create_doctor_service( QueryableDatabaseConnectionInterface $conn, bool $is_admin ): DoctorService {
		$config = new NonSecretConfig( null, null, 'wp_' );

		return new DoctorService(
			new DoctorRepository( $conn, $config ),
			new DoctorSlotRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			$this->create_admin_guard( $is_admin ),
			null,
			static fn (): int => 42
		);
	}

	/**
	 * Builds ServiceDomainService for test fixture setup.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Connection fake.
	 * @param bool                                 $is_admin Whether actor has manage_options.
	 * @return ServiceDomainService
	 */
	private function create_catalog_service( QueryableDatabaseConnectionInterface $conn, bool $is_admin ): ServiceDomainService {
		$config = new NonSecretConfig( null, null, 'wp_' );

		return new ServiceDomainService(
			new ServiceRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			$this->create_admin_guard( $is_admin )
		);
	}

	/**
	 * Creates CapabilityGuard stub.
	 *
	 * @param bool $is_admin Admin status.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool $is_admin ): CapabilityGuard {
		return new CapabilityGuard(
			static fn ( string $capability ): bool => $is_admin && 'manage_options' === $capability,
			static fn (): bool => $is_admin
		);
	}

	/**
	 * Creates an AssignmentInvalidationHookInterface spy recording transaction state and impact payloads.
	 *
	 * @param object                  $conn   In-memory connection fake.
	 * @param array<int,array<mixed>> $events Reference to recorded event entries.
	 * @return AssignmentInvalidationHookInterface
	 */
	private function create_recording_hook( object $conn, array &$events ): AssignmentInvalidationHookInterface {
		return new class( $conn, $events ) implements AssignmentInvalidationHookInterface {
			/**
			 * Connection fake.
			 *
			 * @var object
			 */
			private object $conn;

			/**
			 * Event recorder.
			 *
			 * @var array<int,array<mixed>>
			 */
			private array $events;

			/**
			 * Constructor.
			 *
			 * @param object                  $conn   Connection fake.
			 * @param array<int,array<mixed>> $events Recorded events reference.
			 */
			public function __construct( object $conn, array &$events ) {
				$this->conn   = $conn;
				$this->events = &$events;
			}

			/**
			 * Records assignment-removal invalidation call.
			 *
			 * @param ServiceRecord                   $service        Locked service.
			 * @param DoctorRecord                    $doctor         Locked doctor.
			 * @param AssignmentRevisionImpactRequest $impact_request Impact descriptor.
			 * @return void
			 */
			public function on_assignment_removed(
				ServiceRecord $service,
				DoctorRecord $doctor,
				AssignmentRevisionImpactRequest $impact_request
			): void {
				$this->events[] = [
					'service'        => $service,
					'doctor'         => $doctor,
					'impact'         => $impact_request,
					'in_transaction' => $this->conn->in_transaction,
				];
			}
		};
	}

	/**
	 * Builds an in-memory queryable fake supporting mc_services, mc_doctors, mc_calendar_revisions, and mc_service_doctors.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_assignment_db_fake(): QueryableDatabaseConnectionInterface {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored services keyed by 16-byte binary UUID.
			 *
			 * @var array<string,array<string,mixed>>
			 */
			public array $services = [];

			/**
			 * Stored doctors keyed by 16-byte binary UUID.
			 *
			 * @var array<string,array<string,mixed>>
			 */
			public array $doctors = [];

			/**
			 * Stored calendar revisions keyed by 16-byte binary doctor UUID.
			 *
			 * @var array<string,array<string,mixed>>
			 */
			public array $revisions = [];

			/**
			 * Stored service-doctor assignments keyed by binary pair concatenation.
			 *
			 * @var array<string,array{service_id:string,doctor_id:string,created_at:string,updated_at:string}>
			 */
			public array $assignments = [];

			/**
			 * Configured global scheduling revision.
			 *
			 * @var int
			 */
			public int $scheduling_revision = 1;

			/**
			 * Forces the next assignment insert to raise SQL 1062 duplicate error.
			 *
			 * @var bool
			 */
			public bool $force_next_1062 = false;

			/**
			 * Active transaction flag.
			 *
			 * @var bool
			 */
			public bool $in_transaction = false;

			/**
			 * Tracks whether the last calendar revision increment occurred inside a transaction.
			 *
			 * @var bool
			 */
			public bool $revision_bumped_inside_transaction = false;

			/**
			 * Monotonic timestamp counter for deterministic ordering.
			 *
			 * @var int
			 */
			private int $seq = 1;

			/**
			 * Error suppression flag.
			 *
			 * @var bool
			 */
			private bool $suppress = false;

			/**
			 * Executes a raw SQL control statement.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( 'START TRANSACTION' === $sql ) {
					$this->in_transaction = true;
				} elseif ( 'COMMIT' === $sql || 'ROLLBACK' === $sql ) {
					$this->in_transaction = false;
				}

				return true;
			}

			/**
			 * Returns a single scalar value for verification queries.
			 *
			 * @param string $sql SQL statement.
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
			 * @param string           $sql    SQL query.
			 * @param array<int,mixed> $params Positional parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulating SQL 1062 duplicate key.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_services`' ) ) {
					$now                          = $this->next_timestamp();
					$this->services[ $params[0] ] = [
						'service_id'   => $params[0],
						'name_fa'      => $params[1],
						'name_ar'      => $params[2],
						'name_en'      => $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'gender_rule'  => $params[6],
						'min_age'      => $params[7],
						'max_age'      => $params[8],
						'fields_json'  => $params[9],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_services`' ) ) {
					$id = $params[9];
					if ( ! isset( $this->services[ $id ] ) ) {
						return 0;
					}

					$this->services[ $id ]['name_fa']      = $params[0];
					$this->services[ $id ]['name_ar']      = $params[1];
					$this->services[ $id ]['name_en']      = $params[2];
					$this->services[ $id ]['is_active']    = (int) $params[3];
					$this->services[ $id ]['thumbnail_id'] = $params[4];
					$this->services[ $id ]['gender_rule']  = $params[5];
					$this->services[ $id ]['min_age']      = $params[6];
					$this->services[ $id ]['max_age']      = $params[7];
					$this->services[ $id ]['fields_json']  = $params[8];
					$this->services[ $id ]['updated_at']   = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctors`' ) ) {
					$now                         = $this->next_timestamp();
					$this->doctors[ $params[0] ] = [
						'doctor_id'    => $params[0],
						'name_fa'      => $params[1],
						'name_ar'      => $params[2],
						'name_en'      => $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctors`' ) ) {
					$id = $params[5];
					if ( ! isset( $this->doctors[ $id ] ) ) {
						return 0;
					}

					$this->doctors[ $id ]['name_fa']      = $params[0];
					$this->doctors[ $id ]['name_ar']      = $params[1];
					$this->doctors[ $id ]['name_en']      = $params[2];
					$this->doctors[ $id ]['is_active']    = (int) $params[3];
					$this->doctors[ $id ]['thumbnail_id'] = $params[4];
					$this->doctors[ $id ]['updated_at']   = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_revisions`' ) ) {
					$this->revisions[ $params[0] ] = [
						'doctor_id'           => $params[0],
						'revision'            => 1,
						'scheduling_revision' => (int) $params[1],
						'updated_by_user_id'  => $params[2],
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1' ) ) {
					$doctor_id = $params[1];
					if ( ! isset( $this->revisions[ $doctor_id ] ) ) {
						return 0;
					}

					$this->revision_bumped_inside_transaction            = $this->in_transaction;
					$this->revisions[ $doctor_id ]['revision']          += 1;
					$this->revisions[ $doctor_id ]['updated_by_user_id'] = $params[0];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_service_doctors`' ) ) {
					if ( $this->force_next_1062 ) {
						$this->force_next_1062 = false;
						throw new DatabaseQueryException( 'Duplicate entry for key PRIMARY', 1062, '23000' );
					}

					$key = $params[0] . $params[1];
					if ( isset( $this->assignments[ $key ] ) ) {
						throw new DatabaseQueryException( 'Duplicate entry for key PRIMARY', 1062, '23000' );
					}

					$now                       = $this->next_timestamp();
					$this->assignments[ $key ] = [
						'service_id' => $params[0],
						'doctor_id'  => $params[1],
						'created_at' => $now,
						'updated_at' => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$key = $params[0] . $params[1];
					if ( ! isset( $this->assignments[ $key ] ) ) {
						return 0;
					}

					unset( $this->assignments[ $key ] );

					return 1;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries.
			 *
			 * @param string           $sql    SQL query.
			 * @param array<int,mixed> $params Positional parameters.
			 * @return array<int,array<string,mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( 'SELECT @@SESSION.time_zone AS tz' === $sql ) {
					return [ [ 'tz' => '+00:00' ] ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return [ [ 'revision' => $this->scheduling_revision ] ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					$id = $params[0];
					return isset( $this->services[ $id ] ) ? [ $this->services[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `is_active` = 1' ) ) {
					return $this->sort_services(
						array_values(
							array_filter(
								$this->services,
								static fn ( array $row ): bool => 1 === (int) $row['is_active']
							)
						)
					);
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$id = $params[0];
					return isset( $this->doctors[ $id ] ) ? [ $this->doctors[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$id = $params[0];
					return isset( $this->revisions[ $id ] ) ? [ $this->revisions[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT `service_id`, `doctor_id` FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$key = $params[0] . $params[1];
					if ( ! isset( $this->assignments[ $key ] ) ) {
						return [];
					}

					return [
						[
							'service_id' => $this->assignments[ $key ]['service_id'],
							'doctor_id'  => $this->assignments[ $key ]['doctor_id'],
						],
					];
				}

				if ( false !== strpos( $sql, 'SELECT `doctor_id` FROM `wp_mc_service_doctors` WHERE `service_id` = ?' ) ) {
					$rows = [];
					foreach ( $this->assignments as $assignment ) {
						if ( $assignment['service_id'] === $params[0] ) {
							$rows[] = [ 'doctor_id' => $assignment['doctor_id'] ];
						}
					}
					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['doctor_id'], (string) $right['doctor_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` d INNER JOIN `wp_mc_service_doctors` sd ON sd.`doctor_id` = d.`doctor_id` INNER JOIN `wp_mc_services` s ON s.`service_id` = sd.`service_id` WHERE s.`service_id` = ? AND s.`is_active` = 1 AND d.`is_active` = 1' ) ) {
					$service = $this->services[ $params[0] ] ?? null;
					if ( null === $service || 1 !== (int) $service['is_active'] ) {
						return [];
					}

					$rows = [];
					foreach ( $this->assignments as $assignment ) {
						if ( $assignment['service_id'] !== $params[0] ) {
							continue;
						}
						$doctor = $this->doctors[ $assignment['doctor_id'] ] ?? null;
						if ( null !== $doctor && 1 === (int) $doctor['is_active'] ) {
							$rows[] = $doctor;
						}
					}

					return $this->sort_doctors( $rows );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` d INNER JOIN `wp_mc_service_doctors` sd ON sd.`doctor_id` = d.`doctor_id` WHERE sd.`service_id` = ?' ) ) {
					$rows = [];
					foreach ( $this->assignments as $assignment ) {
						if ( $assignment['service_id'] !== $params[0] ) {
							continue;
						}
						$doctor = $this->doctors[ $assignment['doctor_id'] ] ?? null;
						if ( null !== $doctor ) {
							$rows[] = $doctor;
						}
					}

					return $this->sort_doctors( $rows );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` s INNER JOIN `wp_mc_service_doctors` sd ON sd.`service_id` = s.`service_id` WHERE sd.`doctor_id` = ?' ) ) {
					$rows = [];
					foreach ( $this->assignments as $assignment ) {
						if ( $assignment['doctor_id'] !== $params[0] ) {
							continue;
						}
						$service = $this->services[ $assignment['service_id'] ] ?? null;
						if ( null !== $service ) {
							$rows[] = $service;
						}
					}

					return $this->sort_services( $rows );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd INNER JOIN `wp_mc_services` s ON s.`service_id` = sd.`service_id` INNER JOIN `wp_mc_doctors` d ON d.`doctor_id` = sd.`doctor_id` WHERE sd.`service_id` = ? AND sd.`doctor_id` = ? AND s.`is_active` = 1 AND d.`is_active` = 1' ) ) {
					$key     = $params[0] . $params[1];
					$service = $this->services[ $params[0] ] ?? null;
					$doctor  = $this->doctors[ $params[1] ] ?? null;
					if ( ! isset( $this->assignments[ $key ] ) || null === $service || null === $doctor ) {
						return [];
					}
					if ( 1 !== (int) $service['is_active'] || 1 !== (int) $doctor['is_active'] ) {
						return [];
					}

					return [ [ 'doctor_id' => $doctor['doctor_id'] ] ];
				}

				return [];
			}

			/**
			 * Sorts service rows deterministically.
			 *
			 * @param array<int,array<string,mixed>> $rows Service rows.
			 * @return array<int,array<string,mixed>>
			 */
			private function sort_services( array $rows ): array {
				usort(
					$rows,
					static function ( array $left, array $right ): int {
						$cmp = strcmp( (string) $left['created_at'], (string) $right['created_at'] );
						if ( 0 !== $cmp ) {
							return $cmp;
						}

						return strcmp( (string) $left['service_id'], (string) $right['service_id'] );
					}
				);

				return $rows;
			}

			/**
			 * Sorts doctor rows deterministically.
			 *
			 * @param array<int,array<string,mixed>> $rows Doctor rows.
			 * @return array<int,array<string,mixed>>
			 */
			private function sort_doctors( array $rows ): array {
				usort(
					$rows,
					static function ( array $left, array $right ): int {
						$cmp = strcmp( (string) $left['created_at'], (string) $right['created_at'] );
						if ( 0 !== $cmp ) {
							return $cmp;
						}

						return strcmp( (string) $left['doctor_id'], (string) $right['doctor_id'] );
					}
				);

				return $rows;
			}

			/**
			 * Generates monotonic UTC timestamp string.
			 *
			 * @return string
			 */
			private function next_timestamp(): string {
				$micro      = $this->seq;
				$this->seq += 1;

				return sprintf( '2026-05-01 10:00:00.%06d', $micro );
			}
		};
	}
}
