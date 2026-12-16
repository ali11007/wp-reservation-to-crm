<?php
/**
 * WordPress hook registration coordinator for clean activation and deactivation.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

/**
 * Tracks plugin-owned WordPress action hooks so they can be registered and cleanly removed on deactivation.
 */
final class HookRegistry {

	/**
	 * Registered hook specifications.
	 *
	 * @var array<int, array{hook:string,callback:callable,priority:int,accepted_args:int}>
	 */
	private array $actions = [];

	/**
	 * Whether hooks are currently attached to WordPress.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Adds an action specification to the registry.
	 *
	 * @param string   $hook_name     WordPress action hook name.
	 * @param callable $callback      Callback to invoke.
	 * @param int      $priority      Hook priority.
	 * @param int      $accepted_args Number of accepted arguments.
	 * @return void
	 */
	public function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$spec = [
			'hook'          => $hook_name,
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
		];

		$this->actions[] = $spec;

		if ( $this->registered && function_exists( 'add_action' ) ) {
			add_action( $hook_name, $callback, $priority, $accepted_args );
		}
	}

	/**
	 * Attaches all configured action hooks to WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			if ( [] === $this->actions || ! function_exists( 'has_action' ) ) {
				return;
			}

			$first = $this->actions[0];
			if ( false !== has_action( $first['hook'], $first['callback'] ) ) {
				return;
			}

			$this->registered = false;
		}

		if ( function_exists( 'add_action' ) ) {
			foreach ( $this->actions as $spec ) {
				add_action(
					$spec['hook'],
					$spec['callback'],
					$spec['priority'],
					$spec['accepted_args']
				);
			}
		}

		$this->registered = true;
	}

	/**
	 * Detaches all configured action hooks from WordPress.
	 *
	 * @return void
	 */
	public function unregister(): void {
		if ( ! $this->registered ) {
			return;
		}

		if ( function_exists( 'remove_action' ) ) {
			foreach ( $this->actions as $spec ) {
				remove_action(
					$spec['hook'],
					$spec['callback'],
					$spec['priority']
				);
			}
		}

		$this->registered = false;
	}

	/**
	 * Returns whether hooks are currently attached.
	 *
	 * @return bool
	 */
	public function is_registered(): bool {
		return $this->registered;
	}

	/**
	 * Returns the list of hook names managed by this registry.
	 *
	 * @return string[]
	 */
	public function hook_names(): array {
		return array_values(
			array_unique(
				array_map(
					static function ( array $spec ): string {
						return $spec['hook'];
					},
					$this->actions
				)
			)
		);
	}
}
