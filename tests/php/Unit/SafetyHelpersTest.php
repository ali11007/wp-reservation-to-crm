<?php
/**
 * Unit tests for SafeErrorEnvelope, Escaping, Localization, and NonSecretConfig.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Escaping;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies secret-free error envelopes, context escaping, localization rules, and non-secret config access.
 */
final class SafetyHelpersTest extends TestCase {

	/**
	 * Verifies SafeErrorEnvelope strips secrets/tokens/query credentials and discards raw throwable details.
	 */
	public function test_safe_error_envelope_redacts_secrets_and_throwables(): void {
		$envelope = SafeErrorEnvelope::make(
			'didar_unavailable',
			'Request failed for https://app.didar.me/api/deal/save_v2?apikey=supersecret123&foo=bar',
			503,
			[
				'retryable'    => true,
				'api_key'      => 'secret-key',
				'hold_token'   => 'raw-hold-token',
				'context_hash' => 'raw-ctx',
				'mobile'       => '+989121234567',
				'nested'       => [
					'url'         => 'https://app.didar.me/api/contact/getbyphonenumber?apikey=leak999',
					'commitToken' => 'abc',
					'tab_nonce'   => 'xyz',
					'safe_count'  => 2,
				],
			]
		);

		$this->assertSame( 'didar_unavailable', $envelope->code() );
		$this->assertSame( 503, $envelope->status() );
		$this->assertStringNotContainsString( 'supersecret123', $envelope->message() );
		$this->assertStringContainsString( 'apikey=[REDACTED]', $envelope->message() );

		$data = $envelope->data();
		$this->assertTrue( $data['retryable'] );
		$this->assertArrayNotHasKey( 'api_key', $data );
		$this->assertArrayNotHasKey( 'hold_token', $data );
		$this->assertArrayNotHasKey( 'context_hash', $data );
		$this->assertArrayNotHasKey( 'mobile', $data );
		$this->assertArrayNotHasKey( 'tab_nonce', $data['nested'] );
		$this->assertSame( 2, $data['nested']['safe_count'] );
		$this->assertStringNotContainsString( 'leak999', $data['nested']['url'] );

		$raw_exception = new RuntimeException( 'SQLSTATE[42S02]: SELECT * FROM wp_mc_didar_settings apikey=secret' );
		$from_ex       = SafeErrorEnvelope::from_throwable( $raw_exception );
		$array         = $from_ex->to_array();

		$this->assertSame( 'internal_error', $array['code'] );
		$this->assertSame( 500, $array['data']['status'] );
		$this->assertStringNotContainsString( 'SQLSTATE', $array['message'] );
		$this->assertStringNotContainsString( 'secret', $array['message'] );
	}

	/**
	 * Verifies SafeErrorEnvelope rejects invalid HTTP status or empty code.
	 */
	public function test_safe_error_envelope_validates_inputs(): void {
		try {
			SafeErrorEnvelope::make( '', 'Bad request', 400 );
			$this->fail( 'Expected InvalidArgumentException for empty error code.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		SafeErrorEnvelope::make( 'ok', 'Not an error', 200 );
	}

	/**
	 * Verifies Escaping helpers sanitize HTML, attributes, URLs, JS, and textareas.
	 */
	public function test_escaping_helpers_sanitize_untrusted_values(): void {
		$this->assertSame( '&lt;script&gt;alert(1)&lt;/script&gt;', Escaping::html( '<script>alert(1)</script>' ) );
		$this->assertSame( '&quot; onclick=&quot;alert(1)', Escaping::attr( '" onclick="alert(1)' ) );
		$this->assertSame( 'https://example.test/book?a=1&amp;b=2', Escaping::url( 'https://example.test/book?a=1&b=2' ) );
		$this->assertSame( '/appointments/new', Escaping::url( '/appointments/new' ) );
		$this->assertSame( '', Escaping::url( 'javascript:alert(1)' ) );
		$this->assertSame( '', Escaping::url( '//evil.example/phish' ) );
		$this->assertStringContainsString( "\\'", Escaping::js( "it's\n</script>" ) );
		$this->assertStringNotContainsString( '</', Escaping::js( '</script>' ) );
		$this->assertSame( '&lt;textarea&gt;', Escaping::textarea( '<textarea>' ) );
	}

	/**
	 * Verifies Localization allowlists fa/ar/en, direction/calendar metadata, and forbids cross-locale fallback.
	 */
	public function test_localization_supports_fa_ar_en_without_fallback(): void {
		$this->assertSame( [ 'fa', 'ar', 'en' ], Localization::SUPPORTED_LOCALES );
		$this->assertTrue( Localization::is_supported_locale( 'fa' ) );
		$this->assertFalse( Localization::is_supported_locale( 'fr' ) );

		$this->assertSame( 'fa', Localization::normalize_locale( 'fa_IR' ) );
		$this->assertSame( 'ar', Localization::normalize_locale( 'ar-SA' ) );
		$this->assertSame( 'en', Localization::normalize_locale( 'EN_us' ) );
		$this->assertNull( Localization::normalize_locale( 'de_DE' ) );

		$this->assertTrue( Localization::is_rtl( 'fa' ) );
		$this->assertTrue( Localization::is_rtl( 'ar' ) );
		$this->assertFalse( Localization::is_rtl( 'en' ) );
		$this->assertSame( 'rtl', Localization::direction( 'fa' ) );
		$this->assertSame( 'ltr', Localization::direction( 'en' ) );

		$this->assertSame( 'jalali', Localization::calendar_system( 'fa' ) );
		$this->assertSame( 'gregorian', Localization::calendar_system( 'ar' ) );
		$this->assertSame( 'gregorian', Localization::calendar_system( 'en' ) );
		$this->assertSame( 'saturday', Localization::week_start_day( 'fa' ) );
		$this->assertSame( 'monday', Localization::week_start_day( 'ar' ) );
		$this->assertSame( 'monday', Localization::week_start_day( 'en' ) );

		$names = [
			'fa' => 'دکتر رضایی',
			'ar' => 'د. رضائي',
			'en' => 'Dr. Rezaei',
		];
		$this->assertSame( 'دکتر رضایی', Localization::select_explicit_localized_value( $names, 'fa' ) );

		$this->expectException( InvalidArgumentException::class );
		Localization::select_explicit_localized_value(
			[
				'fa' => 'دکتر رضایی',
				'en' => 'Dr. Rezaei',
			],
			'ar'
		);
	}

	/**
	 * Verifies NonSecretConfig reads allowlisted non-secret options/tables and rejects secret option keys.
	 */
	public function test_non_secret_config_reads_allowlisted_options_and_rejects_secrets(): void {
		$options = [
			NonSecretConfig::OPTION_SCHEMA_VERSION        => '3',
			NonSecretConfig::OPTION_DIDAR_TIMEOUT_SECONDS => 20,
			NonSecretConfig::OPTION_MAINTENANCE_MODE      => true,
		];

		$config = new NonSecretConfig(
			static function ( string $name, $default_value ) use ( $options ) {
				return $options[ $name ] ?? $default_value;
			},
			static function (): string {
				return 'Asia/Tehran';
			},
			'clinic_'
		);

		$this->assertSame( 3, $config->schema_version() );
		$this->assertSame( 20, $config->didar_timeout_seconds() );
		$this->assertTrue( $config->is_maintenance_mode() );
		$this->assertSame( 'Asia/Tehran', $config->wp_timezone_string() );
		$this->assertSame( 'clinic_mc_doctor_slots', $config->table_name( 'mc_doctor_slots' ) );

		// Out-of-bounds timeout falls back to documented 15-second default.
		$bad_timeout = new NonSecretConfig(
			static function (): int {
				return 999;
			}
		);
		$this->assertSame( 15, $bad_timeout->didar_timeout_seconds() );

		// Secret option keys are rejected.
		try {
			$config->get_option( 'mc_didar_api_key' );
			$this->fail( 'Expected InvalidArgumentException when requesting non-allowlisted/secret option.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Unknown table suffixes are rejected.
		$this->expectException( InvalidArgumentException::class );
		$config->table_name( 'wp_users' );
	}
}
