<?php
/**
 * WordPress $wpdb-backed database compatibility probe.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

/**
 * Inspects database server version and InnoDB support using WordPress $wpdb.
 */
final class WpdbDatabaseCompatibilityProbe implements DatabaseCompatibilityProbeInterface {

	/**
	 * WordPress database abstraction object or compatible stub.
	 *
	 * @var object|null
	 */
	private ?object $wpdb;

	/**
	 * Constructor.
	 *
	 * @param object|null $wpdb Optional wpdb instance; defaults to global $wpdb when null.
	 */
	public function __construct( ?object $wpdb = null ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Returns the database server version string from SELECT VERSION().
	 *
	 * @return string
	 * @throws InstallationException When $wpdb is unavailable or version cannot be queried.
	 */
	public function server_version(): string {
		$wpdb = $this->resolve_wpdb();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation preflight verifies the live database server version.
		$version = $wpdb->get_var( 'SELECT VERSION()' );
		if ( ! is_string( $version ) || '' === trim( $version ) ) {
			throw new InstallationException( 'Unable to determine database server version.' );
		}

		return trim( $version );
	}

	/**
	 * Checks whether InnoDB is enabled (YES or DEFAULT) on the database server.
	 *
	 * @return bool
	 * @throws InstallationException When $wpdb is unavailable.
	 */
	public function is_innodb_supported(): bool {
		$wpdb = $this->resolve_wpdb();

		if ( method_exists( $wpdb, 'prepare' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation preflight verifies InnoDB storage engine availability.
			$support = $wpdb->get_var( $wpdb->prepare( 'SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = %s', 'InnoDB' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation preflight verifies InnoDB storage engine availability.
			$support = $wpdb->get_var( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'" );
		}

		if ( ! is_string( $support ) ) {
			return false;
		}

		return in_array( strtoupper( trim( $support ) ), [ 'YES', 'DEFAULT' ], true );
	}

	/**
	 * Resolves the active $wpdb object.
	 *
	 * @return object
	 * @throws InstallationException When no $wpdb connection is available.
	 */
	private function resolve_wpdb(): object {
		$wpdb = $this->wpdb ?? ( $GLOBALS['wpdb'] ?? null );

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			throw new InstallationException( 'WordPress database connection is unavailable during install checks.' );
		}

		return $wpdb;
	}
}
