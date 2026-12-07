<?php
/**
 * Main plugin kernel wiring bootstrap, lifecycle, hooks, capability guards, routes, and assets.
 *
 * @package MahanClinic\Booking
 */

declare( strict_types=1 );

namespace MahanClinic\Booking;

use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;

/**
 * Safe plugin bootstrap and lifecycle shell with zero side effects on ordinary requests.
 */
final class Plugin {

	/**
	 * Plugin semantic version.
	 *
	 * @var string
	 */
	public const VERSION = '0.1.0';

	/**
	 * Plugin text domain.
	 *
	 * @var string
	 */
	public const TEXT_DOMAIN = 'mahan-clinic-booking';

	/**
	 * Absolute path to the main plugin file.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Absolute path to the plugin root directory.
	 *
	 * @var string
	 */
	private string $plugin_dir;

	/**
	 * Plugin root URL.
	 *
	 * @var string
	 */
	private string $plugin_url;

	/**
	 * Lifecycle manager.
	 *
	 * @var LifecycleManager
	 */
	private LifecycleManager $lifecycle;

	/**
	 * Hook registry.
	 *
	 * @var HookRegistry
	 */
	private HookRegistry $hooks;

	/**
	 * Capability guard.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Route registry.
	 *
	 * @var RouteRegistry
	 */
	private RouteRegistry $routes;

	/**
	 * Asset registration skeleton.
	 *
	 * @var AssetRegistry
	 */
	private AssetRegistry $assets;

	/**
	 * Whether WordPress lifecycle activation/deactivation hooks have been attached.
	 *
	 * @var bool
	 */
	private bool $lifecycle_hooks_registered = false;

	/**
	 * Constructor.
	 *
	 * @param string                     $plugin_file     Absolute path to main plugin entry file.
	 * @param string|null                $plugin_url      Optional plugin URL override.
	 * @param InstallCheckInterface|null $install_checker Optional versioned install check override.
	 */
	public function __construct(
		string $plugin_file,
		?string $plugin_url = null,
		?InstallCheckInterface $install_checker = null
	) {
		$this->plugin_file = $plugin_file;
		$this->plugin_dir  = rtrim( str_replace( '\\', '/', dirname( $plugin_file ) ), '/' );
		$this->plugin_url  = null !== $plugin_url
			? rtrim( $plugin_url, '/' )
			: ( function_exists( 'plugin_dir_url' ) ? rtrim( plugin_dir_url( $plugin_file ), '/' ) : '' );

		$this->hooks            = new HookRegistry();
		$checker                = $install_checker ?? new VersionedInstallChecker();
		$this->lifecycle        = new LifecycleManager( $checker, $this->hooks );
		$this->capability_guard = new CapabilityGuard();

		$active_check = function (): bool {
			return $this->lifecycle->is_active();
		};

		$this->routes = new RouteRegistry( $this->capability_guard, $active_check );
		$this->assets = new AssetRegistry(
			$this->plugin_dir,
			$this->plugin_url,
			self::VERSION,
			$active_check
		);

		$this->define_hooks();
	}

	/**
	 * Attaches WordPress runtime hooks and activation/deactivation hooks without DB writes or side effects.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_lifecycle_hooks();
		$this->hooks->register();
	}

	/**
	 * WordPress activation hook handler delegating strictly to versioned install checks.
	 *
	 * @return void
	 * @throws InstallationException When activation checks fail outside WordPress wp_die() context.
	 */
	public function handle_activation(): void {
		try {
			$this->lifecycle->activate();
		} catch ( InstallationException $exception ) {
			if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
				deactivate_plugins( plugin_basename( $this->plugin_file ) );
			}

			if ( function_exists( 'wp_die' ) ) {
				$message = function_exists( 'esc_html' )
					? esc_html( $exception->getMessage() )
					: htmlspecialchars( $exception->getMessage(), ENT_QUOTES, 'UTF-8' );
				$title   = function_exists( 'esc_html' )
					? esc_html__( 'Plugin Activation Failed', 'mahan-clinic-booking' )
					: 'Plugin Activation Failed';

				wp_die(
					$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $message is escaped above.
					$title, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $title is escaped above.
					[ 'back_link' => true ]
				);
			}

			throw $exception;
		}
	}

	/**
	 * WordPress deactivation hook handler stopping routes while preserving all scheduling data.
	 *
	 * @return void
	 */
	public function handle_deactivation(): void {
		$this->lifecycle->deactivate();
	}

	/**
	 * Loads plugin translations on init when active.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		if ( ! $this->lifecycle->is_active() || ! function_exists( 'load_plugin_textdomain' ) || ! function_exists( 'plugin_basename' ) ) {
			return;
		}

		load_plugin_textdomain(
			self::TEXT_DOMAIN,
			false,
			dirname( plugin_basename( $this->plugin_file ) ) . '/languages'
		);
	}

	/**
	 * Returns the lifecycle manager.
	 *
	 * @return LifecycleManager
	 */
	public function lifecycle(): LifecycleManager {
		return $this->lifecycle;
	}

	/**
	 * Returns the hook registry.
	 *
	 * @return HookRegistry
	 */
	public function hooks(): HookRegistry {
		return $this->hooks;
	}

	/**
	 * Returns the capability guard.
	 *
	 * @return CapabilityGuard
	 */
	public function capability_guard(): CapabilityGuard {
		return $this->capability_guard;
	}

	/**
	 * Returns the REST route registry.
	 *
	 * @return RouteRegistry
	 */
	public function routes(): RouteRegistry {
		return $this->routes;
	}

	/**
	 * Returns the asset registration skeleton.
	 *
	 * @return AssetRegistry
	 */
	public function assets(): AssetRegistry {
		return $this->assets;
	}

	/**
	 * Populates runtime action hooks without attaching them until register() runs.
	 *
	 * @return void
	 */
	private function define_hooks(): void {
		$this->hooks->add_action( 'init', [ $this, 'load_textdomain' ] );
		$this->hooks->add_action( 'rest_api_init', [ $this->routes, 'register_routes' ] );
		$this->hooks->add_action( 'wp_enqueue_scripts', [ $this->assets, 'register_public_assets' ] );
		$this->hooks->add_action( 'admin_enqueue_scripts', [ $this->assets, 'register_admin_assets' ] );
	}

	/**
	 * Registers WordPress activation and deactivation callbacks once.
	 *
	 * @return void
	 */
	private function register_lifecycle_hooks(): void {
		if ( $this->lifecycle_hooks_registered ) {
			return;
		}

		if ( function_exists( 'register_activation_hook' ) ) {
			register_activation_hook( $this->plugin_file, [ $this, 'handle_activation' ] );
		}

		if ( function_exists( 'register_deactivation_hook' ) ) {
			register_deactivation_hook( $this->plugin_file, [ $this, 'handle_deactivation' ] );
		}

		$this->lifecycle_hooks_registered = true;
	}
}
