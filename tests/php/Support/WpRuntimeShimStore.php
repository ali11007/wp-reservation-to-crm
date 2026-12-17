<?php
/**
 * Shared state store for process-isolated WordPress runtime shims in unit tests.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Support;

/**
 * Holds mutable WordPress user, capability, URL, timezone, and transient state for isolated unit tests.
 */
final class WpRuntimeShimStore {

	/**
	 * Whether a WordPress user is currently logged in.
	 *
	 * @var bool
	 */
	public static bool $logged_in = false;

	/**
	 * Current WordPress user ID.
	 *
	 * @var int
	 */
	public static int $current_user_id = 0;

	/**
	 * Current user's manage_options capability flag.
	 *
	 * @var bool
	 */
	public static bool $can_manage_options = false;

	/**
	 * Configured WordPress home URL.
	 *
	 * @var string
	 */
	public static string $home_url = 'https://clinic.example';

	/**
	 * Configured WordPress site URL.
	 *
	 * @var string
	 */
	public static string $site_url = 'https://clinic.example';

	/**
	 * Configured WordPress IANA timezone string.
	 *
	 * @var string
	 */
	public static string $timezone_string = 'Asia/Tehran';

	/**
	 * In-memory transient values keyed by transient name.
	 *
	 * @var array<string, mixed>
	 */
	public static array $transients = [];

	/**
	 * Resets all runtime shim globals and option store to clean defaults.
	 *
	 * @return void
	 */
	public static function reset(): void {
		WpOptionShimStore::reset();
		self::$logged_in          = false;
		self::$current_user_id    = 0;
		self::$can_manage_options = false;
		self::$home_url           = 'https://clinic.example';
		self::$site_url           = 'https://clinic.example';
		self::$timezone_string    = 'Asia/Tehran';
		self::$transients         = [];
	}
}
