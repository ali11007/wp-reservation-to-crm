<?php
/**
 * Versioned installation and environment compatibility checks executed on activation.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

/**
 * Validates PHP version, database server baseline, InnoDB support, schema option sanity, and delegated versioned install checks.
 */
final class VersionedInstallChecker implements InstallCheckInterface {

	/**
	 * Minimum supported PHP version.
	 *
	 * @var string
	 */
	public const MIN_PHP_VERSION = '7.4.0';

	/**
	 * Minimum supported MySQL version.
	 *
	 * @var string
	 */
	public const MIN_MYSQL_VERSION = '5.7.0';

	/**
	 * Minimum supported MariaDB version.
	 *
	 * @var string
	 */
	public const MIN_MARIADB_VERSION = '10.3.0';

	/**
	 * Option name storing the installed schema version integer.
	 *
	 * @var string
	 */
	public const SCHEMA_VERSION_OPTION = 'mc_schema_version';

	/**
	 * Database compatibility probe.
	 *
	 * @var DatabaseCompatibilityProbeInterface|null
	 */
	private ?DatabaseCompatibilityProbeInterface $db_probe;

	/**
	 * Delegated versioned install checks.
	 *
	 * @var InstallCheckInterface[]
	 */
	private array $delegated_checks;

	/**
	 * PHP version string under test.
	 *
	 * @var string
	 */
	private string $php_version;

	/**
	 * Callable reading the stored schema version option (returns mixed).
	 *
	 * @var callable|null
	 */
	private $schema_version_reader;

	/**
	 * Optional maximum supported schema version for downgrade prevention.
	 *
	 * @var int|null
	 */
	private ?int $max_supported_schema_version;

	/**
	 * Constructor.
	 *
	 * @param DatabaseCompatibilityProbeInterface|null $db_probe                     Database server probe.
	 * @param InstallCheckInterface[]                  $delegated_checks             Additional versioned install checks.
	 * @param string|null                              $php_version                  PHP version override (defaults to PHP_VERSION).
	 * @param callable|null                            $schema_version_reader        Optional reader returning stored mc_schema_version or false.
	 * @param int|null                                 $max_supported_schema_version Optional max schema version to guard against downgrades.
	 */
	public function __construct(
		?DatabaseCompatibilityProbeInterface $db_probe = null,
		array $delegated_checks = [],
		?string $php_version = null,
		?callable $schema_version_reader = null,
		?int $max_supported_schema_version = null
	) {
		$this->db_probe                     = $db_probe;
		$this->delegated_checks             = $delegated_checks;
		$this->php_version                  = $php_version ?? PHP_VERSION;
		$this->schema_version_reader        = $schema_version_reader;
		$this->max_supported_schema_version = $max_supported_schema_version;
	}

	/**
	 * Returns the identifier of this install checker.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'versioned_install_checker';
	}

	/**
	 * Executes compatibility and versioned install checks without modifying scheduling data.
	 *
	 * @return void
	 * @throws InstallationException When any compatibility or versioned install check fails.
	 */
	public function check(): void {
		$this->assert_php_version();
		$this->assert_database_compatibility();
		$this->assert_schema_version_boundary();

		foreach ( $this->delegated_checks as $delegated_check ) {
			if ( $delegated_check instanceof InstallCheckInterface ) {
				$delegated_check->check();
			}
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'mahan_clinic_booking_versioned_install_check', $this );
		}
	}

	/**
	 * Checks whether a database server version string satisfies MySQL 5.7+ or MariaDB 10.3+.
	 *
	 * @param string $version_string Database server version returned by SELECT VERSION().
	 * @return bool
	 */
	public static function is_supported_server_version( string $version_string ): bool {
		if ( ! preg_match( '/^(\d+)\.(\d+)\.(\d+)/', trim( $version_string ), $matches ) ) {
			return false;
		}

		$numeric_version = sprintf( '%d.%d.%d', (int) $matches[1], (int) $matches[2], (int) $matches[3] );

		if ( false !== stripos( $version_string, 'mariadb' ) ) {
			return version_compare( $numeric_version, self::MIN_MARIADB_VERSION, '>=' );
		}

		return version_compare( $numeric_version, self::MIN_MYSQL_VERSION, '>=' );
	}

	/**
	 * Validates the minimum PHP runtime version.
	 *
	 * @return void
	 * @throws InstallationException When PHP version is below minimum.
	 */
	private function assert_php_version(): void {
		if ( version_compare( $this->php_version, self::MIN_PHP_VERSION, '<' ) ) {
			throw new InstallationException(
				sprintf(
					'Mahan Clinic Booking requires PHP %s or higher (detected %s).',
					self::MIN_PHP_VERSION, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at WordPress output boundary.
					$this->php_version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at WordPress output boundary.
				)
			);
		}
	}

	/**
	 * Validates database server version and InnoDB availability when a probe or $wpdb is present.
	 *
	 * @return void
	 * @throws InstallationException When server version or InnoDB is unsupported.
	 */
	private function assert_database_compatibility(): void {
		$probe = $this->resolve_database_probe();
		if ( null === $probe ) {
			return;
		}

		$version = $probe->server_version();
		if ( ! self::is_supported_server_version( $version ) ) {
			throw new InstallationException(
				sprintf(
					'Mahan Clinic Booking requires MySQL %s+ or MariaDB %s+ (detected %s).',
					self::MIN_MYSQL_VERSION, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at WordPress output boundary.
					self::MIN_MARIADB_VERSION, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at WordPress output boundary.
					$version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at WordPress output boundary.
				)
			);
		}

		if ( ! $probe->is_innodb_supported() ) {
			throw new InstallationException(
				'Mahan Clinic Booking requires the InnoDB storage engine to be enabled.'
			);
		}
	}

	/**
	 * Validates the stored mc_schema_version option without writing to it.
	 *
	 * @return void
	 * @throws InstallationException When stored schema version is malformed or newer than supported.
	 */
	private function assert_schema_version_boundary(): void {
		$stored = $this->read_stored_schema_version();
		if ( false === $stored || null === $stored ) {
			return;
		}

		if ( is_bool( $stored ) || ( ! is_int( $stored ) && ! ( is_string( $stored ) && ctype_digit( $stored ) ) ) ) {
			throw new InstallationException( 'Stored mc_schema_version option must be a non-negative integer.' );
		}

		$version_int = (int) $stored;
		if ( $version_int < 0 ) {
			throw new InstallationException( 'Stored mc_schema_version option cannot be negative.' );
		}

		if ( null !== $this->max_supported_schema_version && $version_int > $this->max_supported_schema_version ) {
			throw new InstallationException(
				sprintf(
					'Stored schema version (%d) is newer than supported version (%d).',
					$version_int, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer value escaped at WordPress output boundary.
					$this->max_supported_schema_version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer value escaped at WordPress output boundary.
				)
			);
		}
	}

	/**
	 * Resolves the database probe to use, falling back to WordPress $wpdb if loaded.
	 *
	 * @return DatabaseCompatibilityProbeInterface|null
	 */
	private function resolve_database_probe(): ?DatabaseCompatibilityProbeInterface {
		if ( null !== $this->db_probe ) {
			return $this->db_probe;
		}

		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
			return new WpdbDatabaseCompatibilityProbe( $GLOBALS['wpdb'] );
		}

		return null;
	}

	/**
	 * Reads the stored schema version option in read-only mode.
	 *
	 * @return mixed
	 */
	private function read_stored_schema_version() {
		if ( null !== $this->schema_version_reader ) {
			return ( $this->schema_version_reader )();
		}

		if ( function_exists( 'get_option' ) ) {
			return get_option( self::SCHEMA_VERSION_OPTION, false );
		}

		return false;
	}
}
