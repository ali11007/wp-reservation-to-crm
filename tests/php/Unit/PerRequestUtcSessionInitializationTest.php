<?php
/**
 * Regression tests for centralized per-request UTC database session initialization and safe failure handling.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Admin\Http\AdminErrorMapper;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\RouteDefinition;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\PublicApi\Http\PublicErrorMapper;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\WpRuntimeShimStore;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies per-request UTC session initialization across admin GET, public booking, shortcode, and maintenance paths.
 */
final class PerRequestUtcSessionInitializationTest extends TestCase {

	/**
	 * Verifies fresh non-UTC DB sessions are initialized to +00:00 before any repository query on affected admin GET endpoints.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_admin_get_endpoints_initialize_utc_session_on_fresh_non_utc_db_sessions(): void {
		require_once dirname( __DIR__ ) . '/Support/wp-runtime-shims.php';
		WpRuntimeShimStore::reset();

		$wpdb            = $this->create_non_utc_wpdb( '+03:30' );
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$plugin = $this->create_activated_plugin( $wpdb );
			$wpdb->reset_session( '+03:30' );

			// Construction, registration, route registration, and runtime_services() must execute zero DB queries.
			$queries_before_routes = $wpdb->num_queries;
			$plugin->routes()->register_routes();
			$this->assertSame( $queries_before_routes, $wpdb->num_queries );
			$this->assertSame( '+03:30', $wpdb->session_tz );

			$services = $plugin->runtime_services();
			$this->assertSame( $services, $plugin->runtime_services() );
			$this->assertSame( $queries_before_routes, $wpdb->num_queries );

			$routes = $plugin->routes()->get_routes();

			// Unauthorized requests must fail without running SET time_zone or repository queries.
			WpRuntimeShimStore::$logged_in          = false;
			WpRuntimeShimStore::$can_manage_options = false;
			$wpdb->reset_session( '+03:30' );
			$terms_route = $this->find_route( $routes, 'GET', '/admin/terms' );
			$anon_res    = ( $terms_route->callback() )( SecurityRequest::create( 'GET', true ) );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $anon_res );
			$this->assertSame( 401, $anon_res->status() );
			$this->assertSame( [], $wpdb->session_queries );
			$this->assertSame( '+03:30', $wpdb->session_tz );

			// Authorize admin user for all affected GET endpoints.
			WpRuntimeShimStore::$logged_in          = true;
			WpRuntimeShimStore::$current_user_id    = 1;
			WpRuntimeShimStore::$can_manage_options = true;

			$cases = [
				[
					'path'          => '/admin/terms',
					'initial_tz'    => '+03:30',
					'expected_keys' => [ 'configured', 'terms' ],
				],
				[
					'path'          => '/admin/scheduling',
					'initial_tz'    => 'SYSTEM',
					'expected_keys' => [ 'configured', 'settings', 'gate', 'maintenance_mode' ],
				],
				[
					'path'          => '/admin/scheduling/timezone/gate',
					'initial_tz'    => '+03:30',
					'expected_keys' => [ 'gate' ],
				],
				[
					'path'          => '/admin/didar/settings',
					'initial_tz'    => '+05:45',
					'expected_keys' => [ 'settings' ],
				],
				[
					'path'          => '/admin/didar/readiness',
					'initial_tz'    => 'SYSTEM',
					'expected_keys' => [ 'readiness' ],
				],
				[
					'path'          => '/admin/didar/field-maps',
					'initial_tz'    => '+03:30',
					'expected_keys' => [ 'field_reviews' ],
				],
			];

			foreach ( $cases as $case ) {
				$wpdb->reset_session( $case['initial_tz'] );
				$route    = $this->find_route( $routes, 'GET', $case['path'] );
				$response = ( $route->callback() )( SecurityRequest::create( 'GET', true ) );

				$this->assertInstanceOf(
					AdminRestResponse::class,
					$response,
					sprintf( 'Expected 200 AdminRestResponse for %s from initial tz %s.', $case['path'], $case['initial_tz'] )
				);
				$this->assertSame( 200, $response->status() );
				$this->assertSame( '+00:00', $wpdb->session_tz );
				$this->assertSame( "SET time_zone = '+00:00'", $wpdb->session_queries[0] ?? null );
				$this->assertSame( 'SELECT @@session.time_zone', $wpdb->session_queries[1] ?? null );

				$payload = $response->data();
				foreach ( $case['expected_keys'] as $expected_key ) {
					$this->assertArrayHasKey( $expected_key, $payload );
				}
			}
		} finally {
			WpRuntimeShimStore::reset();
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies UTC initialization failure is handled safely across admin, public, and error-mapper boundaries without leaking DB internals.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_utc_initialization_failure_returns_safe_error_without_exposing_db_internals(): void {
		require_once dirname( __DIR__ ) . '/Support/wp-runtime-shims.php';
		WpRuntimeShimStore::reset();

		$wpdb            = $this->create_non_utc_wpdb( '+03:30' );
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$plugin = $this->create_activated_plugin( $wpdb );
			$plugin->routes()->register_routes();
			$routes = $plugin->routes()->get_routes();

			WpRuntimeShimStore::$logged_in          = true;
			WpRuntimeShimStore::$current_user_id    = 1;
			WpRuntimeShimStore::$can_manage_options = true;

			// Mode A: SET time_zone fails with internal DB host/privilege/SQL details.
			$wpdb->fail_set_timezone = true;
			$wpdb->fail_error_detail = 'Access denied; SUPER privilege needed for SET time_zone on host=10.0.0.5 db_user=clinic_root';

			foreach ( [ '/admin/terms', '/admin/scheduling', '/admin/didar/settings', '/admin/didar/readiness' ] as $path ) {
				$wpdb->reset_session( '+03:30' );
				$route    = $this->find_route( $routes, 'GET', $path );
				$response = ( $route->callback() )( SecurityRequest::create( 'GET', true ) );

				$this->assertInstanceOf( SafeErrorEnvelope::class, $response );
				$this->assertSame( 500, $response->status() );
				$this->assertSame( 'internal_error', $response->code() );
				$this->assertSame( [], $response->data() );
				$this->assert_no_db_internals_leaked( $response );
				$this->assertSame( [ "SET time_zone = '+00:00'" ], $wpdb->session_queries );
			}

			// Mode B: SET time_zone is ignored by server so @@session.time_zone stays +03:30.
			$wpdb->fail_set_timezone = false;
			$wpdb->allow_tz_update   = false;
			$wpdb->reset_session( '+03:30' );

			$public_services_route = $this->find_route( $routes, 'GET', '/services' );
			$public_err            = ( $public_services_route->callback() )(
				SecurityRequest::create( 'GET', true, [], [], [], '198.51.100.20' )
			);
			$this->assertInstanceOf( SafeErrorEnvelope::class, $public_err );
			$this->assertSame( 500, $public_err->status() );
			$this->assertSame( 'internal_error', $public_err->code() );
			$this->assertSame( [], $public_err->data() );
			$this->assert_no_db_internals_leaked( $public_err );
			$this->assertSame( [ "SET time_zone = '+00:00'", 'SELECT @@session.time_zone' ], $wpdb->session_queries );

			// Shortcode must fail closed with localized unavailable notice without throwing UtcSessionException.
			$shortcode_html = $plugin->booking_shortcode()->render( [ 'locale' => 'en' ] );
			$this->assertStringContainsString( 'mc-public-booking-unavailable', $shortcode_html );
			$this->assertStringNotContainsString( 'mc-public-booking-root', $shortcode_html );
			$this->assertStringNotContainsString( '10.0.0.5', $shortcode_html );
			$this->assertStringNotContainsString( '+03:30', $shortcode_html );

			// Direct AdminErrorMapper and PublicErrorMapper translation of UtcSessionException hides internals.
			$chained_db_err = new DatabaseQueryException(
				'SELECT @@session.time_zone failed on host=10.0.0.5',
				1227,
				'42000'
			);
			$utc_exception  = new UtcSessionException(
				'Failed to set database session time_zone to +00:00 on clinic_root.',
				0,
				$chained_db_err
			);

			$admin_envelope  = AdminErrorMapper::to_envelope( $utc_exception );
			$public_envelope = PublicErrorMapper::to_envelope( $utc_exception );

			foreach ( [ $admin_envelope, $public_envelope ] as $envelope ) {
				$this->assertSame( 500, $envelope->status() );
				$this->assertSame( 'internal_error', $envelope->code() );
				$this->assertSame( [], $envelope->data() );
				$this->assert_no_db_internals_leaked( $envelope );
			}
		} finally {
			WpRuntimeShimStore::reset();
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies public REST booking endpoints and [mahan_clinic_booking] shortcode establish UTC on fresh non-UTC sessions.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_public_booking_endpoints_and_shortcode_establish_utc_on_non_utc_session(): void {
		require_once dirname( __DIR__ ) . '/Support/wp-runtime-shims.php';
		WpRuntimeShimStore::reset();

		$wpdb            = $this->create_non_utc_wpdb( '+03:30' );
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$plugin = $this->create_activated_plugin( $wpdb );
			$this->seed_ready_public_fixture( $wpdb );

			$plugin->routes()->register_routes();
			$routes = $plugin->routes()->get_routes();

			// 1. Shortcode render on a fresh non-UTC session must set UTC and render the mount container.
			$wpdb->reset_session( '+03:30' );
			$shortcode_html = $plugin->booking_shortcode()->render( [ 'locale' => 'en' ] );
			$this->assertStringContainsString( 'mc-public-booking-root', $shortcode_html );
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$this->assertSame( "SET time_zone = '+00:00'", $wpdb->session_queries[0] ?? null );

			// 2. GET /services on a fresh non-UTC session succeeds.
			$wpdb->reset_session( 'SYSTEM' );
			$services_route = $this->find_route( $routes, 'GET', '/services' );
			$services_res   = ( $services_route->callback() )(
				SecurityRequest::create( 'GET', true, [], [], [], '198.51.100.30' )
			);
			$this->assertInstanceOf( PublicRestResponse::class, $services_res );
			$this->assertSame( 200, $services_res->status() );
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$this->assertCount( 1, $services_res->data()['services'] );

			// 3. GET /services/{service_id}/doctors on a fresh non-UTC session succeeds.
			$wpdb->reset_session( '+03:30' );
			$service_doctors_route = $this->find_route( $routes, 'GET', '/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors' );
			$service_doctors_res   = ( $service_doctors_route->callback() )(
				SecurityRequest::create(
					'GET',
					true,
					[],
					[],
					[ 'service_id' => $wpdb->seeded_service_uuid ],
					'198.51.100.30'
				)
			);
			$this->assertInstanceOf( PublicRestResponse::class, $service_doctors_res );
			$this->assertSame( 200, $service_doctors_res->status() );
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$this->assertCount( 1, $service_doctors_res->data()['doctors'] );

			// 4. GET /doctors/{doctor_id}/slots on a fresh non-UTC session succeeds.
			$wpdb->reset_session( '+03:30' );
			$doctor_slots_route = $this->find_route( $routes, 'GET', '/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/slots' );
			$doctor_slots_res   = ( $doctor_slots_route->callback() )(
				SecurityRequest::create(
					'GET',
					true,
					[],
					[],
					[
						'doctor_id'  => $wpdb->seeded_doctor_uuid,
						'service_id' => $wpdb->seeded_service_uuid,
					],
					'198.51.100.30'
				)
			);
			$this->assertInstanceOf( PublicRestResponse::class, $doctor_slots_res );
			$this->assertSame( 200, $doctor_slots_res->status() );
			$this->assertSame( '+00:00', $wpdb->session_tz );
		} finally {
			WpRuntimeShimStore::reset();
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Verifies PublicReadinessGate::check() catches UtcSessionException safely without throwing.
	 */
	public function test_public_readiness_gate_check_catches_utc_session_exception_safely(): void {
		$non_utc_conn = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Executes query.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				unset( $sql );

				return true;
			}

			/**
			 * Always returns non-UTC session timezone.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				return false !== stripos( $sql, '@@session.time_zone' ) ? '+03:30' : null;
			}

			/**
			 * Executes DML.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				unset( $sql, $params );

				return 0;
			}

			/**
			 * Returns rows.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $sql, $params );

				return [];
			}

			/**
			 * Suppresses errors.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $suppress;
			}
		};

		$config    = new NonSecretConfig(
			static fn ( string $name, $default_val ) => $default_val,
			static fn (): string => 'Asia/Tehran',
			'wp_'
		);
		$cap_guard = new CapabilityGuard( static fn (): bool => false, static fn (): bool => false );
		$readiness = new IntegrationReadinessEvaluator(
			new DidarSettingsService(
				new DidarSettingsRepository( $non_utc_conn, $config ),
				new DidarSecretCipher( 'gate-test-secret' ),
				new TransactionRunner( $non_utc_conn ),
				$cap_guard
			),
			new DidarFieldMapRepository( $non_utc_conn, $config ),
			$cap_guard
		);

		$gate     = new PublicReadinessGate(
			$readiness,
			new SchedulingSettingsRepository( $non_utc_conn, $config ),
			new SchedulingMaintenanceStore(),
			new TimezoneAuthority( $config )
		);
		$envelope = $gate->check();

		$this->assertInstanceOf( SafeErrorEnvelope::class, $envelope );
		$this->assertSame( 500, $envelope->status() );
		$this->assertSame( 'internal_error', $envelope->code() );
		$this->assert_no_db_internals_leaked( $envelope );
	}

	/**
	 * Verifies scheduled maintenance jobs and reactivation recovery establish UTC before pre-transaction queries and fail safely on UTC errors.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_scheduled_maintenance_and_reactivation_establish_utc_on_non_utc_session(): void {
		require_once dirname( __DIR__ ) . '/Support/wp-runtime-shims.php';
		WpRuntimeShimStore::reset();

		$wpdb            = $this->create_non_utc_wpdb( '+03:30' );
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped global $wpdb stub.

		try {
			$plugin = $this->create_activated_plugin( $wpdb );
			$this->seed_ready_public_fixture( $wpdb );

			// 1. Cleanup cron execution on a fresh non-UTC session.
			$wpdb->reset_session( '+03:30' );
			$cleanup_result = $plugin->maintenance_operations()->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
			$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $cleanup_result->status() );
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$this->assertSame( "SET time_zone = '+00:00'", $wpdb->session_queries[0] ?? null );
			$this->assertSame( 'SELECT @@session.time_zone', $wpdb->session_queries[1] ?? null );

			// 2. Commit recovery cron execution on a fresh non-UTC session.
			$wpdb->reset_session( 'SYSTEM' );
			$recovery_result = $plugin->maintenance_operations()->execute_and_record( MaintenanceJobRegistry::HOOK_RECOVERY );
			$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $recovery_result->status() );
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$this->assertSame( "SET time_zone = '+00:00'", $wpdb->session_queries[0] ?? null );

			// 3. Reactivation recovery on a fresh non-UTC session.
			$wpdb->reset_session( '+03:30' );
			$plugin->run_default_reactivation_recovery();
			$this->assertSame( '+00:00', $wpdb->session_tz );
			$set_tz_index = array_search( "SET time_zone = '+00:00'", $wpdb->session_queries, true );
			$this->assertIsInt( $set_tz_index );
			$this->assertSame( 'SELECT @@session.time_zone', $wpdb->session_queries[ $set_tz_index + 1 ] ?? null );
			foreach ( array_slice( $wpdb->session_queries, 0, $set_tz_index ) as $pre_utc_sql ) {
				$this->assertStringStartsWith( 'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES', $pre_utc_sql );
			}

			// 4. Direct standalone cleanup batch methods on BookingCleanupAndRecoveryService establish UTC before pre-tx reads.
			$conn      = $plugin->runtime_services()['connection'];
			$config    = $plugin->runtime_services()['config'];
			$utc_guard = $plugin->runtime_services()['domain']->utc_guard();
			$cleanup   = new BookingCleanupAndRecoveryService(
				$conn,
				new TransactionRunner( $conn, $utc_guard ),
				new DoctorSlotRepository( $conn, $config, $utc_guard ),
				new SlotHoldRepository( $conn, $config, $utc_guard ),
				new HoldContextRepository( $conn, $config, $utc_guard ),
				new CalendarDraftRepository( $conn, $config, $utc_guard ),
				new BookedTombstoneRepository( $conn, $config, $utc_guard ),
				new SchedulingSettingsRepository( $conn, $config, $utc_guard ),
				new TimezoneAuthority( $config ),
				null,
				$utc_guard
			);

			$wpdb->reset_session( '+03:30' );
			$this->assertSame( 0, $cleanup->cleanup_expired_holds_batch( 10 ) );
			$this->assertSame( '+00:00', $wpdb->session_tz );

			$wpdb->reset_session( '+03:30' );
			$this->assertSame( 0, $cleanup->cleanup_orphan_contexts_batch( 10 ) );
			$this->assertSame( '+00:00', $wpdb->session_tz );

			$wpdb->reset_session( '+03:30' );
			$this->assertSame( 0, $cleanup->cleanup_past_slots_batch( 10 ) );
			$this->assertSame( '+00:00', $wpdb->session_tz );

			// 5. Maintenance UTC failure is safely contained without leaking DB internals.
			$wpdb->fail_set_timezone = true;
			$wpdb->fail_error_detail = 'Access denied on host=10.0.0.5 user=clinic_root';
			$wpdb->reset_session( '+03:30' );

			$failed_result = $plugin->maintenance_operations()->execute_and_record( MaintenanceJobRegistry::HOOK_CLEANUP );
			$this->assertSame( MaintenanceRunResult::STATUS_FAILED, $failed_result->status() );
			$this->assertSame( 'maintenance_job_failed', $failed_result->safe_error_code() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test without WP runtime json wrapper.
			$encoded = (string) json_encode( $failed_result->to_array() );
			$this->assertStringNotContainsString( '10.0.0.5', $encoded );
			$this->assertStringNotContainsString( 'clinic_root', $encoded );
		} finally {
			WpRuntimeShimStore::reset();
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores global $wpdb after test isolation.
			}
		}
	}

	/**
	 * Creates and activates a default Plugin instance against the provided fake $wpdb.
	 *
	 * @param object $wpdb Stateful fake $wpdb.
	 * @return Plugin
	 */
	private function create_activated_plugin( object $wpdb ): Plugin {
		unset( $wpdb );

		$plugin = new Plugin(
			dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
			'https://clinic.example/wp-content/plugins/mahan-clinic-booking'
		);
		$plugin->register();
		$plugin->handle_activation();

		return $plugin;
	}

	/**
	 * Seeds scheduling settings, enabled Didar settings, an active service, an active doctor, and assignment on fake $wpdb.
	 *
	 * @param object $wpdb Stateful fake $wpdb.
	 * @return void
	 */
	private function seed_ready_public_fixture( object $wpdb ): void {
		$cipher = new DidarSecretCipher();

		$wpdb->scheduling_settings = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '08:00:00',
			'day_end'          => '17:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 1,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];

		$wpdb->didar_settings = [
			'settings_id'        => DidarSettingsRecord::SETTINGS_ID,
			'is_enabled'         => 1,
			'base_url'           => DidarSettingsRecord::DEFAULT_BASE_URL,
			'api_key_ciphertext' => $cipher->encrypt( 'test-didar-api-key-value', DidarSecretCipher::CURRENT_KEY_VERSION ),
			'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
			'owner_id'           => 'owner-uuid-1',
			'pipeline_id'        => 'pipeline-uuid-1',
			'stage_id'           => 'stage-uuid-1',
			'created_at'         => '2030-01-01 00:00:00.000000',
			'updated_at'         => '2030-01-01 00:00:00.000000',
		];

		$doctor_uuid                    = Uuid::generate_v4();
		$service_uuid                   = Uuid::generate_v4();
		$doctor_bin                     = Uuid::to_binary( $doctor_uuid );
		$service_bin                    = Uuid::to_binary( $service_uuid );
		$wpdb->seeded_doctor_uuid       = $doctor_uuid;
		$wpdb->seeded_service_uuid      = $service_uuid;
		$wpdb->doctors[ $doctor_bin ]   = [
			'doctor_id'  => $doctor_bin,
			'name_fa'    => 'دکتر تست',
			'name_ar'    => 'دكتور اختبار',
			'name_en'    => 'Dr. Test',
			'is_active'  => 1,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$wpdb->services[ $service_bin ] = [
			'service_id'  => $service_bin,
			'name_fa'     => 'ویزیت',
			'name_ar'     => 'استشارة',
			'name_en'     => 'Consultation',
			'is_active'   => 1,
			'gender_rule' => 'any',
			'min_age'     => null,
			'max_age'     => null,
			'fields_json' => '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];
		$wpdb->assignments[]            = [
			'service_id' => $service_bin,
			'doctor_id'  => $doctor_bin,
			'is_active'  => 1,
		];
		$wpdb->revisions[ $doctor_bin ] = [
			'doctor_id'           => $doctor_bin,
			'revision'            => 1,
			'scheduling_revision' => 1,
		];
	}

	/**
	 * Finds a registered RouteDefinition by HTTP method and path.
	 *
	 * @param RouteDefinition[] $routes Registered route definitions.
	 * @param string            $method HTTP method.
	 * @param string            $path   Route path.
	 * @return RouteDefinition
	 */
	private function find_route( array $routes, string $method, string $path ): RouteDefinition {
		foreach ( $routes as $definition ) {
			$methods = (array) $definition->methods();
			if ( $definition->route() === $path && in_array( $method, $methods, true ) ) {
				return $definition;
			}
		}

		$this->fail( sprintf( 'Route %s %s not found.', $method, $path ) );
	}

	/**
	 * Asserts a SafeErrorEnvelope contains no DB host, credential, SQL, or timezone internals.
	 *
	 * @param SafeErrorEnvelope $envelope Error envelope to inspect.
	 * @return void
	 */
	private function assert_no_db_internals_leaked( SafeErrorEnvelope $envelope ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test without WP runtime json wrapper.
		$serialized = (string) json_encode( $envelope->to_array() );

		foreach ( [ 'SET time_zone', '@@session.time_zone', 'SUPER', '10.0.0.5', 'clinic_root', '+03:30', 'SELECT', 'mysql' ] as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $serialized );
		}
	}

	/**
	 * Builds a stateful $wpdb stub starting in a configurable non-UTC session timezone.
	 *
	 * @param string $initial_tz Initial simulated @@session.time_zone.
	 * @return object
	 */
	private function create_non_utc_wpdb( string $initial_tz ): object {
		return new class( $initial_tz ) {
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
			 * Total executed queries count.
			 *
			 * @var int
			 */
			public int $num_queries = 0;

			/**
			 * Current simulated session timezone.
			 *
			 * @var string
			 */
			public string $session_tz;

			/**
			 * Queries executed in the current simulated request session.
			 *
			 * @var string[]
			 */
			public array $session_queries = [];

			/**
			 * Whether SET time_zone = '+00:00' updates session_tz.
			 *
			 * @var bool
			 */
			public bool $allow_tz_update = true;

			/**
			 * Whether SET time_zone = '+00:00' fails.
			 *
			 * @var bool
			 */
			public bool $fail_set_timezone = false;

			/**
			 * Simulated DB error string when failing SET time_zone.
			 *
			 * @var string
			 */
			public string $fail_error_detail = 'Simulated SET time_zone failure';

			/**
			 * Installed tables metadata.
			 *
			 * @var array<string, array{engine:string,collation:string}>
			 */
			public array $tables = [];

			/**
			 * Schema migration ledger.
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
			 * Scheduling settings singleton row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Didar settings singleton row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Doctors keyed by binary UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Services keyed by binary UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Service-doctor assignment rows.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $assignments = [];

			/**
			 * Calendar revisions keyed by binary doctor UUID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Seeded doctor UUID for tests.
			 *
			 * @var string
			 */
			public string $seeded_doctor_uuid = '';

			/**
			 * Seeded service UUID for tests.
			 *
			 * @var string
			 */
			public string $seeded_service_uuid = '';

			/**
			 * Constructor.
			 *
			 * @param string $initial_tz Initial simulated session timezone.
			 */
			public function __construct( string $initial_tz ) {
				$this->session_tz = $initial_tz;
			}

			/**
			 * Resets simulated DB connection to a fresh request session with a non-UTC timezone.
			 *
			 * @param string $tz Simulated session timezone.
			 * @return void
			 */
			public function reset_session( string $tz ): void {
				$this->session_tz      = $tz;
				$this->session_queries = [];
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
			 * @return int|bool
			 */
			public function query( string $sql ) {
				++$this->num_queries;
				$trimmed                 = trim( $sql );
				$this->session_queries[] = $trimmed;

				if ( "SET time_zone = '+00:00'" === $trimmed ) {
					if ( $this->fail_set_timezone ) {
						$this->last_error = $this->fail_error_detail;

						return false;
					}

					if ( $this->allow_tz_update ) {
						$this->session_tz = '+00:00';
					}

					return true;
				}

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
					if ( preg_match( "/VALUES\s*\(\s*'([^']*)'\s*,\s*'([^']*)'\s*,\s*'([^']*)'\s*,\s*(\d+)\s*,\s*'([^']*)'\s*,/i", $trimmed, $matches ) ) {
						$local_key = stripslashes( $matches[1] );
						$now       = '2030-01-01 00:00:00.000000';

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
				$trimmed                 = trim( $sql );
				$this->session_queries[] = $trimmed;

				if ( false !== stripos( $trimmed, '@@session.time_zone' ) ) {
					return $this->session_tz;
				}
				if ( false !== stripos( $trimmed, 'UTC_TIMESTAMP' ) ) {
					return '2030-01-01 06:00:00.000000';
				}
				if ( false !== stripos( $trimmed, 'SELECT VERSION()' ) ) {
					return '8.0.36';
				}
				if ( false !== stripos( $trimmed, 'information_schema.ENGINES' ) ) {
					return 'YES';
				}
				if ( false !== stripos( $trimmed, 'information_schema.CHARACTER_SETS' ) ) {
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
				$trimmed                 = trim( $sql );
				$this->session_queries[] = $trimmed;

				if ( false !== stripos( $trimmed, 'information_schema.COLLATIONS' ) ) {
					return [ [ 'COLLATION_NAME' => 'utf8mb4_unicode_ci' ] ];
				}

				if ( false !== stripos( $trimmed, 'information_schema.TABLES' ) ) {
					$rows = [];
					foreach ( $this->tables as $name => $meta ) {
						if ( false !== strpos( $trimmed, "'{$name}'" ) ) {
							$rows[] = [
								'TABLE_NAME'      => $name,
								'ENGINE'          => $meta['engine'],
								'TABLE_COLLATION' => $meta['collation'],
							];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $trimmed, 'mc_schema_migrations' ) ) {
					$rows = [];
					foreach ( $this->ledger as $version => $checksum ) {
						$rows[] = [
							'version'  => $version,
							'checksum' => $checksum,
						];
					}

					return $rows;
				}

				if ( false !== stripos( $trimmed, 'mc_didar_field_map' ) ) {
					if ( preg_match( "/WHERE\s+`local_key`\s*=\s*'([^']*)'/i", $trimmed, $matches ) ) {
						$key = stripslashes( $matches[1] );
						return isset( $this->field_maps[ $key ] ) ? [ $this->field_maps[ $key ] ] : [];
					}

					if ( preg_match( "/WHERE\s+`didar_key`\s*=\s*'([^']*)'/i", $trimmed, $matches ) ) {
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

				if ( false !== stripos( $trimmed, 'mc_scheduling_settings' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== stripos( $trimmed, 'mc_didar_settings' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== stripos( $trimmed, 'mc_service_doctors' ) ) {
					$rows = [];
					foreach ( $this->assignments as $pair ) {
						$doc_id = $pair['doctor_id'];
						if ( isset( $this->doctors[ $doc_id ] ) ) {
							$rows[] = $this->doctors[ $doc_id ];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $trimmed, 'mc_services' ) ) {
					return array_values( $this->services );
				}

				if ( false !== stripos( $trimmed, 'mc_doctors' ) ) {
					return array_values( $this->doctors );
				}

				if ( false !== stripos( $trimmed, 'mc_calendar_revisions' ) ) {
					return array_values( $this->revisions );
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
