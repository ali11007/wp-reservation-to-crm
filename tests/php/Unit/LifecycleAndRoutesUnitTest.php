<?php
/**
 * Unit tests for LifecycleManager, Uninstaller, CapabilityGuard, and RouteRegistry.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Http\HttpDidarAdapter;
use MahanClinic\Booking\Didar\Http\WpDidarHttpClient;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\HttpsGuard;
use MahanClinic\Booking\Http\OriginGuard;
use MahanClinic\Booking\Http\RateLimiter;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Http\WpTransientChallengeStore;
use MahanClinic\Booking\Http\WpTransientRateLimitStore;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\Support\Database\WpdbDatabaseConnection;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\Lifecycle\Uninstaller;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Tests\Support\WpOptionShimStore;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies lifecycle boundaries, zero-route default exposure, and capability guards without WordPress runtime.
 */
final class LifecycleAndRoutesUnitTest extends TestCase {

	/**
	 * Verifies activation delegates only to the injected versioned install check.
	 */
	public function test_activation_delegates_to_versioned_install_check(): void {
		$check_calls = 0;

		$install_check = new class( $check_calls ) implements InstallCheckInterface {
			/**
			 * Invocation count reference.
			 *
			 * @var int
			 */
			private int $calls;

			/**
			 * Constructor.
			 *
			 * @param int $calls Counter reference.
			 */
			public function __construct( int &$calls ) {
				$this->calls = &$calls;
			}

			/**
			 * Returns check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'spy_check';
			}

			/**
			 * Records invocation.
			 *
			 * @return void
			 */
			public function check(): void {
				++$this->calls;
			}
		};

		$hooks   = new HookRegistry();
		$manager = new LifecycleManager( $install_check, $hooks );

		$manager->deactivate();
		$this->assertFalse( $manager->is_active() );
		$this->assertFalse( $hooks->is_registered() );

		$manager->activate();
		$this->assertSame( 1, $check_calls );
		$this->assertTrue( $manager->is_active() );
		$this->assertTrue( $hooks->is_registered() );
	}

	/**
	 * Verifies uninstall refuses execution outside WordPress uninstall lifecycle.
	 */
	public function test_uninstaller_refuses_without_wp_uninstall_plugin_constant(): void {
		$this->assertFalse( Uninstaller::can_uninstall() );

		$this->expectException( InstallationException::class );
		Uninstaller::uninstall();
	}

	/**
	 * Verifies Plugin exposes zero routes by default before controllers exist.
	 */
	public function test_plugin_exposes_zero_routes_by_default(): void {
		$check = new class() implements InstallCheckInterface {
			/**
			 * Returns check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'noop';
			}

			/**
			 * Passes.
			 *
			 * @return void
			 */
			public function check(): void {
			}
		};

		$plugin = new Plugin(
			dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
			'https://example.test/wp-content/plugins/mahan-clinic-booking',
			$check
		);
		$plugin->register();

		$this->assertSame( [], $plugin->routes()->get_routes() );
		$this->assertSame(
			[
				'init',
				'rest_api_init',
				'wp_enqueue_scripts',
				'admin_enqueue_scripts',
				'admin_menu',
				MaintenanceJobRegistry::HOOK_CLEANUP,
				MaintenanceJobRegistry::HOOK_RECOVERY,
				MaintenanceJobRegistry::HOOK_INCIDENT_PURGE,
			],
			$plugin->hooks()->hook_names()
		);
		$this->assertTrue( $plugin->hooks()->is_registered() );

		$plugin->handle_deactivation();
		$this->assertFalse( $plugin->lifecycle()->is_active() );
		$this->assertFalse( $plugin->hooks()->is_registered() );
	}

	/**
	 * Verifies CapabilityGuard denies unauthenticated/unauthorized callers and inactive state.
	 */
	public function test_capability_guard_enforces_manage_options_and_active_state(): void {
		$logged_in = false;
		$can_cap   = false;

		$guard = new CapabilityGuard(
			static function ( string $cap ) use ( &$can_cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $can_cap;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$this->assertFalse( $guard->can_manage( 0 ) );
		$this->assertFalse( $guard->can_manage( -1 ) );
		$this->assertFalse( $guard->can_manage() );

		// Unauthenticated request -> 401.
		try {
			$guard->authorize_admin_rest_request(
				static function (): bool {
					return true;
				}
			);
			$this->fail( 'Expected 401 exception for unauthenticated request.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 401, $exception->getCode() );
		}

		// Logged in without manage_options -> 403.
		$logged_in = true;
		try {
			$guard->authorize_admin_rest_request(
				static function (): bool {
					return true;
				}
			);
			$this->fail( 'Expected 403 exception for non-manage_options user.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}

		// Inactive plugin -> 503 even if manage_options is true.
		$can_cap = true;
		try {
			$guard->authorize_admin_rest_request(
				static function (): bool {
					return false;
				}
			);
			$this->fail( 'Expected 503 exception when plugin is inactive.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 503, $exception->getCode() );
		}

		// Active plugin + logged in + manage_options -> allowed.
		$this->assertTrue(
			$guard->authorize_admin_rest_request(
				static function (): bool {
					return true;
				}
			)
		);
	}

	/**
	 * Verifies RouteRegistry enforces admin capability guard and stops routes on deactivation.
	 */
	public function test_route_registry_guards_admin_and_public_routes(): void {
		$active    = true;
		$logged_in = true;
		$has_cap   = true;

		$guard = new CapabilityGuard(
			static function ( string $cap ) use ( &$has_cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $has_cap;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$registry = new RouteRegistry(
			$guard,
			static function () use ( &$active ): bool {
				return $active;
			}
		);

		$registry->add_admin_route(
			'/admin/ping',
			'GET',
			static function (): array {
				return [ 'ok' => true ];
			}
		);

		$registry->add_public_route(
			'/public/ping',
			'GET',
			static function (): array {
				return [ 'ok' => true ];
			},
			static function (): bool {
				return true;
			}
		);

		$routes = $registry->get_routes();
		$this->assertCount( 2, $routes );

		$admin_perm  = $routes[0]->permission_callback();
		$public_perm = $routes[1]->permission_callback();

		$this->assertTrue( $admin_perm() );
		$this->assertTrue( $public_perm() );

		// Deactivation stops both admin and public routes.
		$active = false;
		$this->assertFalse( $public_perm() );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 503 );
		$admin_perm();
	}

	/**
	 * Verifies default Plugin construction and activation do not fail when $wpdb is unavailable.
	 */
	public function test_default_plugin_activation_skips_db_install_safely_without_wpdb(): void {
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		unset( $GLOBALS['wpdb'] );

		try {
			$plugin = new Plugin(
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking'
			);
			$plugin->register();
			$plugin->handle_activation();

			$this->assertTrue( $plugin->lifecycle()->is_active() );
		} finally {
			if ( null !== $previous_wpdb ) {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies default Plugin wiring executes zero queries on registration and idempotently installs schema + 11 fixed field maps on activation.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_default_plugin_activation_installs_14_tables_and_seeds_11_fixed_field_maps_lazily(): void {
		require_once dirname( __DIR__ ) . '/Support/wp-option-shims.php';
		WpOptionShimStore::reset();

		$wpdb            = $this->create_fake_wpdb();
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$plugin = new Plugin(
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking'
			);
			$plugin->register();
			$plugin->load_textdomain();
			$plugin->routes()->register_routes();
			$plugin->assets()->register_public_assets();
			$plugin->assets()->register_admin_assets();

			// Ordinary construction and hook registration must perform zero DB queries.
			$this->assertSame( 0, $wpdb->num_queries );
			$this->assertSame( [], $wpdb->tables );
			$this->assertSame( [], $wpdb->field_maps );

			// Activation installs all 14 tables, records schema v2, and seeds the 11 fixed Release 1 mappings.
			$plugin->handle_activation();

			$this->assertTrue( $plugin->lifecycle()->is_active() );
			$this->assertCount( 14, $wpdb->tables );
			foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
				$this->assertArrayHasKey( 'clinic_' . $suffix, $wpdb->tables );
			}
			$this->assertSame( 2, WpOptionShimStore::$values[ NonSecretConfig::OPTION_SCHEMA_VERSION ] );
			$this->assertFalse( WpOptionShimStore::$autoload[ NonSecretConfig::OPTION_SCHEMA_VERSION ] );
			$this->assertSame( [ 1, 2 ], array_keys( $wpdb->ledger ) );
			$this->assertCount( 11, $wpdb->field_maps );
			$this->assertArrayHasKey( 'first_name', $wpdb->field_maps );
			$this->assertArrayHasKey( 'appointment_time', $wpdb->field_maps );

			// Re-activation is idempotent.
			$plugin->handle_activation();
			$this->assertCount( 14, $wpdb->tables );
			$this->assertSame( [ 1, 2 ], array_keys( $wpdb->ledger ) );
			$this->assertCount( 11, $wpdb->field_maps );

			// Unsupported database server refuses activation and seeds zero mappings.
			WpOptionShimStore::reset();
			$bad_wpdb          = $this->create_fake_wpdb( '5.6.51' );
			$GLOBALS['wpdb']   = $bad_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.
			$failing_plugin    = new Plugin(
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking'
			);
			$refusal_exception = null;
			try {
				$failing_plugin->handle_activation();
			} catch ( InstallationException $exception ) {
				$refusal_exception = $exception;
			}

			$this->assertInstanceOf( InstallationException::class, $refusal_exception );
			$this->assertFalse( $failing_plugin->lifecycle()->is_active() );
			$this->assertSame( [], $bad_wpdb->tables );
			$this->assertSame( [], $bad_wpdb->field_maps );

			// Field-map seeding failure surfaces as InstallationException and keeps plugin inactive.
			WpOptionShimStore::reset();
			$seed_fail_wpdb                     = $this->create_fake_wpdb();
			$seed_fail_wpdb->fail_field_seeding = true;
			$GLOBALS['wpdb']                    = $seed_fail_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.
			$seed_failing_plugin                = new Plugin(
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking'
			);

			$this->expectException( InstallationException::class );
			$this->expectExceptionMessage( 'approved Didar field mappings' );
			try {
				$seed_failing_plugin->handle_activation();
			} finally {
				$this->assertFalse( $seed_failing_plugin->lifecycle()->is_active() );
			}
		} finally {
			WpOptionShimStore::reset();
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies Plugin lazily composes and caches all runtime services without DB queries until invoked and throws when $wpdb is absent.
	 */
	public function test_runtime_services_compose_lazily_with_zero_queries_and_require_wpdb(): void {
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		unset( $GLOBALS['wpdb'] );

		try {
			$noop_check = new class() implements InstallCheckInterface {
				/**
				 * Check name.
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
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking',
				$noop_check
			);
			$plugin->register();

			try {
				$plugin->runtime_services();
				$this->fail( 'Expected InstallationException when $wpdb is unavailable.' );
			} catch ( InstallationException $exception ) {
				$this->assertStringContainsString( 'database connection', strtolower( $exception->getMessage() ) );
			}

			$wpdb            = $this->create_fake_wpdb();
			$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

			$plugin->load_textdomain();
			$plugin->routes()->register_routes();
			$plugin->assets()->register_public_assets();
			$plugin->assets()->register_admin_assets();
			$this->assertSame( 0, $wpdb->num_queries );

			$services = $plugin->runtime_services();
			$this->assertSame( 0, $wpdb->num_queries );
			$this->assertSame( $services, $plugin->runtime_services() );

			$expected_types = [
				'connection'                  => WpdbDatabaseConnection::class,
				'config'                      => NonSecretConfig::class,
				'timezone_authority'          => TimezoneAuthority::class,
				'maintenance_store'           => SchedulingMaintenanceStore::class,
				'incident_logger'             => IncidentLogger::class,
				'domain'                      => BookingDomainServices::class,
				'booking_terms'               => BookingTermsService::class,
				'didar_settings'              => DidarSettingsService::class,
				'didar_field_maps'            => DidarFieldMapService::class,
				'readiness_evaluator'         => IntegrationReadinessEvaluator::class,
				'extra_field_mapping_checker' => DidarExtraFieldMappingChecker::class,
				'rate_limit_store'            => WpTransientRateLimitStore::class,
				'challenge_store'             => WpTransientChallengeStore::class,
				'captcha_binding'             => SingleUseCaptchaBinding::class,
				'captcha_service'             => ArithmeticCaptchaService::class,
				'form_context_manager'        => FormContextManager::class,
				'https_guard'                 => HttpsGuard::class,
				'origin_guard'                => OriginGuard::class,
				'rate_limiter'                => RateLimiter::class,
				'security_middleware'         => RequestSecurityMiddleware::class,
				'didar_http_client'           => WpDidarHttpClient::class,
				'didar_adapter'               => HttpDidarAdapter::class,
				'person_resolver'             => PersonResolutionService::class,
				'deal_mapper'                 => DealPayloadMapper::class,
				'details_validator'           => PublicBookingDetailsValidator::class,
				'booking_application'         => BookingApplicationService::class,
				'readiness_gate'              => PublicReadinessGate::class,
			];

			$this->assertSame( array_keys( $expected_types ), array_keys( $services ) );
			foreach ( $expected_types as $key => $class_name ) {
				$this->assertInstanceOf( $class_name, $services[ $key ] );
			}

			$domain = $services['domain'];
			$this->assertSame( $services['config'], $domain->config() );
			$this->assertSame( $services['timezone_authority'], $domain->timezone_authority() );
			$this->assertSame( $services['maintenance_store'], $domain->maintenance_store() );
			$this->assertInstanceOf( DoctorRepository::class, $domain->doctor_repository() );
			$this->assertInstanceOf( ServiceRepository::class, $domain->service_repository() );
			$this->assertInstanceOf( SchedulingSettingsRepository::class, $domain->scheduling_settings_repository() );
			$this->assertSame( $services['booking_terms'], $domain->booking_terms() );
			$this->assertSame( $services['didar_settings'], $domain->didar_settings() );
			$this->assertInstanceOf( DidarFieldMapRepository::class, $domain->didar_field_map_repository() );
			$this->assertSame( $services['didar_field_maps'], $domain->didar_field_maps() );
			$this->assertSame( $services['readiness_evaluator'], $domain->readiness_evaluator() );
			$this->assertSame( $services['extra_field_mapping_checker'], $domain->extra_field_mapping_checker() );
			$this->assertSame( 'clinic_mc_doctors', $domain->config()->table_name( 'mc_doctors' ) );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies Plugin lazily attaches all admin and public REST route registrars and BookingShortcode's PublicReadinessGate.
	 */
	public function test_plugin_lazily_registers_all_admin_and_public_routes_and_shortcode_readiness_gate(): void {
		$wpdb            = $this->create_fake_wpdb();
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$noop_check = new class() implements InstallCheckInterface {
				/**
				 * Check name.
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
				dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
				'https://example.test/wp-content/plugins/mahan-clinic-booking',
				$noop_check
			);
			$plugin->register();

			// Routes stay unloaded until rest_api_init / register_routes() executes.
			$this->assertSame( [], $plugin->routes()->get_routes() );
			$this->assertSame( 0, $wpdb->num_queries );

			$plugin->routes()->register_routes();
			$this->assertSame( 0, $wpdb->num_queries );

			$definitions = $plugin->routes()->get_routes();
			$this->assertNotSame( [], $definitions );

			$route_count = count( $definitions );
			$plugin->routes()->register_routes();
			$this->assertCount( $route_count, $plugin->routes()->get_routes(), 'Repeated register_routes() calls must not duplicate route definitions.' );

			$paths = array_map(
				static fn ( $definition ): string => $definition->route(),
				$definitions
			);

			$expected_fragments = [
				'/admin/doctors',
				'/admin/services',
				'/admin/terms',
				'/admin/didar/settings',
				'/admin/didar/readiness',
				'/admin/didar/field-maps/sync',
				'/admin/scheduling',
				'/admin/drafts/cleanup',
				'/admin/incidents/needs-review',
				'/admin/maintenance/diagnostics',
				'/admin/maintenance/run',
				'/services',
				'/holds',
				'/holds/release',
				'/captcha',
				'/bookings',
			];
			foreach ( $expected_fragments as $fragment ) {
				$this->assertContains( $fragment, $paths );
			}

			// Verify deactivation stops routes (503 for admin, false for public).
			$admin_def  = null;
			$public_def = null;
			foreach ( $definitions as $definition ) {
				if ( '/admin/didar/settings' === $definition->route() && null === $admin_def ) {
					$admin_def = $definition;
				}
				if ( '/services' === $definition->route() && null === $public_def ) {
					$public_def = $definition;
				}
			}

			$this->assertNotNull( $admin_def );
			$this->assertNotNull( $public_def );

			$plugin->handle_deactivation();
			$public_perm = $public_def->permission_callback();
			$this->assertFalse( $public_perm() );

			$admin_perm = $admin_def->permission_callback();
			try {
				$admin_perm();
				$this->fail( 'Expected 503 RuntimeException for deactivated admin route.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( 503, $exception->getCode() );
			}

			// Reactivating restores active state and shortcode enforces PublicReadinessGate lazily.
			$plugin->lifecycle()->activate();
			$shortcode_html = $plugin->booking_shortcode()->render( [ 'locale' => 'fa' ] );
			$this->assertStringContainsString( 'mc-public-booking-unavailable', $shortcode_html );
			$this->assertStringContainsString( 'dir="rtl"', $shortcode_html );
			$this->assertStringNotContainsString( 'mc-public-booking-root', $shortcode_html );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Builds a lightweight stateful $wpdb test double supporting SchemaMigrator and DidarFieldMapRepository.
	 *
	 * @param string $server_version Server version returned by SELECT VERSION().
	 * @return object
	 */
	private function create_fake_wpdb( string $server_version = '8.0.36' ): object {
		return new class( $server_version ) {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public string $prefix = 'clinic_';

			/**
			 * Site database collation.
			 *
			 * @var string
			 */
			public string $collate = 'utf8mb4_unicode_ci';

			/**
			 * Last error string.
			 *
			 * @var string
			 */
			public string $last_error = '';

			/**
			 * Executed query count.
			 *
			 * @var int
			 */
			public int $num_queries = 0;

			/**
			 * Server version string.
			 *
			 * @var string
			 */
			public string $server_version;

			/**
			 * Created tables metadata keyed by prefixed table name.
			 *
			 * @var array<string, array{engine:string,collation:string}>
			 */
			public array $tables = [];

			/**
			 * Migration ledger keyed by version.
			 *
			 * @var array<int, string>
			 */
			public array $ledger = [];

			/**
			 * Seeded field maps keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $field_maps = [];

			/**
			 * When true, fails mc_didar_field_map writes.
			 *
			 * @var bool
			 */
			public bool $fail_field_seeding = false;

			/**
			 * Constructor.
			 *
			 * @param string $server_version Server version string.
			 */
			public function __construct( string $server_version ) {
				$this->server_version = $server_version;
			}

			/**
			 * Prepares SQL using %d, %f, %s placeholders.
			 *
			 * @param string $query SQL template.
			 * @param mixed  ...$args Positional args or single array of args.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				$flat_args = ( 1 === count( $args ) && is_array( $args[0] ) ) ? array_values( $args[0] ) : $args;
				$idx       = 0;

				$prepared = (string) preg_replace_callback(
					'/%(d|f|s)/',
					static function ( array $matches ) use ( $flat_args, &$idx ): string {
						$val = $flat_args[ $idx ];
						++$idx;
						if ( 'd' === $matches[1] ) {
							return (string) (int) $val;
						}
						if ( 'f' === $matches[1] ) {
							return (string) (float) $val;
						}

						return "'" . addslashes( (string) $val ) . "'";
					},
					$query
				);

				return str_replace( '%%', '%', $prepared );
			}

			/**
			 * Executes DDL, session, or DML statements.
			 *
			 * @param string $sql SQL statement.
			 * @return int
			 */
			public function query( string $sql ): int {
				++$this->num_queries;
				$trimmed = trim( $sql );

				if ( preg_match( '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z0-9_]+)`?/i', $trimmed, $matches ) ) {
					$table = $matches[1];
					if ( ! isset( $this->tables[ $table ] ) ) {
						$engine    = preg_match( '/ENGINE=([A-Za-z0-9_]+)/i', $trimmed, $em ) ? $em[1] : 'InnoDB';
						$collation = preg_match( '/COLLATE\s+([A-Za-z0-9_]+)/i', $trimmed, $cm ) ? $cm[1] : 'utf8mb4_unicode_ci';

						$this->tables[ $table ] = [
							'engine'    => $engine,
							'collation' => $collation,
						];
					}

					return 1;
				}

				if ( false !== stripos( $trimmed, 'INSERT INTO' ) && false !== stripos( $trimmed, 'mc_schema_migrations' ) ) {
					if ( preg_match( "/VALUES\s*\(\s*(\d+)\s*,\s*UTC_TIMESTAMP\(6\)\s*,\s*'([^']+)'\s*\)/i", $trimmed, $matches ) ) {
						$this->ledger[ (int) $matches[1] ] = $matches[2];
					}

					return 1;
				}

				if ( false !== stripos( $trimmed, 'INSERT INTO' ) && false !== stripos( $trimmed, 'mc_didar_field_map' ) ) {
					if ( $this->fail_field_seeding ) {
						$this->last_error = 'Simulated field-map write failure';
						return 0;
					}

					if ( preg_match( "/VALUES\s*\(\s*'([^']*)'\s*,\s*'([^']*)'\s*,\s*'([^']*)'\s*,\s*(\d+)\s*,\s*'([^']*)'\s*,/i", $trimmed, $matches ) ) {
						$local_key = stripslashes( $matches[1] );
						$now       = '2026-12-16 00:00:00.000000';

						$this->field_maps[ $local_key ] = [
							'local_key'     => $local_key,
							'didar_key'     => stripslashes( $matches[2] ),
							'expected_type' => stripslashes( $matches[3] ),
							'is_required'   => (int) $matches[4],
							'verified_at'   => stripslashes( $matches[5] ),
							'created_at'    => $this->field_maps[ $local_key ]['created_at'] ?? $now,
							'updated_at'    => $now,
						];
					}

					return 1;
				}

				return 1;
			}

			/**
			 * Executes scalar metadata queries.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				++$this->num_queries;

				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}
				if ( false !== stripos( $sql, 'UTC_TIMESTAMP' ) ) {
					return '2026-12-16 00:00:00.000000';
				}
				if ( false !== stripos( $sql, 'SELECT VERSION()' ) ) {
					return $this->server_version;
				}
				if ( false !== stripos( $sql, 'information_schema.ENGINES' ) ) {
					return 'YES';
				}
				if ( false !== stripos( $sql, 'information_schema.CHARACTER_SETS' ) ) {
					return 'utf8mb4';
				}

				return null;
			}

			/**
			 * Executes row queries against fake tables and metadata.
			 *
			 * @param string $sql    SQL query.
			 * @param string $output Output mode.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( string $sql, string $output = 'ARRAY_A' ): array {
				unset( $output );
				++$this->num_queries;

				if ( false !== stripos( $sql, 'information_schema.COLLATIONS' ) ) {
					return [ [ 'COLLATION_NAME' => 'utf8mb4_unicode_ci' ] ];
				}

				if ( false !== stripos( $sql, 'information_schema.TABLES' ) ) {
					$rows = [];
					foreach ( $this->tables as $name => $meta ) {
						if ( false !== strpos( $sql, "'{$name}'" ) ) {
							$rows[] = [
								'TABLE_NAME'      => $name,
								'ENGINE'          => $meta['engine'],
								'TABLE_COLLATION' => $meta['collation'],
							];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $sql, 'mc_schema_migrations' ) ) {
					$rows = [];
					foreach ( $this->ledger as $version => $checksum ) {
						$rows[] = [
							'version'  => $version,
							'checksum' => $checksum,
						];
					}

					return $rows;
				}

				if ( false !== stripos( $sql, 'mc_didar_field_map' ) ) {
					if ( $this->fail_field_seeding ) {
						$this->last_error = 'Simulated field-map read failure';
						return [];
					}

					if ( preg_match( "/WHERE\s+`local_key`\s*=\s*'([^']*)'/i", $sql, $matches ) ) {
						$key = stripslashes( $matches[1] );
						return isset( $this->field_maps[ $key ] ) ? [ $this->field_maps[ $key ] ] : [];
					}

					if ( preg_match( "/WHERE\s+`didar_key`\s*=\s*'([^']*)'/i", $sql, $matches ) ) {
						$didar_key = stripslashes( $matches[1] );
						foreach ( $this->field_maps as $row ) {
							if ( $row['didar_key'] === $didar_key ) {
								return [ $row ];
							}
						}

						return [];
					}

					return array_values( $this->field_maps );
				}

				return [];
			}

			/**
			 * Error suppression toggle.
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
