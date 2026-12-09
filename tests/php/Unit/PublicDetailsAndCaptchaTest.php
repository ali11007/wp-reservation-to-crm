<?php
/**
 * Unit tests for ArithmeticCaptchaService, PublicBookingDetailsValidator, and DTO contracts (IMP-036).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceExtraField;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsRequest;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Booking\Validation\PublicBookingValidationException;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Captcha\CaptchaChallenge;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFieldDefinition;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies boundary, mobile, age, gender, mapped-extras, terms, localized CAPTCHA, replay, and DTO contracts.
 */
final class PublicDetailsAndCaptchaTest extends TestCase {

	/**
	 * Deterministic HMAC secret for CAPTCHA binding tests.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-036-captcha-suite';

	/**
	 * Verifies localized arithmetic CAPTCHA prompts (fa/ar/en), Persian/Arabic answer normalization, single-use replay denial, and expiry.
	 */
	public function test_localized_arithmetic_captcha_lifecycle_normalization_replay_and_expiry(): void {
		$now   = 1765000000;
		$clock = static function () use ( &$now ): int {
			return $now;
		};

		$store   = new InMemoryChallengeStore( $clock );
		$binding = new SingleUseCaptchaBinding( $store, self::TEST_HMAC_SECRET, $clock );
		$captcha = new ArithmeticCaptchaService(
			$binding,
			static fn (): array => [
				'left'  => 12,
				'op'    => '+',
				'right' => 5,
			],
			$clock
		);

		$context_a = new FormContext( Crypto::random_bytes( 32 ), false );
		$context_b = new FormContext( Crypto::random_bytes( 32 ), false );

		// 1. Persian prompt uses Persian digits and RTL; verifies with Persian answer digits once and blocks replay.
		$fa_challenge = $captcha->create_challenge( $context_a, 'fa', 300 );
		$this->assertInstanceOf( CaptchaChallenge::class, $fa_challenge );
		$this->assertSame( '۱۲ + ۵ = ؟', $fa_challenge->prompt() );
		$this->assertSame( 'rtl', $fa_challenge->direction() );
		$fa_array = $fa_challenge->to_array();
		$this->assertArrayNotHasKey( 'answer', $fa_array );
		$this->assertStringEndsWith( 'Z', $fa_array['expires_at'] );

		$this->assertTrue( $captcha->verify_and_consume_values( $context_a, $fa_challenge->challenge_id(), '۱۷' ) );

		// Replaying the same challenge ID fails even with the correct answer.
		$replay = $captcha->verify_and_consume_values( $context_a, $fa_challenge->challenge_id(), '17' );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $replay );
		$this->assertSame( 'captcha_invalid', $replay->code() );
		$this->assertSame( 400, $replay->status() );

		// 2. Arabic prompt uses Arabic-Indic digits and RTL; verifies with Arabic-Indic answer digits.
		$ar_challenge = $captcha->create_challenge( $context_a, 'ar', 300 );
		$this->assertSame( '١٢ + ٥ = ؟', $ar_challenge->prompt() );
		$this->assertSame( 'rtl', $ar_challenge->direction() );
		$this->assertTrue( $captcha->verify_and_consume_values( $context_a, $ar_challenge->challenge_id(), '١٧' ) );

		// 3. English prompt uses ASCII digits and LTR; wrong answer burns the single-use challenge.
		$en_challenge = $captcha->create_challenge( $context_a, 'en', 300 );
		$this->assertSame( '12 + 5 = ?', $en_challenge->prompt() );
		$this->assertSame( 'ltr', $en_challenge->direction() );

		$wrong = $captcha->verify_and_consume(
			SecurityRequest::create(
				'POST',
				true,
				[],
				[],
				[
					SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $en_challenge->challenge_id(),
					SingleUseCaptchaBinding::PARAM_ANSWER => '99',
				]
			),
			$context_a
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrong );
		$this->assertSame( 'captcha_invalid', $wrong->code() );

		// Challenge was burned by the wrong guess; correct answer afterwards also fails.
		$after_wrong = $captcha->verify_and_consume_values( $context_a, $en_challenge->challenge_id(), '17' );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $after_wrong );

		// 4. Context isolation: challenge issued for context A cannot be consumed by context B.
		$cross_ctx = $captcha->create_challenge( $context_a, 'en', 300 );
		$denied_b  = $captcha->verify_and_consume_values( $context_b, $cross_ctx->challenge_id(), '17' );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $denied_b );
		// Context A's challenge was untouched by context B's attempt and still works once for A.
		$this->assertTrue( $captcha->verify_and_consume_values( $context_a, $cross_ctx->challenge_id(), '17' ) );

		// 5. Expiration: advancing clock past TTL expires challenge.
		$expiring = $captcha->create_challenge( $context_a, 'en', 60 );
		$now     += 61;
		$expired  = $captcha->verify_and_consume_values( $context_a, $expiring->challenge_id(), '17' );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $expired );

		// 6. Unsupported locale fails fast.
		$this->expectException( InvalidArgumentException::class );
		$captcha->create_challenge( $context_a, 'fr', 300 );
	}

	/**
	 * Verifies full submission validation, camelCase/snake_case DTO contracts, CAPTCHA replay rejection, and terms/CAPTCHA exclusion from DealBookingInput.
	 */
	public function test_full_submission_validation_and_deal_input_isolation(): void {
		$env       = $this->create_validator_environment();
		$context   = new FormContext( Crypto::random_bytes( 32 ), false );
		$service   = $this->create_service( true, ServiceRecord::GENDER_FEMALE, 18, 60, [] );
		$challenge = $env['captcha']->create_challenge( $context, 'fa' );

		$payload = [
			'locale'               => 'fa',
			'firstName'            => '  مریم  ',
			'lastName'             => ' حسینی ',
			'mobile'               => '۰۹۱۲۱۲۳۴۵۶۷',
			'age'                  => '۲۸',
			'gender'               => 'زن',
			'extras'               => [],
			'termsAccepted'        => true,
			'captcha_challenge_id' => $challenge->challenge_id(),
			'captcha_answer'       => '۱۷',
		];

		$validated = $env['validator']->validate_submission( $payload, $service, $context );
		$this->assertInstanceOf( PublicBookingDetailsRequest::class, $validated );
		$this->assertSame( 'fa', $validated->locale() );
		$this->assertSame( 'مریم', $validated->first_name() );
		$this->assertSame( 'حسینی', $validated->last_name() );
		$this->assertSame( '+989121234567', $validated->mobile_e164() );
		$this->assertSame( 28, $validated->age() );
		$this->assertSame( ServiceRecord::GENDER_FEMALE, $validated->gender() );
		$this->assertSame( [], $validated->extras() );
		$this->assertTrue( $validated->terms_accepted() );

		// DealBookingInput must exclude terms, locale, and CAPTCHA completely.
		$deal_input = $validated->to_deal_booking_input();
		$this->assertSame( 'مریم', $deal_input->first_name() );
		$this->assertSame( 'حسینی', $deal_input->last_name() );
		$this->assertSame( '+989121234567', $deal_input->normalized_mobile_e164() );
		$this->assertSame( '28', $deal_input->latin_age_string() );
		$this->assertSame( 'زن', $deal_input->persian_gender_label() );
		$this->assertSame( [], $deal_input->extras() );

		// Replaying the exact same submission must fail with 400 captcha_invalid.
		try {
			$env['validator']->validate_submission( $payload, $service, $context );
			$this->fail( 'Expected PublicBookingValidationException on CAPTCHA replay.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertSame( PublicBookingValidationException::CODE_CAPTCHA_INVALID, $exception->error_code() );
			$this->assertSame( 400, $exception->status_code() );
		}

		// Zero customer persistence in DB fake during validation.
		$this->assertSame( 0, $env['conn']->customer_writes );
	}

	/**
	 * Verifies boundary validation for names, mobile, age, gender, eligibility, inactive service, and terms acceptance.
	 */
	public function test_boundary_validation_for_names_mobile_age_gender_eligibility_and_terms(): void {
		$env     = $this->create_validator_environment();
		$service = $this->create_service( true, ServiceRecord::GENDER_MALE, 18, 65, [] );

		$valid_base = [
			'locale'         => 'en',
			'first_name'     => 'Ali',
			'last_name'      => 'Rezaei',
			'mobile'         => '+989121234567',
			'age'            => 18,
			'gender'         => 'male',
			'extras'         => [],
			'terms_accepted' => true,
		];

		// Inclusive boundary ages (18 and 65) pass.
		$this->assertSame( 18, $env['validator']->validate_details( $valid_base, $service )->age() );
		$max_case        = $valid_base;
		$max_case['age'] = 65;
		$this->assertSame( 65, $env['validator']->validate_details( $max_case, $service )->age() );

		// Inactive service returns 409 slot_unavailable.
		$inactive = $this->create_service( false, ServiceRecord::GENDER_ANY, null, null, [] );
		try {
			$env['validator']->validate_details( $valid_base, $inactive );
			$this->fail( 'Expected PublicBookingValidationException for inactive service.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertSame( PublicBookingValidationException::CODE_SERVICE_UNAVAILABLE, $exception->error_code() );
			$this->assertSame( 409, $exception->status_code() );
		}

		// Invalid field cases -> 400 validation_error with expected field_errors keys and zero leaked values.
		$long_name     = str_repeat( 'a', 192 );
		$invalid_cases = [
			'unsupported_locale' => [ [ 'locale' => 'de' ], 'locale' ],
			'empty_first_name'   => [ [ 'first_name' => '   ' ], 'first_name' ],
			'long_first_name'    => [ [ 'first_name' => $long_name ], 'first_name' ],
			'ctrl_last_name'     => [ [ 'last_name' => "Rezaei\n" ], 'last_name' ],
			'bad_mobile'         => [ [ 'mobile' => '+9809121234567' ], 'mobile' ],
			'decimal_age'        => [ [ 'age' => '25.5' ], 'age' ],
			'boolean_age'        => [ [ 'age' => true ], 'age' ],
			'under_min_age'      => [ [ 'age' => 17 ], 'age' ],
			'over_max_age'       => [ [ 'age' => 66 ], 'age' ],
			'over_human_age'     => [ [ 'age' => 151 ], 'age' ],
			'invalid_gender'     => [ [ 'gender' => 'any' ], 'gender' ],
			'ineligible_gender'  => [ [ 'gender' => 'female' ], 'gender' ],
			'terms_false'        => [ [ 'terms_accepted' => false ], 'terms_accepted' ],
			'terms_missing'      => [ [ 'terms_accepted' => null ], 'terms_accepted' ],
		];

		foreach ( $invalid_cases as $case_name => $spec ) {
			$case_input = array_merge( $valid_base, $spec[0] );

			try {
				$env['validator']->validate_details( $case_input, $service );
				$this->fail( 'Expected validation_error for case: ' . $case_name );
			} catch ( PublicBookingValidationException $exception ) {
				$this->assertSame( PublicBookingValidationException::CODE_VALIDATION_ERROR, $exception->error_code(), $case_name );
				$this->assertSame( 400, $exception->status_code(), $case_name );
				$this->assertArrayHasKey( $spec[1], $exception->field_errors(), $case_name );
				$envelope = $exception->to_safe_envelope();
				$this->assertSame( 'validation_error', $envelope->code(), $case_name );
			}
		}

		// Missing configured booking terms for the locale rejects terms_accepted.
		$env['conn']->terms_row = null;
		try {
			$env['validator']->validate_details( $valid_base, $service );
			$this->fail( 'Expected validation_error when locale terms are unconfigured.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertArrayHasKey( 'terms_accepted', $exception->field_errors() );
		}
	}

	/**
	 * Verifies only mapped published extras are accepted and unmapped/unpublished/forbidden extras are rejected.
	 */
	public function test_mapped_published_extras_gate(): void {
		$env = $this->create_validator_environment();

		$extra_unmapped = new ServiceExtraField(
			'referral_code',
			new LocalizedNameSet( 'کد معرف', 'رمز الإحالة', 'Referral Code' ),
			false,
			true
		);
		$service_r1     = $this->create_service( true, ServiceRecord::GENDER_ANY, null, null, [ $extra_unmapped ] );

		$base_input = [
			'locale'         => 'en',
			'first_name'     => 'Sara',
			'last_name'      => 'Nouri',
			'mobile'         => '+989121234567',
			'age'            => 30,
			'gender'         => 'female',
			'terms_accepted' => true,
		];

		// 1. In Release 1 (zero approved extras), supplying referral_code fails even though ServiceExtraField has is_public=true.
		try {
			$env['validator']->validate_details(
				array_merge( $base_input, [ 'extras' => [ 'referral_code' => 'REF-1' ] ] ),
				$service_r1
			);
			$this->fail( 'Expected validation_error for unmapped extra in Release 1.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertArrayHasKey( 'extras.referral_code', $exception->field_errors() );
		}

		// 2. Forbidden keys in extras (terms, captcha) are rejected.
		try {
			$env['validator']->validate_details(
				array_merge( $base_input, [ 'extras' => [ 'terms' => 'yes' ] ] ),
				$service_r1
			);
			$this->fail( 'Expected validation_error for forbidden extra key.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertArrayHasKey( 'extras.terms', $exception->field_errors() );
		}

		// 3. With an approved mapped compatible post-Release-1 extra, required/optional published extras work strictly.
		$future_registry = new ApprovedFixedFieldRegistry(
			[
				ApprovedFieldDefinition::for_optional_extra( 'referral_code', 'Field_8783_0_99', 'کد معرف' ),
			]
		);
		$map_service     = new DidarFieldMapService(
			$env['map_repo'],
			$env['tx'],
			$env['guard'],
			$future_registry
		);
		$map_service->seed_approved_mappings( null, true );

		$future_checker   = new DidarExtraFieldMappingChecker( $env['map_repo'], $future_registry );
		$future_validator = new PublicBookingDetailsValidator( $env['captcha'], $future_checker, $env['terms_service'] );

		$required_extra = new ServiceExtraField(
			'referral_code',
			new LocalizedNameSet( 'کد معرف', 'رمز الإحالة', 'Referral Code' ),
			true,
			true
		);
		$private_extra  = new ServiceExtraField(
			'internal_note',
			new LocalizedNameSet( 'یادداشت', 'ملاحظة', 'Note' ),
			false,
			false
		);
		$future_service = $this->create_service( true, ServiceRecord::GENDER_ANY, null, null, [ $required_extra, $private_extra ] );

		// Missing required mapped extra fails.
		try {
			$future_validator->validate_details( $base_input, $future_service );
			$this->fail( 'Expected validation_error when required mapped extra is omitted.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertArrayHasKey( 'extras.referral_code', $exception->field_errors() );
		}

		// Supplying private unpublished extra fails.
		try {
			$future_validator->validate_details(
				array_merge(
					$base_input,
					[
						'extras' => [
							'referral_code' => 'VIP-1',
							'internal_note' => 'secret',
						],
					]
				),
				$future_service
			);
			$this->fail( 'Expected validation_error when unpublished private extra is supplied.' );
		} catch ( PublicBookingValidationException $exception ) {
			$this->assertArrayHasKey( 'extras.internal_note', $exception->field_errors() );
		}

		// Valid mapped published extra passes and propagates cleanly into DealBookingInput.
		$valid_future = $future_validator->validate_details(
			array_merge( $base_input, [ 'extras' => [ 'referral_code' => '  VIP-2026  ' ] ] ),
			$future_service
		);
		$this->assertSame( [ 'referral_code' => 'VIP-2026' ], $valid_future->extras() );
		$this->assertSame( [ 'referral_code' => 'VIP-2026' ], $valid_future->to_deal_booking_input()->extras() );
	}

	/**
	 * Creates a test ServiceRecord fixture.
	 *
	 * @param bool                $is_active   Active status.
	 * @param string              $gender_rule Gender eligibility rule.
	 * @param int|null            $min_age     Minimum inclusive age.
	 * @param int|null            $max_age     Maximum inclusive age.
	 * @param ServiceExtraField[] $extras      Configured extra fields.
	 * @return ServiceRecord
	 */
	private function create_service(
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $extras
	): ServiceRecord {
		return new ServiceRecord(
			Uuid::to_binary( '33333333-3333-4333-8333-333333333333' ),
			new LocalizedNameSet( 'قلب', 'القلب', 'Cardiology' ),
			$is_active,
			$gender_rule,
			$min_age,
			$max_age,
			$extras,
			new DateTimeImmutable( '2026-12-01T00:00:00Z' ),
			new DateTimeImmutable( '2026-12-01T00:00:00Z' )
		);
	}

	/**
	 * Creates a wired test environment for CAPTCHA, terms, field-map checker, and details validator.
	 *
	 * @return array<string, mixed>
	 */
	private function create_validator_environment(): array {
		$conn = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored mc_didar_field_map rows keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $maps = [];

			/**
			 * Stored singleton mc_booking_terms_settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $terms_row = [
				'settings_id' => 1,
				'terms_fa'    => 'قوانین رزرو نوبت',
				'terms_ar'    => 'شروط الحجز',
				'terms_en'    => 'Booking terms and conditions',
				'created_at'  => '2026-12-01 00:00:00.000000',
				'updated_at'  => '2026-12-01 00:00:00.000000',
			];

			/**
			 * Tracks unexpected customer/booking writes.
			 *
			 * @var int
			 */
			public int $customer_writes = 0;

			/**
			 * Executes control queries.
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
			 * Executes write statements against in-memory field-map table only.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_field_map`' ) ) {
					$local_key                = (string) $params[0];
					$this->maps[ $local_key ] = [
						'local_key'     => $local_key,
						'didar_key'     => (string) $params[1],
						'expected_type' => (string) $params[2],
						'is_required'   => (int) $params[3],
						'verified_at'   => (string) $params[4],
						'created_at'    => '2026-12-06 10:00:00.000000',
						'updated_at'    => '2026-12-06 10:00:00.000000',
					];

					return 1;
				}

				++$this->customer_writes;

				return 0;
			}

			/**
			 * Executes SELECT queries for field maps and booking terms.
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_booking_terms_settings`' ) ) {
					return null === $this->terms_row ? [] : [ $this->terms_row ];
				}

				return [];
			}
		};

		$config = new NonSecretConfig( null, null, 'wp_' );
		$tx     = new TransactionRunner( $conn );
		$guard  = new CapabilityGuard(
			static fn ( string $cap ): bool => 'manage_options' === $cap,
			static fn (): bool => true
		);

		$map_repo    = new DidarFieldMapRepository( $conn, $config );
		$map_service = new DidarFieldMapService( $map_repo, $tx, $guard );
		$map_service->seed_approved_mappings();

		$terms_repo    = new BookingTermsRepository( $conn, $config );
		$terms_service = new BookingTermsService( $terms_repo, $tx, $guard );
		$checker       = new DidarExtraFieldMappingChecker( $map_repo );

		$now     = 1765000000;
		$clock   = static fn (): int => $now;
		$store   = new InMemoryChallengeStore( $clock );
		$binding = new SingleUseCaptchaBinding( $store, self::TEST_HMAC_SECRET, $clock );
		$captcha = new ArithmeticCaptchaService(
			$binding,
			static fn (): array => [
				'left'  => 12,
				'op'    => '+',
				'right' => 5,
			],
			$clock
		);

		$validator = new PublicBookingDetailsValidator( $captcha, $checker, $terms_service );

		return [
			'conn'          => $conn,
			'tx'            => $tx,
			'guard'         => $guard,
			'map_repo'      => $map_repo,
			'terms_service' => $terms_service,
			'captcha'       => $captcha,
			'validator'     => $validator,
		];
	}
}
