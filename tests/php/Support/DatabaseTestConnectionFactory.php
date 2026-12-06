<?php
/**
 * Independent database connection factory for integration and concurrency tests.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Support;

use mysqli;
use RuntimeException;

/**
 * Opens independent mysqli connections configured for InnoDB and UTC session policy.
 */
final class DatabaseTestConnectionFactory {

	/**
	 * Reads database connection configuration from environment variables.
	 *
	 * @return array{host:string,port:int,name:string,user:string,password:string}
	 * @throws RuntimeException When required database configuration is missing.
	 */
	public static function config_from_env(): array {
		$host     = self::env_value( 'MC_DB_HOST', '127.0.0.1' );
		$port     = (int) self::env_value( 'MC_DB_PORT', '3306' );
		$name     = self::env_value( 'MC_DB_NAME', '' );
		$user     = self::env_value( 'MC_DB_USER', '' );
		$password = self::env_value( 'MC_DB_PASSWORD', '' );

		if ( '' === $name || '' === $user ) {
			throw new RuntimeException(
				'Integration database environment variables MC_DB_NAME and MC_DB_USER must be configured.'
			);
		}

		return [
			'host'     => $host,
			'port'     => $port,
			'name'     => $name,
			'user'     => $user,
			'password' => $password,
		];
	}

	/**
	 * Opens one independent database connection with utf8mb4 and verified UTC session timezone.
	 *
	 * @return mysqli
	 * @throws RuntimeException When connection, charset, or UTC session setup fails.
	 */
	public static function open_connection(): mysqli {
		$config = self::config_from_env();

		mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );

		$conn = new mysqli(
			$config['host'],
			$config['user'],
			$config['password'],
			$config['name'],
			$config['port']
		);

		$conn->set_charset( 'utf8mb4' );
		$conn->query( "SET time_zone = '+00:00'" );

		$result = $conn->query( 'SELECT @@session.time_zone AS tz' );
		$row    = $result ? $result->fetch_assoc() : null;
		if ( ! is_array( $row ) || '+00:00' !== ( $row['tz'] ?? null ) ) {
			$conn->close();
			throw new RuntimeException( 'Failed to verify UTC database session timezone (+00:00).' );
		}

		return $conn;
	}

	/**
	 * Opens two independent database connections for concurrency barrier tests.
	 *
	 * @return array{0:mysqli,1:mysqli}
	 * @throws RuntimeException When connections share a server connection ID.
	 */
	public static function open_pair(): array {
		$first  = self::open_connection();
		$second = self::open_connection();

		if ( self::connection_id( $first ) === self::connection_id( $second ) ) {
			$first->close();
			$second->close();
			throw new RuntimeException( 'Expected two independent database connections with distinct CONNECTION_ID().' );
		}

		return [ $first, $second ];
	}

	/**
	 * Returns the MySQL/MariaDB CONNECTION_ID() for a connection.
	 *
	 * @param mysqli $conn Active connection.
	 * @return int
	 * @throws RuntimeException When connection ID cannot be queried.
	 */
	public static function connection_id( mysqli $conn ): int {
		$result = $conn->query( 'SELECT CONNECTION_ID() AS id' );
		$row    = $result ? $result->fetch_assoc() : null;
		if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
			throw new RuntimeException( 'Unable to query CONNECTION_ID().' );
		}

		return (int) $row['id'];
	}

	/**
	 * Checks whether a database server version string meets the MySQL 5.7+ or MariaDB 10.3+ baseline.
	 *
	 * @param string $version_string Value returned by SELECT VERSION().
	 * @return bool
	 */
	public static function is_supported_server_version( string $version_string ): bool {
		if ( ! preg_match( '/^(\d+)\.(\d+)\.(\d+)/', $version_string, $matches ) ) {
			return false;
		}

		$numeric_version = sprintf( '%d.%d.%d', (int) $matches[1], (int) $matches[2], (int) $matches[3] );

		if ( false !== stripos( $version_string, 'mariadb' ) ) {
			return version_compare( $numeric_version, '10.3.0', '>=' );
		}

		return version_compare( $numeric_version, '5.7.0', '>=' );
	}

	/**
	 * Reads an environment variable with a default fallback.
	 *
	 * @param string $key     Environment variable name.
	 * @param string $fallback Fallback value when unset or empty.
	 * @return string
	 */
	private static function env_value( string $key, string $fallback ): string {
		$value = getenv( $key );
		if ( false === $value || '' === $value ) {
			return $fallback;
		}

		return $value;
	}
}
