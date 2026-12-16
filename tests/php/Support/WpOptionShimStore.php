<?php
/**
 * In-memory option storage backing isolated unit-test shims for WordPress option functions.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Support;

/**
 * Stores simulated WordPress options and autoload flags for process-isolated tests.
 */
final class WpOptionShimStore {

	/**
	 * Option values keyed by option name.
	 *
	 * @var array<string, mixed>
	 */
	public static array $values = [];

	/**
	 * Option autoload flags keyed by option name.
	 *
	 * @var array<string, bool>
	 */
	public static array $autoload = [];

	/**
	 * Resets stored test options.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$values   = [];
		self::$autoload = [];
	}
}
