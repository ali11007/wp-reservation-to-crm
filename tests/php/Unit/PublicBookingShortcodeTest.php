<?php
/**
 * Unit tests for IMP-037 [mahan_clinic_booking] shortcode shell, asset isolation, and AC-012 readiness gate.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\PublicApi\BookingShortcode;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies shortcode registration, safe mount markup, no CRM secrets, and disabled-integration fail-closed rendering.
 */
final class PublicBookingShortcodeTest extends TestCase {

	/**
	 * Verifies active ready rendering emits localized mount attributes without CRM secrets and exposes zero routes by default.
	 */
	public function test_active_shortcode_renders_safe_mount_config_without_secrets(): void {
		$plugin_file = dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php';
		$noop_check  = new class() implements InstallCheckInterface {
			/**
			 * Returns check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'noop';
			}

			/**
			 * No-op check.
			 *
			 * @return void
			 */
			public function check(): void {
			}
		};

		$plugin = new Plugin(
			$plugin_file,
			'https://clinic.example/wp-content/plugins/mahan-clinic-booking',
			$noop_check
		);
		$plugin->register();
		$this->assertSame( [], $plugin->routes()->get_routes() );

		$shortcode = $plugin->booking_shortcode();
		$html_fa   = $shortcode->render( [ 'locale' => 'fa' ] );
		$this->assertStringContainsString( 'mc-public-booking-root', $html_fa );
		$this->assertStringContainsString( 'dir="rtl"', $html_fa );
		$this->assertStringContainsString( 'data-mc-booking-config=', $html_fa );
		$this->assertStringContainsString( '/wp-json/mahan-clinic/v1', $html_fa );
		$this->assertStringNotContainsString( 'api_key', $html_fa );
		$this->assertStringNotContainsString( 'didar_key', $html_fa );
		$this->assertStringNotContainsString( 'owner_id', $html_fa );

		$html_en = $shortcode->render( [ 'locale' => 'en' ] );
		$this->assertStringContainsString( 'dir="ltr"', $html_en );
		$this->assertStringContainsString( '&quot;initialLocale&quot;:&quot;en&quot;', $html_en );

		$html_invalid_locale = $shortcode->render( [ 'locale' => 'xx' ] );
		$this->assertStringContainsString( '&quot;initialLocale&quot;:&quot;fa&quot;', $html_invalid_locale );
	}

	/**
	 * Verifies disabled/incomplete integration and inactive plugin fail closed with localized unavailable output (AC-012).
	 */
	public function test_unready_or_inactive_shortcode_renders_localized_unavailable_notice(): void {
		$config = new NonSecretConfig(
			static function ( string $option_name, $default_value ) {
				unset( $option_name );

				return $default_value;
			},
			static function (): string {
				return 'Asia/Tehran';
			},
			'wp_'
		);

		$db = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Session TZ.
			 *
			 * @var string
			 */
			private string $tz = '+00:00';

			/**
			 * Executes session SQL.
			 *
			 * @param string $sql SQL string.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->tz = '+00:00';
				}

				return true;
			}

			/**
			 * Error suppression toggle.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Scalar DB query.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				return 'SELECT @@session.time_zone' === $sql ? $this->tz : null;
			}

			/**
			 * DML stub.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Params.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				unset( $sql, $params );

				return 0;
			}

			/**
			 * Empty unconfigured rows causing readiness evaluation to fail closed.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $sql, $params );

				return [];
			}
		};

		$cap_guard = new CapabilityGuard(
			static function (): bool {
				return false;
			},
			static function (): bool {
				return false;
			}
		);

		$readiness = new IntegrationReadinessEvaluator(
			new DidarSettingsService(
				new DidarSettingsRepository( $db, $config ),
				new \MahanClinic\Booking\Didar\Settings\DidarSecretCipher( 'shortcode-unit-test-secret' ),
				new TransactionRunner( $db ),
				$cap_guard
			),
			new DidarFieldMapRepository( $db, $config ),
			$cap_guard
		);

		$gate = new PublicReadinessGate(
			$readiness,
			new SchedulingSettingsRepository( $db, $config ),
			new SchedulingMaintenanceStore(),
			new TimezoneAuthority( $config )
		);

		$assets = new AssetRegistry(
			dirname( __DIR__, 3 ),
			'https://clinic.example/wp-content/plugins/mahan-clinic-booking',
			'0.1.0',
			static function (): bool {
				return true;
			}
		);

		$shortcode = new BookingShortcode(
			$assets,
			static function (): bool {
				return true;
			},
			$gate
		);

		$unready_en = $shortcode->render( [ 'locale' => 'en' ] );
		$this->assertStringContainsString( 'mc-public-booking-unavailable', $unready_en );
		$this->assertStringContainsString( 'Online appointment booking is currently unavailable.', $unready_en );
		$this->assertStringNotContainsString( 'mc-public-booking-root', $unready_en );
		$this->assertStringNotContainsString( 'data-mc-booking-config', $unready_en );

		$unready_ar = $shortcode->render( [ 'locale' => 'ar' ] );
		$this->assertStringContainsString( 'dir="rtl"', $unready_ar );

		$inactive_shortcode = new BookingShortcode(
			$assets,
			static function (): bool {
				return false;
			}
		);
		$inactive_html      = $inactive_shortcode->render( [ 'locale' => 'en' ] );
		$this->assertStringContainsString( 'mc-public-booking-unavailable', $inactive_html );
		$this->assertStringNotContainsString( 'data-mc-booking-config', $inactive_html );

		// Lazy readiness gate resolver is not called during construction and is cached after first render().
		$resolver_calls = 0;
		$lazy_shortcode = new BookingShortcode(
			$assets,
			static function (): bool {
				return true;
			},
			null,
			static function () use ( &$resolver_calls, $gate ): PublicReadinessGate {
				++$resolver_calls;

				return $gate;
			}
		);
		$this->assertSame( 0, $resolver_calls );

		$lazy_html_first  = $lazy_shortcode->render( [ 'locale' => 'en' ] );
		$lazy_html_second = $lazy_shortcode->render( [ 'locale' => 'fa' ] );
		$this->assertSame( 1, $resolver_calls );
		$this->assertStringContainsString( 'mc-public-booking-unavailable', $lazy_html_first );
		$this->assertStringContainsString( 'mc-public-booking-unavailable', $lazy_html_second );
	}
}
