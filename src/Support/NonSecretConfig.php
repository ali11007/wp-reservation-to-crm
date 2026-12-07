<?php
/**
 * Non-secret plugin configuration and storage-identifier accessors.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

use InvalidArgumentException;

/**
 * Provides typed read access to non-secret options, timeouts, protocol constants, and table names.
 */
final class NonSecretConfig {

	/**
	 * WordPress option storing the integer schema version.
	 *
	 * @var string
	 */
	public const OPTION_SCHEMA_VERSION = 'mc_schema_version';

	/**
	 * WordPress option storing the configurable Didar HTTP timeout in seconds.
	 *
	 * @var string
	 */
	public const OPTION_DIDAR_TIMEOUT_SECONDS = 'mc_didar_timeout_seconds';

	/**
	 * WordPress option indicating scheduling maintenance mode (used during timezone migration).
	 *
	 * @var string
	 */
	public const OPTION_MAINTENANCE_MODE = 'mc_scheduling_maintenance_mode';

	/**
	 * Default per-request Didar HTTP operation timeout (ADR-015).
	 *
	 * @var int
	 */
	public const DEFAULT_DIDAR_TIMEOUT_SECONDS = 15;

	/**
	 * Minimum and maximum allowed Didar HTTP timeout values in seconds.
	 *
	 * @var int
	 */
	public const MIN_DIDAR_TIMEOUT_SECONDS = 1;

	/**
	 * Maximum allowed Didar HTTP timeout value in seconds.
	 *
	 * @var int
	 */
	public const MAX_DIDAR_TIMEOUT_SECONDS = 60;

	/**
	 * Authoritative visitor hold lease duration in minutes (BR-009/HOLD).
	 *
	 * @var int
	 */
	public const HOLD_DURATION_MINUTES = 10;

	/**
	 * Authoritative booking commit lease duration in seconds (ADR-017/HOLD).
	 *
	 * @var int
	 */
	public const COMMIT_LEASE_SECONDS = 120;

	/**
	 * Public/admin availability horizon in clinic-local calendar dates (today + 29).
	 *
	 * @var int
	 */
	public const HORIZON_LOCAL_DAYS = 30;

	/**
	 * Idle expiration window for private calendar drafts in days (ADR-019/CAL).
	 *
	 * @var int
	 */
	public const DRAFT_IDLE_EXPIRY_DAYS = 7;

	/**
	 * Retention period for redacted failure incident logs in days (SEC-008).
	 *
	 * @var int
	 */
	public const INCIDENT_LOG_RETENTION_DAYS = 30;

	/**
	 * Allowlisted non-secret plugin option keys.
	 *
	 * @var string[]
	 */
	private const ALLOWED_OPTIONS = [
		self::OPTION_SCHEMA_VERSION,
		self::OPTION_DIDAR_TIMEOUT_SECONDS,
		self::OPTION_MAINTENANCE_MODE,
	];

	/**
	 * Allowlisted plugin custom-table suffixes (without $wpdb->prefix).
	 *
	 * @var string[]
	 */
	private const ALLOWED_TABLES = [
		'mc_doctors',
		'mc_services',
		'mc_service_doctors',
		'mc_scheduling_settings',
		'mc_booking_terms_settings',
		'mc_calendar_revisions',
		'mc_doctor_slots',
		'mc_hold_contexts',
		'mc_slot_holds',
		'mc_calendar_drafts',
		'mc_booked_tombstones',
		'mc_didar_settings',
		'mc_didar_field_map',
		'mc_schema_migrations',
	];

	/**
	 * Optional option-reader callable: (string $option, mixed $default): mixed.
	 *
	 * @var callable|null
	 */
	private $option_reader;

	/**
	 * Optional timezone-string reader callable: (): string.
	 *
	 * @var callable|null
	 */
	private $timezone_reader;

	/**
	 * Database table prefix (defaults to $wpdb->prefix or 'wp_').
	 *
	 * @var string
	 */
	private string $table_prefix;

	/**
	 * Constructor.
	 *
	 * @param callable|null $option_reader   Optional option reader override for unit testing.
	 * @param callable|null $timezone_reader Optional WordPress timezone string reader override.
	 * @param string|null   $table_prefix    Optional table prefix override (defaults to $wpdb->prefix or 'wp_').
	 */
	public function __construct(
		?callable $option_reader = null,
		?callable $timezone_reader = null,
		?string $table_prefix = null
	) {
		$this->option_reader   = $option_reader;
		$this->timezone_reader = $timezone_reader;

		if ( null !== $table_prefix ) {
			$this->table_prefix = $table_prefix;
		} elseif ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && isset( $GLOBALS['wpdb']->prefix ) && is_string( $GLOBALS['wpdb']->prefix ) ) {
			$this->table_prefix = $GLOBALS['wpdb']->prefix;
		} else {
			$this->table_prefix = 'wp_';
		}
	}

	/**
	 * Reads an allowlisted non-secret plugin option, rejecting any non-allowlisted or secret key.
	 *
	 * @param string $option_name   Allowlisted non-secret option name.
	 * @param mixed  $default_value Default value if unset.
	 * @return mixed
	 * @throws InvalidArgumentException When the requested option is not in the non-secret allowlist.
	 */
	public function get_option( string $option_name, $default_value = null ) {
		if ( ! in_array( $option_name, self::ALLOWED_OPTIONS, true ) ) {
			throw new InvalidArgumentException( 'Option is not in the non-secret configuration allowlist.' );
		}

		if ( null !== $this->option_reader ) {
			return ( $this->option_reader )( $option_name, $default_value );
		}

		if ( function_exists( 'get_option' ) ) {
			return get_option( $option_name, $default_value );
		}

		return $default_value;
	}

	/**
	 * Returns the current non-negative integer schema version (0 when uninstalled).
	 *
	 * @return int
	 */
	public function schema_version(): int {
		$raw = $this->get_option( self::OPTION_SCHEMA_VERSION, 0 );

		if ( is_int( $raw ) ) {
			return $raw >= 0 ? $raw : 0;
		}

		if ( is_string( $raw ) && ctype_digit( $raw ) ) {
			return (int) $raw;
		}

		return 0;
	}

	/**
	 * Returns the validated per-request Didar HTTP timeout in seconds (defaults to 15).
	 *
	 * @return int
	 */
	public function didar_timeout_seconds(): int {
		$raw = $this->get_option( self::OPTION_DIDAR_TIMEOUT_SECONDS, self::DEFAULT_DIDAR_TIMEOUT_SECONDS );

		if ( is_int( $raw ) ) {
			$seconds = $raw;
		} elseif ( is_string( $raw ) && ctype_digit( $raw ) ) {
			$seconds = (int) $raw;
		} else {
			return self::DEFAULT_DIDAR_TIMEOUT_SECONDS;
		}

		if ( $seconds < self::MIN_DIDAR_TIMEOUT_SECONDS || $seconds > self::MAX_DIDAR_TIMEOUT_SECONDS ) {
			return self::DEFAULT_DIDAR_TIMEOUT_SECONDS;
		}

		return $seconds;
	}

	/**
	 * Returns whether scheduling maintenance mode is enabled.
	 *
	 * @return bool
	 */
	public function is_maintenance_mode(): bool {
		return (bool) $this->get_option( self::OPTION_MAINTENANCE_MODE, false );
	}

	/**
	 * Reads the authoritative WordPress site timezone string without falling back to PHP/OS timezone.
	 *
	 * @return string Raw wp_timezone_string() value (may be empty if unconfigured).
	 */
	public function wp_timezone_string(): string {
		if ( null !== $this->timezone_reader ) {
			return trim( (string) ( $this->timezone_reader )() );
		}

		if ( function_exists( 'wp_timezone_string' ) ) {
			return trim( (string) wp_timezone_string() );
		}

		return '';
	}

	/**
	 * Returns the prefixed database table name for an allowlisted plugin table suffix.
	 *
	 * @param string $table_suffix Unprefixed plugin table name (e.g. 'mc_doctor_slots').
	 * @return string Prefixed table name.
	 * @throws InvalidArgumentException When table_suffix is not an allowlisted plugin table.
	 */
	public function table_name( string $table_suffix ): string {
		if ( ! in_array( $table_suffix, self::ALLOWED_TABLES, true ) ) {
			throw new InvalidArgumentException( 'Unknown plugin table suffix.' );
		}

		return $this->table_prefix . $table_suffix;
	}

	/**
	 * Returns the list of allowlisted plugin table suffixes.
	 *
	 * @return string[]
	 */
	public static function allowed_table_suffixes(): array {
		return self::ALLOWED_TABLES;
	}
}
