<?php
/**
 * REST route registry enforcing capability guards, lifecycle state, and zero-route default exposure.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Registers explicitly added controller routes on rest_api_init only while the plugin is active.
 */
final class RouteRegistry {

	/**
	 * Plugin REST namespace matching api-design.md (/wp-json/mahan-clinic/v1/).
	 *
	 * @var string
	 */
	public const REST_NAMESPACE = 'mahan-clinic/v1';

	/**
	 * Capability guard applied to all administrative routes.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Predicate returning true when plugin routes are active.
	 *
	 * @var callable
	 */
	private $active_check;

	/**
	 * Registered route definitions. Empty until controllers are attached.
	 *
	 * @var RouteDefinition[]
	 */
	private array $routes = [];

	/**
	 * Optional lazy route registrar callback invoked on first active register_routes().
	 *
	 * @var callable|null
	 */
	private $lazy_registrar;

	/**
	 * Whether the lazy registrar has completed route registration.
	 *
	 * @var bool
	 */
	private bool $lazy_loaded = false;

	/**
	 * Constructor.
	 *
	 * @param CapabilityGuard $capability_guard Capability guard for admin routes.
	 * @param callable        $active_check     Callable returning bool indicating active plugin state.
	 * @param callable|null   $lazy_registrar   Optional lazy registrar callback receiving RouteRegistry.
	 */
	public function __construct(
		CapabilityGuard $capability_guard,
		callable $active_check,
		?callable $lazy_registrar = null
	) {
		$this->capability_guard = $capability_guard;
		$this->active_check     = $active_check;
		$this->lazy_registrar   = $lazy_registrar;
	}

	/**
	 * Registers an administrative route always guarded by manage_options and active lifecycle state.
	 *
	 * @param string               $route            Route path relative to REST_NAMESPACE.
	 * @param string|string[]      $methods          HTTP method(s).
	 * @param callable             $callback         Controller callback.
	 * @param callable|null        $extra_permission Optional additional permission callback after capability guard.
	 * @param array<string, mixed> $args             Optional REST arg schema.
	 * @return void
	 */
	public function add_admin_route(
		string $route,
		$methods,
		callable $callback,
		?callable $extra_permission = null,
		array $args = []
	): void {
		$guard        = $this->capability_guard;
		$active_check = $this->active_check;

		$permission_callback = static function ( $request = null ) use ( $guard, $active_check, $extra_permission ) {
			$authorized = $guard->authorize_admin_rest_request( $active_check );
			if ( true !== $authorized ) {
				return $authorized;
			}

			if ( null !== $extra_permission ) {
				return $extra_permission( $request );
			}

			return true;
		};

		$this->routes[] = new RouteDefinition(
			$route,
			$methods,
			$callback,
			$permission_callback,
			$args,
			true
		);
	}

	/**
	 * Registers a public route guarded by active lifecycle state and an explicit controller permission callback.
	 *
	 * @param string               $route               Route path relative to REST_NAMESPACE.
	 * @param string|string[]      $methods             HTTP method(s).
	 * @param callable             $callback            Controller callback.
	 * @param callable             $permission_callback Explicit controller permission callback.
	 * @param array<string, mixed> $args                Optional REST arg schema.
	 * @return void
	 */
	public function add_public_route(
		string $route,
		$methods,
		callable $callback,
		callable $permission_callback,
		array $args = []
	): void {
		$active_check = $this->active_check;

		$wrapped_permission = static function ( $request = null ) use ( $active_check, $permission_callback ) {
			if ( ! (bool) $active_check() ) {
				$message = function_exists( '__' )
					? (string) __( 'Booking service is inactive.', 'mahan-clinic-booking' )
					: 'Booking service is inactive.';

				if ( class_exists( '\\WP_Error' ) ) {
					return new \WP_Error( 'mc_plugin_inactive', $message, [ 'status' => 503 ] );
				}

				return false;
			}

			return $permission_callback( $request );
		};

		$this->routes[] = new RouteDefinition(
			$route,
			$methods,
			$callback,
			$wrapped_permission,
			$args,
			false
		);
	}

	/**
	 * Invokes the optional lazy registrar once while the plugin is active.
	 *
	 * @return void
	 */
	public function ensure_routes_loaded(): void {
		if ( $this->lazy_loaded || null === $this->lazy_registrar ) {
			return;
		}

		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		$result = ( $this->lazy_registrar )( $this );
		if ( false !== $result ) {
			$this->lazy_loaded = true;
		}
	}

	/**
	 * Registers configured routes with WordPress REST API on rest_api_init when active.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		$this->ensure_routes_loaded();

		if ( [] === $this->routes || ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		foreach ( $this->routes as $definition ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$definition->route(),
				[
					'methods'             => $definition->methods(),
					'callback'            => $definition->callback(),
					'permission_callback' => $definition->permission_callback(),
					'args'                => $definition->args(),
				]
			);
		}
	}

	/**
	 * Returns all queued route definitions.
	 *
	 * @return RouteDefinition[]
	 */
	public function get_routes(): array {
		return $this->routes;
	}
}
