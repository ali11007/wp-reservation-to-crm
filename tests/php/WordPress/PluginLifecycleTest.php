<?php
/**
 * WordPress integration tests for plugin bootstrap, lifecycle, capability guards, and asset skeleton.
 *
 * @package MahanClinic\Booking\Tests\WordPress
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\WordPress;

use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Lifecycle\DatabaseCompatibilityProbeInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\Uninstaller;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\NonSecretConfig;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use WPDieException;

/**
 * Verifies plugin bootstrap, schema activation, REST route registration, capability guards, and deactivation data preservation against WordPress.
 */
final class PluginLifecycleTest extends WP_UnitTestCase {

	/**
	 * Absolute path to the main plugin file.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Sets up plugin file path and ensures plugin entry point is loaded once.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->plugin_file = dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php';
		if ( ! function_exists( 'mahan_clinic_booking_plugin' ) ) {
			require_once $this->plugin_file;
		}
	}

	/**
	 * Restores active plugin hook state after each test.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );

		$plugin = mahan_clinic_booking_plugin();
		if ( ! $plugin->lifecycle()->is_active() ) {
			$plugin->lifecycle()->activate();
		}

		parent::tear_down();
	}

	/**
	 * Verifies plugin bootstrap and ordinary request hooks cause zero DB queries, register guarded REST routes lazily, and never auto-enqueue assets.
	 */
	public function test_plugin_loads_without_side_effects_on_ordinary_requests(): void {
		global $wpdb;

		wp_scripts();
		wp_styles();

		$queries_before = $wpdb->num_queries;

		$isolated_plugin = new Plugin(
			$this->plugin_file,
			'https://example.org/wp-content/plugins/mahan-clinic-booking/'
		);
		$isolated_plugin->register();
		$isolated_plugin->load_textdomain();
		$isolated_plugin->assets()->register_public_assets();
		$isolated_plugin->assets()->register_admin_assets();

		$this->assertSame( $queries_before, $wpdb->num_queries, 'Plugin registration and ordinary callbacks must not perform database queries.' );

		$runtime_services = $isolated_plugin->runtime_services();
		$this->assertSame( $runtime_services, $isolated_plugin->runtime_services() );
		$this->assertSame( $queries_before, $wpdb->num_queries, 'Lazy runtime service composition must not perform database queries.' );
		$isolated_plugin->hooks()->unregister();

		$plugin = mahan_clinic_booking_plugin();
		$plugin->register();

		$this->assertNotFalse( has_action( 'init', [ $plugin, 'load_textdomain' ] ) );
		$this->assertNotFalse( has_action( 'rest_api_init', [ $plugin->routes(), 'register_routes' ] ) );
		$this->assertNotFalse( has_action( 'wp_enqueue_scripts', [ $plugin->assets(), 'register_public_assets' ] ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', [ $plugin->assets(), 'register_admin_assets' ] ) );

		$previous_server           = $GLOBALS['wp_rest_server'] ?? null;
		$server                    = new WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to isolate WP_REST_Server in test.

		try {
			// Measure only plugin route registration inside rest_api_init so WordPress core's initial REST route queries are excluded.
			$plugin_rest_queries = 0;
			$plugin_routes_cb    = [ $plugin->routes(), 'register_routes' ];

			remove_action( 'rest_api_init', $plugin_routes_cb );

			$measured_plugin_rest_cb = static function () use ( $plugin, $wpdb, &$plugin_rest_queries ): void {
				$queries_before_plugin_rest = $wpdb->num_queries;
				$plugin->routes()->register_routes();
				$plugin_rest_queries = $wpdb->num_queries - $queries_before_plugin_rest;
			};
			add_action( 'rest_api_init', $measured_plugin_rest_cb );

			try {
				do_action( 'rest_api_init', $server );
			} finally {
				remove_action( 'rest_api_init', $measured_plugin_rest_cb );
				add_action( 'rest_api_init', $plugin_routes_cb );
			}

			$queries_before_assets = $wpdb->num_queries;
			$plugin->assets()->register_public_assets();
			$plugin->assets()->register_admin_assets();
			$plugin_asset_queries = $wpdb->num_queries - $queries_before_assets;

			$this->assertSame( 0, $plugin_rest_queries, 'Plugin REST registration must not perform database queries.' );
			$this->assertSame( 0, $plugin_asset_queries, 'Plugin asset registration must not perform database queries.' );

			$registered_routes = array_keys( $server->get_routes() );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/doctors', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/services', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/terms', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/didar/settings', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/scheduling', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/incidents/needs-review', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/admin/maintenance/diagnostics', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/services', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/holds', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/captcha', $registered_routes );
			$this->assertContains( '/' . RouteRegistry::REST_NAMESPACE . '/bookings', $registered_routes );

			$prev_https             = $_SERVER['HTTPS'] ?? null;
			$prev_origin            = $_SERVER['HTTP_ORIGIN'] ?? null;
			$_SERVER['HTTPS']       = 'on';
			$_SERVER['HTTP_ORIGIN'] = home_url();

			try {
				wp_set_current_user( 0 );
				$anon_admin_res = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin/didar/settings' ) );
				$this->assertSame( 401, $anon_admin_res->get_status() );

				$subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
				wp_set_current_user( $subscriber_id );
				$sub_admin_res = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin/didar/settings' ) );
				$this->assertSame( 403, $sub_admin_res->get_status() );

				$plugin->handle_deactivation();
				$inactive_public_res = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/services' ) );
				$this->assertSame( 503, $inactive_public_res->get_status() );
			} finally {
				if ( null === $prev_https ) {
					unset( $_SERVER['HTTPS'] );
				} else {
					$_SERVER['HTTPS'] = $prev_https;
				}
				if ( null === $prev_origin ) {
					unset( $_SERVER['HTTP_ORIGIN'] );
				} else {
					$_SERVER['HTTP_ORIGIN'] = $prev_origin;
				}
				$plugin->lifecycle()->activate();
			}

			$this->assertFalse( wp_script_is( AssetRegistry::PUBLIC_SCRIPT_HANDLE, 'enqueued' ) );
			$this->assertFalse( wp_style_is( AssetRegistry::PUBLIC_STYLE_HANDLE, 'enqueued' ) );
			$this->assertFalse( wp_script_is( AssetRegistry::ADMIN_SCRIPT_HANDLE, 'enqueued' ) );
			$this->assertFalse( wp_style_is( AssetRegistry::ADMIN_STYLE_HANDLE, 'enqueued' ) );
		} finally {
			$GLOBALS['wp_rest_server'] = $previous_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WP_REST_Server after test isolation.
		}
	}

	/**
	 * Verifies activation delegates only to versioned install checks and refuses unsupported engines safely.
	 */
	public function test_activation_delegates_to_versioned_install_checks_and_refuses_unsupported_db(): void {
		global $wpdb;

		$delegated_invoked = false;
		$listener          = static function () use ( &$delegated_invoked ): void {
			$delegated_invoked = true;
		};

		add_action( 'mahan_clinic_booking_versioned_install_check', $listener );

		$previous_server = $GLOBALS['wp_rest_server'] ?? null;

		try {
			$plugin = mahan_clinic_booking_plugin();
			$plugin->handle_activation();
			$this->assertTrue( $delegated_invoked );
			$this->assertTrue( $plugin->lifecycle()->is_active() );

			$this->assertSame( 2, (int) get_option( VersionedInstallChecker::SCHEMA_VERSION_OPTION ) );
			foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
				$table = $wpdb->prefix . $suffix;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table name derived from $wpdb->prefix.
				$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
				$this->assertNotNull( $count, "Expected table {$table} to exist after activation." );
			}

			$ledger_table = $wpdb->prefix . 'mc_schema_migrations';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted table name derived from $wpdb->prefix.
			$ledger_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$ledger_table}` WHERE version IN (1, 2)" );
			$this->assertSame( 2, $ledger_count );

			$field_map_table = $wpdb->prefix . 'mc_didar_field_map';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted table name derived from $wpdb->prefix.
			$seeded_keys = $wpdb->get_col( "SELECT `local_key` FROM `{$field_map_table}` ORDER BY `local_key` ASC" );
			$this->assertCount( 11, $seeded_keys );
			$this->assertContains( 'first_name', $seeded_keys );
			$this->assertContains( 'appointment_time', $seeded_keys );

			// Re-activating stays idempotent.
			$plugin->handle_activation();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted table name derived from $wpdb->prefix.
			$this->assertSame( 11, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$field_map_table}`" ) );

			$shortcode_html = $plugin->booking_shortcode()->render( [ 'locale' => 'en' ] );
			$this->assertStringContainsString( 'mc-public-booking-unavailable', $shortcode_html );
			$this->assertStringNotContainsString( 'mc-public-booking-root', $shortcode_html );

			// Verify live WP_REST_Server dispatch against installed tables (admin 200 without secrets, public 503 AC-012).
			$admin_id                  = self::factory()->user->create( [ 'role' => 'administrator' ] );
			$prev_https                = $_SERVER['HTTPS'] ?? null;
			$prev_origin               = $_SERVER['HTTP_ORIGIN'] ?? null;
			$_SERVER['HTTPS']          = 'on';
			$_SERVER['HTTP_ORIGIN']    = home_url();
			$rest_server               = new WP_REST_Server();
			$GLOBALS['wp_rest_server'] = $rest_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to isolate WP_REST_Server in test.

			try {
				do_action( 'rest_api_init', $rest_server );
				wp_set_current_user( $admin_id );

				$admin_get_routes = [
					'/admin/terms',
					'/admin/scheduling',
					'/admin/didar/settings',
					'/admin/didar/readiness',
					'/admin/didar/field-maps',
				];
				foreach ( $admin_get_routes as $route_path ) {
					$wpdb->query( "SET time_zone = '+03:30'" );
					$res = $rest_server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . $route_path ) );
					$this->assertSame( 200, $res->get_status(), "Expected 200 for {$route_path} from a non-UTC session." );
					$this->assertSame( '+00:00', $wpdb->get_var( 'SELECT @@session.time_zone' ) );
				}

				$admin_res = $rest_server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin/didar/settings' ) );
				$this->assertSame( 200, $admin_res->get_status() );
				$admin_data = $admin_res->get_data();
				$this->assertIsArray( $admin_data );
				$this->assertArrayHasKey( 'settings', $admin_data );
				$this->assertFalse( $admin_data['settings']['has_api_key'] );

				$wpdb->query( "SET time_zone = '+03:30'" );
				wp_set_current_user( 0 );
				$public_res = $rest_server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/services' ) );
				$this->assertSame( 503, $public_res->get_status() );
				$this->assertSame( '+00:00', $wpdb->get_var( 'SELECT @@session.time_zone' ) );
			} finally {
				$GLOBALS['wp_rest_server'] = $previous_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WP_REST_Server after test isolation.
				if ( null === $prev_https ) {
					unset( $_SERVER['HTTPS'] );
				} else {
					$_SERVER['HTTPS'] = $prev_https;
				}
				if ( null === $prev_origin ) {
					unset( $_SERVER['HTTP_ORIGIN'] );
				} else {
					$_SERVER['HTTP_ORIGIN'] = $prev_origin;
				}
			}
		} finally {
			remove_action( 'mahan_clinic_booking_versioned_install_check', $listener );
		}

		$unsupported_probe = new class() implements DatabaseCompatibilityProbeInterface {
			/**
			 * Old unsupported MySQL version.
			 *
			 * @return string
			 */
			public function server_version(): string {
				return '5.6.51';
			}

			/**
			 * InnoDB enabled.
			 *
			 * @return bool
			 */
			public function is_innodb_supported(): bool {
				return true;
			}
		};

		$failing_plugin = new Plugin(
			$this->plugin_file,
			'https://example.org/wp-content/plugins/mahan-clinic-booking/',
			new VersionedInstallChecker( $unsupported_probe )
		);

		$this->expectException( WPDieException::class );
		$failing_plugin->handle_activation();
	}

	/**
	 * Verifies deactivation stops routes and unhooks runtime callbacks while preserving all scheduling data.
	 */
	public function test_deactivation_stops_routes_and_preserves_scheduling_data(): void {
		global $wpdb;

		$temp_table = $wpdb->prefix . 'mc_doctor_slots_test_preserve';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only temporary table name derived from $wpdb->prefix.
		$wpdb->query(
			"CREATE TEMPORARY TABLE {$temp_table} (
				slot_id BINARY(16) NOT NULL PRIMARY KEY,
				state VARCHAR(32) NOT NULL
			) ENGINE=InnoDB"
		);
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$temp_table} (slot_id, state) VALUES (%s, %s)",
				str_repeat( "\x01", 16 ),
				'booked'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		update_option( VersionedInstallChecker::SCHEMA_VERSION_OPTION, 1, false );

		$previous_server = $GLOBALS['wp_rest_server'] ?? null;

		try {
			$active     = true;
			$guard      = new CapabilityGuard();
			$registry   = new RouteRegistry(
				$guard,
				static function () use ( &$active ): bool {
					return $active;
				}
			);
			$test_route = '/lifecycle-probe';
			$registry->add_admin_route(
				$test_route,
				'GET',
				static function (): array {
					return [ 'ok' => true ];
				}
			);

			$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
			wp_set_current_user( $admin_id );

			$server                    = new WP_REST_Server();
			$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to isolate WP_REST_Server in test.
			$this->register_routes_on_rest_api_init( $registry, $server );

			$response_before = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . $test_route ) );
			$this->assertSame( 200, $response_before->get_status() );

			// Deactivate the real plugin shell and verify registered routes stop while scheduling data remains intact.
			$plugin = mahan_clinic_booking_plugin();
			$plugin->register();
			$this->assertNotFalse( has_action( 'rest_api_init', [ $plugin->routes(), 'register_routes' ] ) );
			$this->register_routes_on_rest_api_init( $plugin->routes(), $server );

			$active = false;
			$plugin->handle_deactivation();

			$this->assertFalse( $plugin->lifecycle()->is_active() );
			$this->assertFalse( $plugin->hooks()->is_registered() );
			$this->assertFalse( has_action( 'rest_api_init', [ $plugin->routes(), 'register_routes' ] ) );
			$this->assertFalse( has_action( 'wp_enqueue_scripts', [ $plugin->assets(), 'register_public_assets' ] ) );
			$this->assertFalse( has_action( 'admin_enqueue_scripts', [ $plugin->assets(), 'register_admin_assets' ] ) );

			// Existing registered routes (both isolated and real plugin routes) must now be blocked (503).
			$response_after = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . $test_route ) );
			$this->assertSame( 503, $response_after->get_status() );
			$plugin_services_after = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/services' ) );
			$this->assertSame( 503, $plugin_services_after->get_status() );

			// A fresh REST server after deactivation registers zero plugin routes.
			$fresh_server              = new WP_REST_Server();
			$GLOBALS['wp_rest_server'] = $fresh_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to isolate WP_REST_Server in test.
			$this->register_routes_on_rest_api_init( $registry, $fresh_server );
			$this->register_routes_on_rest_api_init( $plugin->routes(), $fresh_server );
			foreach ( array_keys( $fresh_server->get_routes() ) as $route ) {
				$this->assertNotSame( 0, strpos( $route, '/' . RouteRegistry::REST_NAMESPACE ) );
			}

			// All scheduling data and options remain untouched.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only temporary table name derived from $wpdb->prefix.
			$preserved_state = $wpdb->get_var( "SELECT state FROM {$temp_table} LIMIT 1" );
			$this->assertSame( 'booked', $preserved_state );
			$this->assertSame( 1, (int) get_option( VersionedInstallChecker::SCHEMA_VERSION_OPTION ) );
		} finally {
			$GLOBALS['wp_rest_server'] = $previous_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WP_REST_Server after test isolation.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only temporary table name derived from $wpdb->prefix.
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$temp_table}" );
			delete_option( VersionedInstallChecker::SCHEMA_VERSION_OPTION );
		}
	}

	/**
	 * Verifies capability route guard denies anonymous, subscriber, and editor users and allows manage_options.
	 */
	public function test_capability_guard_denies_unauthorized_and_allows_manage_options(): void {
		$guard    = new CapabilityGuard();
		$registry = new RouteRegistry(
			$guard,
			static function (): bool {
				return true;
			}
		);
		$registry->add_admin_route(
			'/admin-guard-check',
			'GET',
			static function (): array {
				return [ 'authorized' => true ];
			}
		);

		$previous_server           = $GLOBALS['wp_rest_server'] ?? null;
		$server                    = new WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to isolate WP_REST_Server in test.
		$this->register_routes_on_rest_api_init( $registry, $server );

		try {
			// 1. Anonymous user -> 401.
			wp_set_current_user( 0 );
			$this->assertFalse( $guard->can_manage() );
			$anon_response = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin-guard-check' ) );
			$this->assertSame( 401, $anon_response->get_status() );

			// 2. Subscriber -> 403.
			$subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
			wp_set_current_user( $subscriber_id );
			$this->assertFalse( $guard->can_manage() );
			$this->assertFalse( $guard->can_manage( $subscriber_id ) );
			$sub_response = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin-guard-check' ) );
			$this->assertSame( 403, $sub_response->get_status() );

			// 3. Editor -> 403.
			$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
			wp_set_current_user( $editor_id );
			$this->assertFalse( $guard->can_manage() );
			$editor_response = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin-guard-check' ) );
			$this->assertSame( 403, $editor_response->get_status() );

			// 4. Administrator -> 200.
			$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
			wp_set_current_user( $admin_id );
			$this->assertTrue( $guard->can_manage() );
			$this->assertTrue( $guard->can_manage( $admin_id ) );
			$guard->assert_admin_access();

			$admin_response = $server->dispatch( new WP_REST_Request( 'GET', '/' . RouteRegistry::REST_NAMESPACE . '/admin-guard-check' ) );
			$this->assertSame( 200, $admin_response->get_status() );

			// 5. assert_admin_access() terminates unauthorized user via wp_die().
			wp_set_current_user( $subscriber_id );
			$this->expectException( WPDieException::class );
			$guard->assert_admin_access();
		} finally {
			$GLOBALS['wp_rest_server'] = $previous_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WP_REST_Server after test isolation.
		}
	}

	/**
	 * Verifies asset skeleton registers built handles without enqueuing them on ordinary requests.
	 */
	public function test_asset_skeleton_registers_built_handles_without_auto_enqueue(): void {
		$temp_root = sys_get_temp_dir() . '/mc-assets-test-' . uniqid( '', true );
		$build_dir = $temp_root . '/assets/build';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		mkdir( $build_dir, 0777, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $build_dir . '/public.js', 'console.log("ok");' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $build_dir . '/public.asset.php', "<?php return [ 'dependencies' => [ 'wp-element' ], 'version' => 'abc123' ];\n" );

		$previous_server = $GLOBALS['wp_rest_server'] ?? null;

		try {
			$assets = new AssetRegistry(
				$temp_root,
				'https://example.org/wp-content/plugins/mahan-clinic-booking',
				'0.1.0',
				static function (): bool {
					return true;
				}
			);

			$assets->register_public_assets();

			$this->assertTrue( wp_script_is( AssetRegistry::PUBLIC_SCRIPT_HANDLE, 'registered' ) );
			$this->assertFalse( wp_script_is( AssetRegistry::PUBLIC_SCRIPT_HANDLE, 'enqueued' ) );
		} finally {
			wp_deregister_script( AssetRegistry::PUBLIC_SCRIPT_HANDLE );
			if ( file_exists( $build_dir . '/public.asset.php' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $build_dir . '/public.asset.php' );
			}
			if ( file_exists( $build_dir . '/public.js' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $build_dir . '/public.js' );
			}
			if ( is_dir( $build_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $build_dir );
			}
			if ( is_dir( $temp_root . '/assets' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $temp_root . '/assets' );
			}
			if ( is_dir( $temp_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $temp_root );
			}
		}
	}

	/**
	 * Verifies uninstall boundary refuses execution without WP_UNINSTALL_PLUGIN.
	 */
	public function test_uninstall_boundary_refuses_outside_uninstall_context(): void {
		$this->assertFalse( Uninstaller::can_uninstall() );
		$this->expectException( InstallationException::class );
		Uninstaller::uninstall();
	}

	/**
	 * Registers routes on an isolated WP_REST_Server inside rest_api_init.
	 *
	 * @param RouteRegistry  $registry Route registry under test.
	 * @param WP_REST_Server $server   Isolated REST server instance.
	 * @return void
	 */
	private function register_routes_on_rest_api_init( RouteRegistry $registry, WP_REST_Server $server ): void {
		$callback = [ $registry, 'register_routes' ];
		add_action( 'rest_api_init', $callback );

		try {
			do_action( 'rest_api_init', $server );
		} finally {
			remove_action( 'rest_api_init', $callback );
		}
	}
}
