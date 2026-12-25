<?php
/**
 * Unit tests for ApprovedFixedFieldRegistry, DidarFieldMapService, DidarExtraFieldMappingChecker, and IntegrationReadinessEvaluator (IMP-014).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Didar\FieldMap\AdminFieldMapReviewItem;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFieldDefinition;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapException;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\FieldMap\PublicIntegrationReadiness;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies fixed field-map registry invariants, uniqueness/type constraints, Release 1 extra gate, readiness matrix, and mapping-ID redaction.
 */
final class DidarFieldMapReadinessTest extends TestCase {

	/**
	 * Deterministic test master key for DidarSettingsService fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-014-readiness';

	/**
	 * Verifies approved fixed registry contents, uniqueness, DropDown options, and Release 1 empty extras.
	 */
	public function test_registry_contains_11_unique_approved_release1_fixed_fields_and_rejects_invalid_extras(): void {
		$registry = new ApprovedFixedFieldRegistry();
		$fixed    = $registry->fixed_definitions();

		$this->assertCount( 11, $fixed );
		$this->assertSame( [], $registry->extra_definitions() );
		$this->assertSame( 'Field_8783_0_23', $fixed['first_name']->didar_key() );
		$this->assertSame( ApprovedFieldDefinition::TYPE_TEXTBOX, $fixed['first_name']->expected_type() );
		$this->assertSame( 'Field_8783_4_27', $fixed['gender']->didar_key() );
		$this->assertSame( ApprovedFieldDefinition::TYPE_DROPDOWN, $fixed['gender']->expected_type() );
		$this->assertSame( [ 'مرد', 'زن' ], $fixed['gender']->allowed_options() );
		$this->assertSame( 'Field_8783_1_4', $fixed['service_name_fa']->didar_key() );
		$this->assertSame( ApprovedFieldDefinition::TYPE_TEXTAREA, $fixed['service_name_fa']->expected_type() );
		$this->assertSame( 'Field_8783_0_32', $fixed['appointment_time']->didar_key() );

		// Ensure all 11 didar_keys are unique.
		$didar_keys = array_map(
			static fn ( ApprovedFieldDefinition $def ): string => strtolower( $def->didar_key() ),
			$fixed
		);
		$this->assertCount( 11, array_unique( $didar_keys ) );

		// Reject duplicate didar_key in post-Release-1 extra registration.
		try {
			new ApprovedFixedFieldRegistry(
				[
					ApprovedFieldDefinition::for_optional_extra( 'custom_note', 'Field_8783_0_23', 'یادداشت' ),
				]
			);
			$this->fail( 'Expected DidarFieldMapException on duplicate didar_key.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'unique', strtolower( $exception->getMessage() ) );
		}

		// Reject extra colliding with reserved or fixed local key.
		try {
			new ApprovedFixedFieldRegistry(
				[
					ApprovedFieldDefinition::for_optional_extra( 'first_name', 'Field_8783_0_99', 'نام تکراری' ),
				]
			);
			$this->fail( 'Expected DidarFieldMapException on reserved local_key collision.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'collides', strtolower( $exception->getMessage() ) );
		}

		// Reject required or non-TextBox post-Release-1 extra definition.
		$this->expectException( DidarFieldMapException::class );
		new ApprovedFieldDefinition(
			'custom_choice',
			'Field_8783_4_99',
			'انتخاب',
			ApprovedFieldDefinition::TYPE_DROPDOWN,
			false,
			false,
			[ 'الف' ]
		);
	}

	/**
	 * Verifies idempotent transactional seeding, didar_key uniqueness enforcement, type validation, and 403 capability guards.
	 */
	public function test_seeding_uniqueness_type_validation_and_capability_guards(): void {
		$conn          = $this->create_field_map_db_fake();
		$config        = new NonSecretConfig( null, null, 'wp_' );
		$repo          = new DidarFieldMapRepository( $conn, $config );
		$tx            = new TransactionRunner( $conn );
		$admin_service = new DidarFieldMapService( $repo, $tx, $this->create_admin_guard( true ) );
		$guest_service = new DidarFieldMapService( $repo, $tx, $this->create_admin_guard( false ) );

		// Guest cannot call admin seed or review.
		foreach ( [
			static fn () => $guest_service->review_for_admin(),
			static fn () => $guest_service->admin_seed_and_review(),
		] as $call ) {
			try {
				$call();
				$this->fail( 'Expected DidarFieldMapException (403) for non-admin.' );
			} catch ( DidarFieldMapException $exception ) {
				$this->assertSame( 403, $exception->getCode() );
			}
		}

		// Seed approved mappings transactionally and idempotently.
		$seeded = $admin_service->seed_approved_mappings();
		$this->assertTrue( $conn->upserted_inside_transaction );
		$this->assertCount( 11, $seeded );
		$this->assertCount( 11, $repo->list_all() );

		// Re-running seed keeps exactly 11 rows.
		$admin_service->seed_approved_mappings();
		$this->assertCount( 11, $repo->list_all() );

		// Assigning the same didar_key to another local_key fails via pre-check.
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		try {
			$repo->upsert_map( 'extra_conflict', 'Field_8783_0_23', ApprovedFieldDefinition::TYPE_TEXTBOX, false, $now );
			$this->fail( 'Expected DidarFieldMapException on duplicate didar_key upsert.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'already assigned', strtolower( $exception->getMessage() ) );
		}

		// SQL 1062 duplicate key error from race translates cleanly to DidarFieldMapException.
		$conn->force_next_1062 = true;
		try {
			$repo->upsert_map( 'extra_race', 'Field_8783_0_77', ApprovedFieldDefinition::TYPE_TEXTBOX, false, $now );
			$this->fail( 'Expected DidarFieldMapException on simulated SQL 1062.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'unique', strtolower( $exception->getMessage() ) );
		}

		// Unsupported expected_type is rejected on write.
		$this->expectException( DidarFieldMapException::class );
		$repo->upsert_map( 'extra_bad_type', 'Field_8783_0_88', 'DatePicker', false, $now );
	}

	/**
	 * Verifies the full ready/not-ready matrix without making any Didar HTTP calls, plus mapping-ID redaction.
	 */
	public function test_readiness_matrix_and_public_mapping_id_redaction(): void {
		$conn            = $this->create_field_map_db_fake();
		$config          = new NonSecretConfig( null, null, 'wp_' );
		$tx              = new TransactionRunner( $conn );
		$settings_repo   = new DidarSettingsRepository( $conn, $config );
		$cipher          = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$settings_svc    = new DidarSettingsService( $settings_repo, $cipher, $tx, $this->create_admin_guard( true ) );
		$map_repo        = new DidarFieldMapRepository( $conn, $config );
		$map_service     = new DidarFieldMapService( $map_repo, $tx, $this->create_admin_guard( true ) );
		$evaluator_admin = new IntegrationReadinessEvaluator( $settings_svc, $map_repo, $this->create_admin_guard( true ) );
		$evaluator_guest = new IntegrationReadinessEvaluator( $settings_svc, $map_repo, $this->create_admin_guard( false ) );

		// 1. Fresh install: settings missing + maps missing -> NOT ready.
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$public_initial = $evaluator_guest->evaluate_public();
		$this->assertSame( PublicIntegrationReadiness::STATUS_BOOKING_UNAVAILABLE, $public_initial->status() );
		$this->assertCount( 11, $evaluator_admin->evaluate_for_admin()->missing_required_keys() );

		// Guest cannot call admin diagnostics.
		try {
			$evaluator_guest->evaluate_for_admin();
			$this->fail( 'Expected DidarFieldMapException (403) for non-admin.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}

		// 2. Seed all 11 fixed maps, while Didar settings remain disabled -> NOT ready.
		$map_service->seed_approved_mappings();
		$admin_no_settings = $evaluator_admin->evaluate_for_admin();
		$this->assertFalse( $admin_no_settings->is_booking_enabled() );
		$this->assertFalse( $admin_no_settings->settings_ready() );
		$this->assertTrue( $admin_no_settings->fixed_maps_ready() );

		// 3. Configure and enable complete Didar settings (zero HTTP calls) -> READY.
		$settings_svc->save_settings(
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'secret-api-key-never-rendered',
				'owner_id'    => 'owner-uuid-1',
				'pipeline_id' => 'pipeline-uuid-1',
				'stage_id'    => 'stage-uuid-1',
			]
		);

		$this->assertTrue( $evaluator_guest->is_booking_enabled() );
		$public_ready = $evaluator_guest->evaluate_public();
		$this->assertSame(
			[
				'is_booking_enabled' => true,
				'status'             => 'ready',
			],
			$public_ready->to_array()
		);
		$ready_records = $evaluator_guest->resolve_ready_fixed_maps_for_server();
		$this->assertCount( 11, $ready_records );
		$this->assertSame( 'Field_8783_4_27', $ready_records['gender']->didar_key() );

		// Verify mapping IDs and API keys never appear in public or admin serialized outputs.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test without WordPress bootstrap.
		$public_json = (string) json_encode( $public_ready->to_array() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test without WordPress bootstrap.
		$admin_json = (string) json_encode( $evaluator_admin->evaluate_for_admin()->to_array() );
		$this->assertStringNotContainsString( 'Field_8783_', $public_json );
		$this->assertStringNotContainsString( 'Field_8783_', $admin_json );
		$this->assertStringNotContainsString( 'secret-api-key', $public_json );
		$this->assertStringNotContainsString( 'secret-api-key', $admin_json );

		// 4. Missing one required map -> NOT ready.
		$map_repo->delete_by_local_key( 'appointment_time' );
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$this->assertSame( [ 'appointment_time' ], $evaluator_admin->evaluate_for_admin()->missing_required_keys() );
		try {
			$evaluator_guest->resolve_ready_fixed_maps_for_server();
			$this->fail( 'Expected DidarFieldMapException when required map is missing.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'missing or incompatible', strtolower( $exception->getMessage() ) );
		}

		// Re-seed back to full ready state.
		$map_service->seed_approved_mappings();
		$this->assertTrue( $evaluator_guest->is_booking_enabled() );

		// 5. Incompatible control type on gender (TextBox instead of DropDown) -> NOT ready.
		$conn->maps['gender']['expected_type'] = ApprovedFieldDefinition::TYPE_TEXTBOX;
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$admin_bad_type = $evaluator_admin->evaluate_for_admin();
		$this->assertSame( [ 'gender' ], $admin_bad_type->incompatible_required_keys() );
		$this->assertSame(
			AdminFieldMapReviewItem::STATUS_INCOMPATIBLE_TYPE,
			$this->find_review_by_key( $admin_bad_type->field_reviews(), 'gender' )->status()
		);
		$conn->maps['gender']['expected_type'] = ApprovedFieldDefinition::TYPE_DROPDOWN;

		// 6. Required map toggled to optional (is_required = 0) -> NOT ready.
		$conn->maps['age']['is_required'] = 0;
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$this->assertSame(
			AdminFieldMapReviewItem::STATUS_INCOMPATIBLE_REQUIRED_FLAG,
			$this->find_review_by_key( $evaluator_admin->evaluate_for_admin()->field_reviews(), 'age' )->status()
		);
		$conn->maps['age']['is_required'] = 1;

		// 7. Unapproved didar_key in DB -> NOT ready.
		$conn->maps['mobile']['didar_key'] = 'Field_9999_0_1';
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$this->assertSame(
			AdminFieldMapReviewItem::STATUS_UNAPPROVED_DIDAR_KEY,
			$this->find_review_by_key( $evaluator_admin->evaluate_for_admin()->field_reviews(), 'mobile' )->status()
		);
		$conn->maps['mobile']['didar_key'] = 'Field_8783_0_25';

		// 8. Duplicate didar_key across two DB rows -> NOT ready.
		$conn->maps['orphan_row'] = [
			'local_key'     => 'orphan_row',
			'didar_key'     => 'field_8783_0_23',
			'expected_type' => 'TextBox',
			'is_required'   => 0,
			'verified_at'   => '2026-12-06 00:00:00.000000',
			'created_at'    => '2026-12-06 00:00:00.000000',
			'updated_at'    => '2026-12-06 00:00:00.000000',
		];
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
		$this->assertSame(
			AdminFieldMapReviewItem::STATUS_DUPLICATE_DIDAR_KEY,
			$this->find_review_by_key( $evaluator_admin->evaluate_for_admin()->field_reviews(), 'first_name' )->status()
		);
		unset( $conn->maps['orphan_row'] );

		// 9. Corrupt / undecryptable API key ciphertext -> NOT ready.
		$conn->settings_row['api_key_ciphertext'] = 'corrupted-bytes';
		$this->assertFalse( $evaluator_guest->is_booking_enabled() );
	}

	/**
	 * Verifies Release 1 publishes zero service extras absent a future approved compatible TextBox map.
	 */
	public function test_release_1_publishes_no_service_extras_absent_future_approved_compatible_map(): void {
		$conn         = $this->create_field_map_db_fake();
		$config       = new NonSecretConfig( null, null, 'wp_' );
		$tx           = new TransactionRunner( $conn );
		$map_repo     = new DidarFieldMapRepository( $conn, $config );
		$service_repo = new ServiceRepository( $conn, $config );
		$guard        = $this->create_admin_guard( true );
		$map_service  = new DidarFieldMapService( $map_repo, $tx, $guard );
		$map_service->seed_approved_mappings();

		$checker_r1     = new DidarExtraFieldMappingChecker( $map_repo );
		$catalog_r1     = new ServiceDomainService( $service_repo, $tx, $guard, $checker_r1 );
		$unapproved_now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		// Even if an unapproved row is inserted into mc_didar_field_map, Release 1 still rejects public extras.
		$map_repo->upsert_map( 'referral_code', 'Field_8783_0_99', ApprovedFieldDefinition::TYPE_TEXTBOX, false, $unapproved_now );
		$this->assertFalse( $checker_r1->is_extra_key_mapped_and_compatible( 'referral_code' ) );

		try {
			$catalog_r1->create(
				[
					'fa' => 'دندانپزشکی',
					'ar' => 'طب الأسنان',
					'en' => 'Dental',
				],
				true,
				'any',
				null,
				null,
				[
					[
						'key'       => 'referral_code',
						'type'      => 'text',
						'labels'    => [
							'fa' => 'کد معرف',
							'ar' => 'رمز الإحالة',
							'en' => 'Referral code',
						],
						'required'  => false,
						'is_public' => true,
					],
				]
			);
			$this->fail( 'Expected CatalogValidationException because Release 1 has no approved extra mappings.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'unmapped', strtolower( $exception->getMessage() ) );
		}

		// With an explicitly approved future optional TextBox extra + matching DB map, publication succeeds.
		$future_registry = new ApprovedFixedFieldRegistry(
			[
				ApprovedFieldDefinition::for_optional_extra( 'referral_code', 'Field_8783_0_99', 'کد معرف' ),
			]
		);
		$checker_future  = new DidarExtraFieldMappingChecker( $map_repo, $future_registry );
		$catalog_future  = new ServiceDomainService( $service_repo, $tx, $guard, $checker_future );
		$this->assertTrue( $checker_future->is_extra_key_mapped_and_compatible( 'referral_code' ) );

		$created   = $catalog_future->create(
			[
				'fa' => 'پوست',
				'ar' => 'الجلدية',
				'en' => 'Dermatology',
			],
			true,
			'any',
			null,
			null,
			[
				[
					'key'       => 'referral_code',
					'type'      => 'text',
					'labels'    => [
						'fa' => 'کد معرف',
						'ar' => 'رمز الإحالة',
						'en' => 'Referral code',
					],
					'required'  => false,
					'is_public' => true,
				],
			]
		);
		$published = $catalog_future->published_extras_for_service( $created );
		$this->assertCount( 1, $published );
		$this->assertSame( 'referral_code', $published[0]->key() );

		// Incompatible future extra DB type (DropDown instead of TextBox) hides it from public output cleanly.
		$conn->maps['referral_code']['expected_type'] = ApprovedFieldDefinition::TYPE_DROPDOWN;
		$this->assertFalse( $checker_future->is_extra_key_mapped_and_compatible( 'referral_code' ) );
		$this->assertSame( [], $catalog_future->published_extras_for_service( $created ) );
	}

	/**
	 * Finds one review item by local_key.
	 *
	 * @param AdminFieldMapReviewItem[] $items     Review list.
	 * @param string                    $local_key Local key.
	 * @return AdminFieldMapReviewItem
	 */
	private function find_review_by_key( array $items, string $local_key ): AdminFieldMapReviewItem {
		foreach ( $items as $item ) {
			if ( $item->local_key() === $local_key ) {
				return $item;
			}
		}

		$this->fail( 'Missing review item.' );
	}

	/**
	 * Creates CapabilityGuard stub.
	 *
	 * @param bool $is_admin Whether actor has manage_options.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool $is_admin ): CapabilityGuard {
		return new CapabilityGuard(
			static fn ( string $capability ): bool => $is_admin && 'manage_options' === $capability,
			static fn (): bool => $is_admin
		);
	}

	/**
	 * Builds an in-memory queryable fake supporting mc_didar_field_map, mc_didar_settings, and mc_services.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_field_map_db_fake(): QueryableDatabaseConnectionInterface {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored mc_didar_field_map rows keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $maps = [];

			/**
			 * Stored singleton mc_didar_settings row or null.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $settings_row = null;

			/**
			 * Stored mc_services rows keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Forces the next map upsert to throw SQL 1062 duplicate error.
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
			 * Tracks whether the last map upsert happened inside a transaction.
			 *
			 * @var bool
			 */
			public bool $upserted_inside_transaction = false;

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
			 * Executes raw SQL control statements.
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
			 * Executes scalar queries.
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
			 * Executes parameterized write statements.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulating SQL 1062 duplicate key.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_field_map`' ) ) {
					if ( $this->force_next_1062 ) {
						$this->force_next_1062 = false;
						throw new DatabaseQueryException( 'Duplicate entry for key didar_key', 1062, '23000' );
					}

					$local_key = (string) $params[0];
					$didar_key = (string) $params[1];
					foreach ( $this->maps as $existing_local => $row ) {
						if ( $existing_local !== $local_key && strtolower( (string) $row['didar_key'] ) === strtolower( $didar_key ) ) {
							throw new DatabaseQueryException( 'Duplicate entry for key didar_key', 1062, '23000' );
						}
					}

					$now                               = $this->next_timestamp();
					$created_at                        = $this->maps[ $local_key ]['created_at'] ?? $now;
					$this->upserted_inside_transaction = $this->in_transaction;
					$this->maps[ $local_key ]          = [
						'local_key'     => $local_key,
						'didar_key'     => $didar_key,
						'expected_type' => (string) $params[2],
						'is_required'   => (int) $params[3],
						'verified_at'   => (string) $params[4],
						'created_at'    => $created_at,
						'updated_at'    => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					$local_key = (string) $params[0];
					if ( ! isset( $this->maps[ $local_key ] ) ) {
						return 0;
					}

					unset( $this->maps[ $local_key ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_settings`' ) ) {
					$now                = $this->next_timestamp();
					$created_at         = null !== $this->settings_row ? $this->settings_row['created_at'] : $now;
					$this->settings_row = [
						'settings_id'        => (int) $params[0],
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => $created_at,
						'updated_at'         => $now,
					];

					return 1;
				}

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

				return 0;
			}

			/**
			 * Executes parameterized SELECT statements.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					$local_key = (string) $params[0];

					return isset( $this->maps[ $local_key ] ) ? [ $this->maps[ $local_key ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` WHERE `didar_key` = ?' ) ) {
					$target = strtolower( (string) $params[0] );
					foreach ( $this->maps as $row ) {
						if ( strtolower( (string) $row['didar_key'] ) === $target ) {
							return [ $row ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` ORDER BY `local_key` ASC' ) ) {
					$rows = array_values( $this->maps );
					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['local_key'], (string) $right['local_key'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null === $this->settings_row ? [] : [ $this->settings_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					$id = $params[0];

					return isset( $this->services[ $id ] ) ? [ $this->services[ $id ] ] : [];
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

				return sprintf( '2026-12-06 10:00:00.%06d', $micro );
			}
		};
	}
}
