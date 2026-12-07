<?php
/**
 * Database server, InnoDB, utf8mb4 charset/collation, UTC session, and existing-table preflight guard.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Validates database environment compatibility before any DDL or migration ledger operation runs (DB / ADR-002 / ADR-016).
 */
final class SchemaPreflight {

	/**
	 * Default utf8mb4 collation when site collation is unspecified.
	 *
	 * @var string
	 */
	public const DEFAULT_UTF8MB4_COLLATION = 'utf8mb4_unicode_ci';

	/**
	 * UTC session guard.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Constructor.
	 *
	 * @param UtcSessionGuard|null $utc_guard Optional UTC session guard override.
	 */
	public function __construct( ?UtcSessionGuard $utc_guard = null ) {
		$this->utc_guard = $utc_guard ?? new UtcSessionGuard();
	}

	/**
	 * Runs full preflight verification and returns the validated utf8mb4 collation name.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection          Active queryable connection.
	 * @param NonSecretConfig                      $config              Non-secret plugin config.
	 * @param string|null                          $preferred_collation Optional WordPress/configured collation override.
	 * @return string Validated utf8mb4 collation name.
	 * @throws SchemaMigrationException When server version, InnoDB, utf8mb4, UTC session, or existing tables fail checks.
	 */
	public function verify_and_resolve_collation(
		QueryableDatabaseConnectionInterface $connection,
		NonSecretConfig $config,
		?string $preferred_collation = null
	): string {
		$this->verify_utc_session( $connection );
		$this->verify_server_version( $connection );
		$this->verify_innodb_support( $connection );
		$this->verify_utf8mb4_charset( $connection );

		$collation = $this->resolve_and_verify_collation( $connection, $preferred_collation );
		$this->verify_existing_plugin_tables( $connection, $config );

		return $collation;
	}

	/**
	 * Enforces UTC database session (+00:00) before migration ledger timestamps are written.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Database connection.
	 * @return void
	 * @throws SchemaMigrationException When UTC session cannot be enforced.
	 */
	private function verify_utc_session( QueryableDatabaseConnectionInterface $connection ): void {
		try {
			$this->utc_guard->ensure_utc_session( $connection );
		} catch ( UtcSessionException $exception ) {
			throw new SchemaMigrationException(
				'Schema installation refused: UTC database session (+00:00) could not be established.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}
	}

	/**
	 * Verifies MySQL 5.7+ or MariaDB 10.3+ server version.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Database connection.
	 * @return void
	 * @throws SchemaMigrationException When server version cannot be read or is below baseline.
	 */
	private function verify_server_version( QueryableDatabaseConnectionInterface $connection ): void {
		$version = $connection->get_var( 'SELECT VERSION()' );
		if ( ! is_string( $version ) || '' === trim( $version ) ) {
			throw new SchemaMigrationException( 'Schema installation refused: unable to determine database server version.' );
		}

		$trimmed = trim( $version );
		if ( ! VersionedInstallChecker::is_supported_server_version( $trimmed ) ) {
			throw new SchemaMigrationException(
				sprintf(
					'Schema installation refused: MySQL %s+ or MariaDB %s+ is required (detected %s).',
					VersionedInstallChecker::MIN_MYSQL_VERSION, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static constant.
					VersionedInstallChecker::MIN_MARIADB_VERSION, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static constant.
					$trimmed // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Server version string in internal exception.
				)
			);
		}
	}

	/**
	 * Verifies InnoDB storage engine is enabled (YES or DEFAULT).
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Database connection.
	 * @return void
	 * @throws SchemaMigrationException When InnoDB is unavailable or disabled.
	 */
	private function verify_innodb_support( QueryableDatabaseConnectionInterface $connection ): void {
		$support = $connection->get_var( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'" );
		if ( ! is_string( $support ) || ! in_array( strtoupper( trim( $support ) ), [ 'YES', 'DEFAULT' ], true ) ) {
			throw new SchemaMigrationException( 'Schema installation refused: InnoDB storage engine is required.' );
		}
	}

	/**
	 * Verifies utf8mb4 character set availability on the server.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Database connection.
	 * @return void
	 * @throws SchemaMigrationException When utf8mb4 charset is unavailable.
	 */
	private function verify_utf8mb4_charset( QueryableDatabaseConnectionInterface $connection ): void {
		$charset = $connection->get_var( "SELECT CHARACTER_SET_NAME FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = 'utf8mb4'" );
		if ( ! is_string( $charset ) || 'utf8mb4' !== strtolower( trim( $charset ) ) ) {
			throw new SchemaMigrationException( 'Schema installation refused: utf8mb4 character set is required.' );
		}
	}

	/**
	 * Resolves and verifies a safe utf8mb4 collation.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection          Database connection.
	 * @param string|null                          $preferred_collation Optional preferred collation.
	 * @return string Validated utf8mb4_* collation name.
	 * @throws SchemaMigrationException When preferred collation is non-utf8mb4, malformed, or unsupported.
	 */
	private function resolve_and_verify_collation(
		QueryableDatabaseConnectionInterface $connection,
		?string $preferred_collation
	): string {
		$candidate = null !== $preferred_collation ? trim( $preferred_collation ) : '';

		if ( '' === $candidate ) {
			$candidate = self::DEFAULT_UTF8MB4_COLLATION;
		}

		if ( 1 !== preg_match( '/^utf8mb4_[a-z0-9_]+$/i', $candidate ) ) {
			throw new SchemaMigrationException( 'Schema installation refused: plugin tables require a utf8mb4 collation.' );
		}

		$rows = $connection->get_rows(
			"SELECT COLLATION_NAME FROM information_schema.COLLATIONS WHERE CHARACTER_SET_NAME = 'utf8mb4' AND COLLATION_NAME = ?",
			[ $candidate ]
		);

		if ( [] === $rows ) {
			throw new SchemaMigrationException( 'Schema installation refused: configured utf8mb4 collation is unsupported by database server.' );
		}

		return $candidate;
	}

	/**
	 * Refuses upgrades if any pre-existing plugin custom table is non-InnoDB or non-utf8mb4.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Database connection.
	 * @param NonSecretConfig                      $config     Non-secret plugin config.
	 * @return void
	 * @throws SchemaMigrationException When an existing plugin table has a non-InnoDB engine or non-utf8mb4 collation.
	 */
	private function verify_existing_plugin_tables(
		QueryableDatabaseConnectionInterface $connection,
		NonSecretConfig $config
	): void {
		$introspector = new SchemaIntrospector( $connection );
		$tables       = $introspector->list_plugin_tables_metadata( $config );

		foreach ( $tables as $suffix => $meta ) {
			if ( 'InnoDB' !== strtoupper( $meta['engine'] ) && 'INNODB' !== strtoupper( $meta['engine'] ) ) {
				throw new SchemaMigrationException(
					sprintf(
						'Schema installation refused: existing table "%s" uses engine "%s" instead of InnoDB.',
						$suffix, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Allowlisted table suffix.
						$meta['engine'] // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Engine name in internal exception.
					)
				);
			}

			if ( 0 !== stripos( $meta['collation'], 'utf8mb4_' ) ) {
				throw new SchemaMigrationException(
					sprintf(
						'Schema installation refused: existing table "%s" uses collation "%s" instead of utf8mb4.',
						$suffix, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Allowlisted table suffix.
						$meta['collation'] // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collation name in internal exception.
					)
				);
			}
		}
	}
}
