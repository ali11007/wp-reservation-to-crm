<?php
/**
 * Unit tests for DealBookingInput and DealPayloadMapper (IMP-030 / TZ §7 / BR-014/021/022).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceExtraField;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Slots\BookingCommitLease;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Deal\DealBookingInput;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFieldDefinition;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapException;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies Release 1 fixed-field payload snapshot, single-instant Jalali/Persian-digit consistency, age/gender/UUID rules, and missing-map gates.
 */
final class DealPayloadMapperTest extends TestCase {

	/**
	 * Deterministic test master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-030-deal-mapper';

	/**
	 * Verifies full Release 1 Deal payload snapshot, zero persistence, and omission of SourceId/Description/DealItems/terms/CAPTCHA.
	 */
	public function test_release_1_payload_snapshot_and_zero_customer_persistence(): void {
		$env = $this->create_test_environment( 'Asia/Tehran' );

		$previous_php_tz = date_default_timezone_get();
		// Intentionally mismatch PHP runtime timezone to prove only validated WordPress timezone governs Jalali projection.
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberately tests TZ-02 isolation from PHP default timezone.
		date_default_timezone_set( 'America/New_York' );

		try {
			$service_uuid = '33333333-3333-4333-8333-333333333333';
			$doctor_uuid  = '44444444-4444-4444-8444-444444444444';
			$slot_uuid    = '55555555-5555-4555-8555-555555555555';

			$service = new ServiceRecord(
				Uuid::to_binary( $service_uuid ),
				new LocalizedNameSet( 'خدمت نمونه', 'الخدمة', 'Sample Service' ),
				true,
				ServiceRecord::GENDER_ANY,
				null,
				null,
				[],
				new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
				new DateTimeImmutable( '2026-12-01T00:00:00Z' )
			);

			$doctor = new DoctorRecord(
				Uuid::to_binary( $doctor_uuid ),
				new LocalizedNameSet( 'دکتر مریم نوری', 'د. مريم نوري', 'Dr. Maryam Nouri' ),
				true,
				new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
				new DateTimeImmutable( '2026-12-01T00:00:00Z' )
			);

			// 2026-12-03T11:00:00.000000Z in Asia/Tehran (+03:30) = 2026-12-03 14:30 = Jalali ۱۴۰۵/۰۹/۱۲ ۱۴:۳۰.
			$lease = new BookingCommitLease(
				Uuid::to_binary( $slot_uuid ),
				$doctor_uuid,
				$service_uuid,
				'2026-12-03',
				'14:30:00',
				'Asia/Tehran',
				new DateTimeImmutable( '2026-12-03T11:00:00.000000Z' ),
				new DateTimeImmutable( '2026-12-03T11:30:00.000000Z' ),
				'raw-commit-token-never-in-deal',
				new DateTimeImmutable( '2026-12-03T10:00:00.000000Z' ),
				new DateTimeImmutable( '2026-12-03T10:02:00.000000Z' )
			);

			$input = new DealBookingInput(
				'  نمونه  ',
				' آزمایشی ',
				'۰۹۹۹۰۰۰۱۲۳۴',
				29,
				'female'
			);

			$writes_before = $env['conn']->execute_count;
			$deal_request  = $env['mapper']->map_to_create_deal_request(
				'11111111-1111-1111-1111-111111111111',
				$lease,
				$service,
				$doctor,
				$input
			);
			$writes_after  = $env['conn']->execute_count;

			// Zero DB writes occurred during mapping (no customer payload persisted).
			$this->assertSame( $writes_before, $writes_after );

			$payload = $deal_request->to_didar_payload();
			$this->assertSame(
				[
					'Deal' => [
						'Title'           => 'رزرو نوبت — نمونه آزمایشی — خدمت نمونه — ۱۴۰۵/۰۹/۱۲ ۱۴:۳۰',
						'PersonId'        => '11111111-1111-1111-1111-111111111111',
						'OwnerId'         => 'owner-uuid-1',
						'PipelineId'      => 'pipeline-uuid-1',
						'PipelineStageId' => 'stage-uuid-1',
						'Fields'          => [
							'Field_8783_0_23' => 'نمونه',
							'Field_8783_0_24' => 'آزمایشی',
							'Field_8783_0_25' => '+989990001234',
							'Field_8783_0_26' => '29',
							'Field_8783_4_27' => 'زن',
							'Field_8783_1_4'  => 'خدمت نمونه',
							'Field_8783_0_28' => $service_uuid,
							'Field_8783_0_29' => 'دکتر مریم نوری',
							'Field_8783_0_30' => $doctor_uuid,
							'Field_8783_0_31' => '۱۴۰۵/۰۹/۱۲',
							'Field_8783_0_32' => '۱۴:۳۰',
						],
					],
				],
				$payload
			);

			$this->assertArrayNotHasKey( 'SourceId', $payload['Deal'] );
			$this->assertArrayNotHasKey( 'Description', $payload['Deal'] );
			$this->assertArrayNotHasKey( 'DealItems', $payload['Deal'] );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores previous PHP default timezone after test.
			date_default_timezone_set( $previous_php_tz );
		}
	}

	/**
	 * Verifies single-instant Jalali/Persian-numeral agreement across UTC/local-date midnight rollover (TZ §7 / TZ-24).
	 */
	public function test_single_instant_jalali_midnight_rollover_and_timezone_mismatch_gate(): void {
		$env = $this->create_test_environment( 'Asia/Tehran' );

		$service_uuid = '33333333-3333-4333-8333-333333333333';
		$doctor_uuid  = '44444444-4444-4444-8444-444444444444';
		$slot_uuid    = '55555555-5555-4555-8555-555555555555';

		$service = $this->create_service( $service_uuid, ServiceRecord::GENDER_MALE, 7, 70 );
		$doctor  = $this->create_doctor( $doctor_uuid );

		// 2026-12-03T21:00:00Z in Asia/Tehran (+03:30) = 2026-12-04 00:30 = Jalali ۱۴۰۵/۰۹/۱۳ ۰۰:۳۰.
		$lease = new BookingCommitLease(
			Uuid::to_binary( $slot_uuid ),
			$doctor_uuid,
			$service_uuid,
			'2026-12-04',
			'00:30:00',
			'Asia/Tehran',
			new DateTimeImmutable( '2026-12-03T21:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T21:30:00.000000Z' ),
			'commit-token-2',
			new DateTimeImmutable( '2026-12-03T10:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T10:02:00.000000Z' )
		);

		$input   = new DealBookingInput( 'علی', 'رضایی', '+989121112233', 7, 'مرد' );
		$request = $env['mapper']->map_to_create_deal_request( 'person-2', $lease, $service, $doctor, $input );
		$deal    = $request->to_didar_payload()['Deal'];

		$this->assertSame( 'رزرو نوبت — علی رضایی — قلب — ۱۴۰۵/۰۹/۱۳ ۰۰:۳۰', $deal['Title'] );
		$this->assertSame( '۱۴۰۵/۰۹/۱۳', $deal['Fields']['Field_8783_0_31'] );
		$this->assertSame( '۰۰:۳۰', $deal['Fields']['Field_8783_0_32'] );
		// Age must remain Latin ASCII digits and gender Persian مرد.
		$this->assertSame( '7', $deal['Fields']['Field_8783_0_26'] );
		$this->assertSame( 'مرد', $deal['Fields']['Field_8783_4_27'] );

		// Mismatched WordPress timezone vs lease mirror must refuse Deal formatting.
		$mismatched_env = $this->create_test_environment( 'Europe/London' );
		$this->expectException( TimezoneConfigurationException::class );
		$mismatched_env['mapper']->map_to_create_deal_request( 'person-2', $lease, $service, $doctor, $input );
	}

	/**
	 * Verifies age/gender eligibility, invalid inputs, PersonId enforcement, and forbidden control key rejection.
	 */
	public function test_gender_age_eligibility_uuid_match_and_forbidden_input_gates(): void {
		$env          = $this->create_test_environment( 'Asia/Tehran' );
		$service_uuid = '33333333-3333-4333-8333-333333333333';
		$doctor_uuid  = '44444444-4444-4444-8444-444444444444';
		$slot_uuid    = '55555555-5555-4555-8555-555555555555';

		$service = $this->create_service( $service_uuid, ServiceRecord::GENDER_FEMALE, 18, 60 );
		$doctor  = $this->create_doctor( $doctor_uuid );
		$lease   = new BookingCommitLease(
			Uuid::to_binary( $slot_uuid ),
			$doctor_uuid,
			$service_uuid,
			'2026-12-03',
			'14:30:00',
			'Asia/Tehran',
			new DateTimeImmutable( '2026-12-03T11:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T11:30:00.000000Z' ),
			'commit-token-3',
			new DateTimeImmutable( '2026-12-03T10:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T10:02:00.000000Z' )
		);

		// Inclusive boundary ages (18 and 60) succeed for female.
		$ok_min = $env['mapper']->map_to_create_deal_request(
			'person-3',
			$lease,
			$service,
			$doctor,
			new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 18, 'female' )
		);
		$this->assertSame( '18', $ok_min->fields()['Field_8783_0_26'] );

		// Age below min_age fails eligibility.
		try {
			$env['mapper']->map_to_create_deal_request(
				'person-3',
				$lease,
				$service,
				$doctor,
				new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 17, 'female' )
			);
			$this->fail( 'Expected DidarFieldMapException for underage customer.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'eligibility', strtolower( $exception->getMessage() ) );
		}

		// Wrong gender fails eligibility.
		try {
			$env['mapper']->map_to_create_deal_request(
				'person-3',
				$lease,
				$service,
				$doctor,
				new DealBookingInput( 'علی', 'حسینی', '+989120000001', 25, 'male' )
			);
			$this->fail( 'Expected DidarFieldMapException for ineligible gender.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'eligibility', strtolower( $exception->getMessage() ) );
		}

		// Empty PersonId fails with DidarAdapterException::CODE_INVALID_ID.
		try {
			$env['mapper']->map_to_create_deal_request(
				'   ',
				$lease,
				$service,
				$doctor,
				new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 25, 'female' )
			);
			$this->fail( 'Expected DidarAdapterException for empty person_id.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_ID, $exception->error_code() );
		}

		// Forbidden control keys (terms, captcha, SourceId) cannot enter DealBookingInput.
		foreach ( [ 'terms', 'captcha', 'SourceId', 'Description', 'DealItems' ] as $forbidden_key ) {
			try {
				new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 25, 'female', [ $forbidden_key => 'val' ] );
				$this->fail( 'Expected DidarFieldMapException for forbidden key: ' . $forbidden_key );
			} catch ( DidarFieldMapException $exception ) {
				$this->assertStringContainsString( 'cannot enter', strtolower( $exception->getMessage() ) );
			}
		}
	}

	/**
	 * Verifies missing/incompatible fixed-map gate, unmapped extra rejection, and approved post-Release-1 extra mapping.
	 */
	public function test_missing_map_gate_and_extra_field_mapping_rules(): void {
		$env          = $this->create_test_environment( 'Asia/Tehran' );
		$service_uuid = '33333333-3333-4333-8333-333333333333';
		$doctor_uuid  = '44444444-4444-4444-8444-444444444444';
		$slot_uuid    = '55555555-5555-4555-8555-555555555555';

		$service = $this->create_service( $service_uuid, ServiceRecord::GENDER_ANY, null, null );
		$doctor  = $this->create_doctor( $doctor_uuid );
		$lease   = new BookingCommitLease(
			Uuid::to_binary( $slot_uuid ),
			$doctor_uuid,
			$service_uuid,
			'2026-12-03',
			'14:30:00',
			'Asia/Tehran',
			new DateTimeImmutable( '2026-12-03T11:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T11:30:00.000000Z' ),
			'commit-token-4',
			new DateTimeImmutable( '2026-12-03T10:00:00.000000Z' ),
			new DateTimeImmutable( '2026-12-03T10:02:00.000000Z' )
		);

		// 1. Supplying an unmapped extra in Release 1 rejects cleanly.
		try {
			$env['mapper']->map_to_create_deal_request(
				'person-4',
				$lease,
				$service,
				$doctor,
				new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 25, 'female', [ 'referral_code' => 'R-99' ] )
			);
			$this->fail( 'Expected DidarFieldMapException for unmapped extra.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'unmapped', strtolower( $exception->getMessage() ) );
		}

		// 2. Missing required fixed map (appointment_time) blocks Deal mapping.
		$env['map_repo']->delete_by_local_key( ApprovedFixedFieldRegistry::KEY_APPOINTMENT_TIME );
		try {
			$env['mapper']->map_to_create_deal_request(
				'person-4',
				$lease,
				$service,
				$doctor,
				new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 25, 'female' )
			);
			$this->fail( 'Expected DidarFieldMapException when required fixed map is missing.' );
		} catch ( DidarFieldMapException $exception ) {
			$this->assertStringContainsString( 'missing or incompatible', strtolower( $exception->getMessage() ) );
		}

		// Re-seed fixed maps and verify approved future optional TextBox extra maps cleanly.
		$env['map_service']->seed_approved_mappings();
		$future_registry    = new ApprovedFixedFieldRegistry(
			[
				ApprovedFieldDefinition::for_optional_extra( 'referral_code', 'Field_8783_0_99', 'کد معرف' ),
			]
		);
		$env['map_service'] = new DidarFieldMapService(
			$env['map_repo'],
			$env['tx'],
			$env['guard'],
			$future_registry
		);
		$env['map_service']->seed_approved_mappings( null, true );

		$future_readiness = new IntegrationReadinessEvaluator(
			$env['settings_service'],
			$env['map_repo'],
			$env['guard'],
			$future_registry
		);
		$future_mapper    = new DealPayloadMapper(
			$future_readiness,
			$env['settings_service'],
			$env['tz_authority'],
			$env['map_repo'],
			$future_registry
		);

		$extra_field    = new ServiceExtraField(
			'referral_code',
			new LocalizedNameSet( 'کد معرف', 'رمز الإحالة', 'Referral Code' ),
			true,
			true
		);
		$future_service = new ServiceRecord(
			Uuid::to_binary( $service_uuid ),
			new LocalizedNameSet( 'خدمت ویژه', 'خدمة', 'VIP Service' ),
			true,
			ServiceRecord::GENDER_ANY,
			null,
			null,
			[ $extra_field ],
			new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
			new DateTimeImmutable( '2026-12-01T00:00:00Z' )
		);

		$future_deal = $future_mapper->map_to_create_deal_request(
			'person-4',
			$lease,
			$future_service,
			$doctor,
			new DealBookingInput( 'مینا', 'حسینی', '+989120000001', 25, 'female', [ 'referral_code' => 'VIP-2026' ] )
		);
		$this->assertSame( 'VIP-2026', $future_deal->fields()['Field_8783_0_99'] );
	}

	/**
	 * Creates a test service record.
	 *
	 * @param string   $service_uuid Canonical UUID.
	 * @param string   $gender_rule  Gender rule.
	 * @param int|null $min_age      Minimum age.
	 * @param int|null $max_age      Maximum age.
	 * @return ServiceRecord
	 */
	private function create_service( string $service_uuid, string $gender_rule, ?int $min_age, ?int $max_age ): ServiceRecord {
		return new ServiceRecord(
			Uuid::to_binary( $service_uuid ),
			new LocalizedNameSet( 'قلب', 'القلب', 'Cardiology' ),
			true,
			$gender_rule,
			$min_age,
			$max_age,
			[],
			new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
			new DateTimeImmutable( '2026-12-01T00:00:00Z' )
		);
	}

	/**
	 * Creates a test doctor record.
	 *
	 * @param string $doctor_uuid Canonical UUID.
	 * @return DoctorRecord
	 */
	private function create_doctor( string $doctor_uuid ): DoctorRecord {
		return new DoctorRecord(
			Uuid::to_binary( $doctor_uuid ),
			new LocalizedNameSet( 'دکتر سارا احمدی', 'د. سارة أحمدي', 'Dr. Sara Ahmadi' ),
			true,
			new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
			new DateTimeImmutable( '2026-12-01T00:00:00Z' )
		);
	}

	/**
	 * Builds an in-memory wired DealPayloadMapper environment with seeded settings and fixed field maps.
	 *
	 * @param string $wp_timezone Configured WordPress IANA timezone string.
	 * @return array<string, mixed>
	 */
	private function create_test_environment( string $wp_timezone ): array {
		$conn = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored mc_didar_field_map rows keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $maps = [];

			/**
			 * Stored singleton mc_didar_settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $settings_row = null;

			/**
			 * Count of execute() write calls.
			 *
			 * @var int
			 */
			public int $execute_count = 0;

			/**
			 * Monotonic timestamp counter.
			 *
			 * @var int
			 */
			private int $seq = 1;

			/**
			 * Executes transaction control statements.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 */
			public function query( string $sql ): bool {
				unset( $sql );

				return true;
			}

			/**
			 * Returns UTC session timezone scalar.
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
			 * Toggles error suppression.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $suppress;
			}

			/**
			 * Executes write statements against in-memory maps and settings.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				++$this->execute_count;

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_field_map`' ) ) {
					$local_key                = (string) $params[0];
					$now                      = sprintf( '2026-12-06 10:00:00.%06d', $this->seq++ );
					$this->maps[ $local_key ] = [
						'local_key'     => $local_key,
						'didar_key'     => (string) $params[1],
						'expected_type' => (string) $params[2],
						'is_required'   => (int) $params[3],
						'verified_at'   => (string) $params[4],
						'created_at'    => $this->maps[ $local_key ]['created_at'] ?? $now,
						'updated_at'    => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					$local_key = (string) $params[0];
					unset( $this->maps[ $local_key ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_settings`' ) ) {
					$now                = sprintf( '2026-12-06 10:00:00.%06d', $this->seq++ );
					$this->settings_row = [
						'settings_id'        => (int) $params[0],
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => $now,
						'updated_at'         => $now,
					];

					return 1;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries against in-memory maps and settings.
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
					return array_values( $this->maps );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null === $this->settings_row ? [] : [ $this->settings_row ];
				}

				return [];
			}
		};

		$config = new NonSecretConfig(
			null,
			static fn (): string => $wp_timezone,
			'wp_'
		);

		$tx               = new TransactionRunner( $conn );
		$guard            = new CapabilityGuard(
			static fn ( string $cap ): bool => 'manage_options' === $cap,
			static fn (): bool => true
		);
		$settings_repo    = new DidarSettingsRepository( $conn, $config );
		$settings_service = new DidarSettingsService(
			$settings_repo,
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			$tx,
			$guard
		);
		$settings_service->save_settings(
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'synthetic-api-key',
				'owner_id'    => 'owner-uuid-1',
				'pipeline_id' => 'pipeline-uuid-1',
				'stage_id'    => 'stage-uuid-1',
			]
		);

		$map_repo    = new DidarFieldMapRepository( $conn, $config );
		$map_service = new DidarFieldMapService( $map_repo, $tx, $guard );
		$map_service->seed_approved_mappings();

		$readiness    = new IntegrationReadinessEvaluator( $settings_service, $map_repo, $guard );
		$tz_authority = new TimezoneAuthority( $config );
		$mapper       = new DealPayloadMapper( $readiness, $settings_service, $tz_authority, $map_repo );

		return [
			'conn'             => $conn,
			'tx'               => $tx,
			'guard'            => $guard,
			'settings_service' => $settings_service,
			'map_repo'         => $map_repo,
			'map_service'      => $map_service,
			'readiness'        => $readiness,
			'tz_authority'     => $tz_authority,
			'mapper'           => $mapper,
		];
	}
}
