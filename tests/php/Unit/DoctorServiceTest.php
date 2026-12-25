<?php
/**
 * Unit tests for DoctorService, DoctorRepository, and LocalizedNameSet (IMP-010).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\DoctorImpactHookInterface;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies doctor CRUD, manage_options authorization, explicit fa/ar/en names, calendar-revision creation, deactivation, and deletion tombstones.
 */
final class DoctorServiceTest extends TestCase {

	/**
	 * Verifies CRUD, atomic calendar-revision creation, and active-only public eligibility.
	 */
	public function test_create_edit_list_and_active_eligibility(): void {
		$conn    = $this->create_doctor_db_fake();
		$config  = new NonSecretConfig( null, null, 'wp_' );
		$guard   = $this->create_admin_guard( true );
		$doctors = new DoctorRepository( $conn, $config );
		$slots   = new DoctorSlotRepository( $conn, $config );
		$service = new DoctorService( $doctors, $slots, new TransactionRunner( $conn ), $guard, null, static fn (): int => 42 );

		$created = $service->create(
			[
				'fa' => 'دکتر رضایی',
				'ar' => 'د. رضائي',
				'en' => 'Dr. Rezaei',
			],
			true
		);

		$this->assertTrue( $created->is_active() );
		$this->assertSame( 'دکتر رضایی', $created->names()->for_locale( 'fa' ) );
		$this->assertSame( 'Dr. Rezaei', $created->names()->for_locale( 'en' ) );

		// Required calendar revision row created in the same transaction.
		$rev_row = $conn->revisions[ $created->doctor_id_binary() ] ?? null;
		$this->assertIsArray( $rev_row );
		$this->assertSame( 1, $rev_row['revision'] );
		$this->assertSame( 3, $rev_row['scheduling_revision'] );
		$this->assertSame( 42, $rev_row['updated_by_user_id'] );

		// Edit names while keeping active.
		$updated = $service->update(
			$created->doctor_id(),
			[
				'fa' => 'دکتر مریم رضایی',
				'ar' => 'د. مريم رضائي',
				'en' => 'Dr. Maryam Rezaei',
			],
			true
		);
		$this->assertSame( 'Dr. Maryam Rezaei', $updated->names()->en() );
		$this->assertCount( 1, $service->list_active_for_public() );
		$this->assertTrue( $service->is_eligible_for_booking( $created->doctor_id() ) );

		// Deactivation retains configuration/slots, increments revision, invokes hook, and removes public eligibility.
		$hook_called = false;
		$hook        = new class( $hook_called ) implements DoctorImpactHookInterface {
			/**
			 * Spy flag.
			 *
			 * @var bool
			 */
			private bool $called;

			/**
			 * Constructor.
			 *
			 * @param bool $called Flag reference.
			 */
			public function __construct( bool &$called ) {
				$this->called = &$called;
			}

			/**
			 * Records deactivation callback.
			 *
			 * @param DoctorRecord $doctor       Doctor.
			 * @param array<mixed> $locked_slots Locked slots.
			 * @return void
			 */
			public function on_doctor_deactivating( DoctorRecord $doctor, array $locked_slots ): void {
				unset( $doctor, $locked_slots );
				$this->called = true;
			}

			/**
			 * Unused deletion callback.
			 *
			 * @param DoctorRecord $doctor       Doctor.
			 * @param array<mixed> $locked_slots Locked slots.
			 * @return void
			 */
			public function on_doctor_deleting( DoctorRecord $doctor, array $locked_slots ): void {
				unset( $doctor, $locked_slots );
			}
		};

		$service_with_hook = new DoctorService( $doctors, $slots, new TransactionRunner( $conn ), $guard, $hook );
		$deactivated       = $service_with_hook->deactivate( $created->doctor_id() );

		$this->assertFalse( $deactivated->is_active() );
		$this->assertTrue( $hook_called );
		$this->assertSame( 2, $conn->revisions[ $created->doctor_id_binary() ]['revision'] );
		$this->assertCount( 1, $service->list_for_admin() );
		$this->assertCount( 0, $service->list_active_for_public() );
		$this->assertNull( $service->find_active_for_public( $created->doctor_id() ) );
		$this->assertFalse( $service->is_eligible_for_booking( $created->doctor_id() ) );
	}

	/**
	 * Verifies unauthorized users and missing localized names are rejected without writing.
	 */
	public function test_authorization_and_explicit_three_locale_validation(): void {
		$conn    = $this->create_doctor_db_fake();
		$config  = new NonSecretConfig( null, null, 'wp_' );
		$doctors = new DoctorRepository( $conn, $config );
		$slots   = new DoctorSlotRepository( $conn, $config );

		$unauth_service = new DoctorService( $doctors, $slots, new TransactionRunner( $conn ), $this->create_admin_guard( false ) );
		try {
			$unauth_service->create(
				[
					'fa' => 'دکتر الف',
					'ar' => 'د. أ',
					'en' => 'Dr. A',
				]
			);
			$this->fail( 'Expected CatalogValidationException for unauthorized create.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}

		$auth_service = new DoctorService( $doctors, $slots, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		// Missing Arabic name (no automatic fallback).
		$this->expectException( CatalogValidationException::class );
		$auth_service->create(
			[
				'fa' => 'دکتر الف',
				'ar' => '   ',
				'en' => 'Dr. A',
			]
		);
	}

	/**
	 * Verifies deletion creates tombstones for future terminal slots, removes unbooked rows, and blocks active commit leases.
	 */
	public function test_deletion_creates_terminal_tombstones_and_blocks_in_progress_commits(): void {
		$conn    = $this->create_doctor_db_fake();
		$config  = new NonSecretConfig( null, null, 'wp_' );
		$doctors = new DoctorRepository( $conn, $config );
		$slots   = new DoctorSlotRepository( $conn, $config );
		$service = new DoctorService( $doctors, $slots, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		$doc = $service->create(
			[
				'fa' => 'دکتر حسینی',
				'ar' => 'د. حسيني',
				'en' => 'Dr. Hosseini',
			]
		);

		$slot_avail   = Uuid::generate_v4_binary();
		$slot_booked  = Uuid::generate_v4_binary();
		$slot_review  = Uuid::generate_v4_binary();
		$slot_in_prog = Uuid::generate_v4_binary();

		$conn->slots[ $slot_avail ]   = $this->make_slot_row( $slot_avail, $doc->doctor_id_binary(), SlotState::AVAILABLE, '2035-05-01 10:00:00.000000' );
		$conn->slots[ $slot_booked ]  = $this->make_slot_row( $slot_booked, $doc->doctor_id_binary(), SlotState::BOOKED, '2035-05-02 10:00:00.000000' );
		$conn->slots[ $slot_review ]  = $this->make_slot_row( $slot_review, $doc->doctor_id_binary(), SlotState::NEEDS_REVIEW_LOCKED, '2035-05-03 10:00:00.000000' );
		$conn->slots[ $slot_in_prog ] = $this->make_slot_row( $slot_in_prog, $doc->doctor_id_binary(), SlotState::BOOKING_IN_PROGRESS, '2035-05-04 10:00:00.000000' );

		// Active booking_in_progress blocks deletion safely.
		try {
			$service->delete( $doc->doctor_id() );
			$this->fail( 'Expected CatalogValidationException while booking_in_progress is active.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'booking commit lease', $exception->getMessage() );
			$this->assertArrayHasKey( $doc->doctor_id_binary(), $conn->doctors );
		}

		// Resolve in-progress slot and delete doctor.
		unset( $conn->slots[ $slot_in_prog ] );
		$res = $service->delete( $doc->doctor_id() );

		$this->assertTrue( $res['deleted'] );
		$this->assertSame( 2, $res['tombstones_created'] );
		$this->assertArrayNotHasKey( $doc->doctor_id_binary(), $conn->doctors );
		$this->assertArrayNotHasKey( $doc->doctor_id_binary(), $conn->revisions );
		$this->assertSame( [], $conn->slots );
		$this->assertCount( 2, $conn->tombstones );
		$this->assertSame( SlotState::BOOKED, $conn->tombstones[ $slot_booked ]['terminal_state'] );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->tombstones[ $slot_review ]['terminal_state'] );
		$this->assertSame( 'دکتر حسینی', $conn->tombstones[ $slot_booked ]['doctor_name_fa'] );
	}

	/**
	 * Creates a CapabilityGuard stub.
	 *
	 * @param bool $can_manage Whether manage_options is granted.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool $can_manage ): CapabilityGuard {
		return new CapabilityGuard(
			static function ( string $cap ) use ( $can_manage ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $can_manage;
			},
			static function () use ( $can_manage ): bool {
				return $can_manage;
			}
		);
	}

	/**
	 * Builds a raw slot row.
	 *
	 * @param string $slot_id   16-byte binary slot UUID.
	 * @param string $doctor_id 16-byte binary doctor UUID.
	 * @param string $state     Slot state.
	 * @param string $ends_utc  UTC end instant.
	 * @return array<string, mixed>
	 */
	private function make_slot_row( string $slot_id, string $doctor_id, string $state, string $ends_utc ): array {
		return [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => '2035-05-01',
			'local_start_time'  => '09:00:00',
			'starts_at_utc'     => '2035-05-01 09:30:00.000000',
			'ends_at_utc'       => $ends_utc,
			'state'             => $state,
			'enabled'           => 1,
			'commit_token_hash' => SlotState::BOOKING_IN_PROGRESS === $state ? str_repeat( "\xaa", 32 ) : null,
			'commit_started_at' => SlotState::BOOKING_IN_PROGRESS === $state ? '2035-05-01 13:29:00.000000' : null,
			'commit_expires_at' => SlotState::BOOKING_IN_PROGRESS === $state ? '2035-05-01 13:31:00.000000' : null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];
	}

	/**
	 * Creates a stateful in-memory DB fake for doctors, calendar revisions, slots, and tombstones.
	 *
	 * @return object
	 */
	private function create_doctor_db_fake(): object {
		return new class() implements QueryableDatabaseConnectionInterface {

			/**
			 * Doctors table rows keyed by 16-byte binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Calendar revisions keyed by 16-byte binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Slots keyed by 16-byte binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Tombstones keyed by 16-byte binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $tombstones = [];

			/**
			 * Global scheduling revision seed.
			 *
			 * @var int
			 */
			public int $scheduling_revision = 3;

			/**
			 * Executes SQL statement.
			 *
			 * @param string $sql SQL.
			 * @return bool
			 */
			public function query( string $sql ) {
				unset( $sql );

				return true;
			}

			/**
			 * Returns scalar result.
			 *
			 * @param string $sql SQL.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				return null;
			}

			/**
			 * Returns matching rows.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'mc_scheduling_settings' ) ) {
					return [ [ 'revision' => $this->scheduling_revision ] ];
				}

				if ( false !== strpos( $sql, 'mc_doctors' ) ) {
					if ( false !== strpos( $sql, 'WHERE `doctor_id` = ?' ) ) {
						$id = (string) ( $params[0] ?? '' );

						return isset( $this->doctors[ $id ] ) ? [ $this->doctors[ $id ] ] : [];
					}

					if ( false !== strpos( $sql, 'WHERE `is_active` = 1' ) ) {
						return array_values(
							array_filter(
								$this->doctors,
								static fn ( array $r ): bool => 1 === (int) $r['is_active']
							)
						);
					}

					return array_values( $this->doctors );
				}

				if ( false !== strpos( $sql, 'mc_calendar_revisions' ) ) {
					$id = (string) ( $params[0] ?? '' );

					return isset( $this->revisions[ $id ] ) ? [ $this->revisions[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'mc_doctor_slots' ) ) {
					$doc_id = (string) ( $params[0] ?? '' );

					return array_values(
						array_filter(
							$this->slots,
							static fn ( array $r ): bool => $r['doctor_id'] === $doc_id
						)
					);
				}

				return [];
			}

			/**
			 * Executes DML statements against in-memory tables.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				$now = '2026-12-07 06:00:00.000000';

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctors`' ) ) {
					$id                   = (string) $params[0];
					$this->doctors[ $id ] = [
						'doctor_id'    => $id,
						'name_fa'      => (string) $params[1],
						'name_ar'      => (string) $params[2],
						'name_en'      => (string) $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_revisions`' ) ) {
					$id                     = (string) $params[0];
					$this->revisions[ $id ] = [
						'doctor_id'           => $id,
						'revision'            => 1,
						'scheduling_revision' => (int) $params[1],
						'updated_by_user_id'  => $params[2],
						'updated_at'          => $now,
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

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions`' ) ) {
					$id = (string) $params[1];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						return 0;
					}
					++$this->revisions[ $id ]['revision'];
					$this->revisions[ $id ]['updated_by_user_id'] = $params[0];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_booked_tombstones`' ) ) {
					$slot_id                      = (string) $params[1];
					$this->tombstones[ $slot_id ] = [
						'tombstone_id'   => (string) $params[0],
						'slot_id'        => $slot_id,
						'doctor_id'      => (string) $params[2],
						'doctor_name_fa' => (string) $params[3],
						'doctor_name_ar' => (string) $params[4],
						'doctor_name_en' => (string) $params[5],
						'starts_at_utc'  => (string) $params[6],
						'ends_at_utc'    => (string) $params[7],
						'terminal_state' => (string) $params[8],
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots`' ) ) {
					$doc_id = (string) $params[0];
					foreach ( $this->slots as $sid => $row ) {
						if ( $row['doctor_id'] === $doc_id ) {
							unset( $this->slots[ $sid ] );
						}
					}

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_revisions`' ) ) {
					$doc_id = (string) $params[0];
					unset( $this->revisions[ $doc_id ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctors`' ) ) {
					$doc_id = (string) $params[0];
					if ( ! isset( $this->doctors[ $doc_id ] ) ) {
						return 0;
					}
					unset( $this->doctors[ $doc_id ] );

					return 1;
				}

				return 0;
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
