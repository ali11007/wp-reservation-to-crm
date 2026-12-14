<?php
/**
 * Unit tests for LifecycleManager, Uninstaller, CapabilityGuard, and RouteRegistry.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\Lifecycle\Uninstaller;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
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
}
