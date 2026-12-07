<?php
/**
 * Immutable REST route definition value object.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Describes a controller-backed REST route pending registration on rest_api_init.
 */
final class RouteDefinition {

	/**
	 * Route path relative to the plugin REST namespace.
	 *
	 * @var string
	 */
	private string $route;

	/**
	 * Allowed HTTP methods (e.g. 'GET', 'POST', or an array of methods).
	 *
	 * @var string|string[]
	 */
	private $methods;

	/**
	 * Request handler callback.
	 *
	 * @var callable
	 */
	private $callback;

	/**
	 * Permission callback enforcing active-state and authorization rules.
	 *
	 * @var callable
	 */
	private $permission_callback;

	/**
	 * Endpoint argument schema.
	 *
	 * @var array<string, mixed>
	 */
	private array $args;

	/**
	 * Whether this route is an administrative route requiring manage_options.
	 *
	 * @var bool
	 */
	private bool $is_admin;

	/**
	 * Constructor.
	 *
	 * @param string               $route               Route path relative to namespace.
	 * @param string|string[]      $methods             HTTP method(s).
	 * @param callable             $callback            Controller callback.
	 * @param callable             $permission_callback Guard callback.
	 * @param array<string, mixed> $args                REST arg schema.
	 * @param bool                 $is_admin            Whether route requires admin capability.
	 */
	public function __construct(
		string $route,
		$methods,
		callable $callback,
		callable $permission_callback,
		array $args = [],
		bool $is_admin = false
	) {
		$this->route               = $route;
		$this->methods             = $methods;
		$this->callback            = $callback;
		$this->permission_callback = $permission_callback;
		$this->args                = $args;
		$this->is_admin            = $is_admin;
	}

	/**
	 * Returns the relative route path.
	 *
	 * @return string
	 */
	public function route(): string {
		return $this->route;
	}

	/**
	 * Returns the HTTP method(s).
	 *
	 * @return string|string[]
	 */
	public function methods() {
		return $this->methods;
	}

	/**
	 * Returns the route controller callback.
	 *
	 * @return callable
	 */
	public function callback(): callable {
		return $this->callback;
	}

	/**
	 * Returns the route permission callback.
	 *
	 * @return callable
	 */
	public function permission_callback(): callable {
		return $this->permission_callback;
	}

	/**
	 * Returns the REST argument definitions.
	 *
	 * @return array<string, mixed>
	 */
	public function args(): array {
		return $this->args;
	}

	/**
	 * Returns whether the route is administrative.
	 *
	 * @return bool
	 */
	public function is_admin(): bool {
		return $this->is_admin;
	}
}
