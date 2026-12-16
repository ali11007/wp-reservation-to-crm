<?php
/**
 * InstallCheckInterface adapter delegating plugin activation schema installation to SchemaMigrator.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use Throwable;

/**
 * Wraps SchemaMigrator so VersionedInstallChecker / activation fails safely with InstallationException on DB errors.
 */
final class SchemaInstallCheck implements InstallCheckInterface {

	/**
	 * Schema migrator runner.
	 *
	 * @var SchemaMigrator
	 */
	private SchemaMigrator $migrator;

	/**
	 * Constructor.
	 *
	 * @param SchemaMigrator $migrator Schema migrator instance.
	 */
	public function __construct( SchemaMigrator $migrator ) {
		$this->migrator = $migrator;
	}

	/**
	 * Returns check identifier.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'schema_installer';
	}

	/**
	 * Runs preflight and idempotent schema migration, translating SchemaMigrationException into InstallationException.
	 *
	 * @return void
	 * @throws InstallationException When preflight or schema migration fails.
	 */
	public function check(): void {
		try {
			$this->migrator->migrate();
		} catch ( SchemaMigrationException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new InstallationException(
				$exception->getMessage(),
				0,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		} catch ( Throwable $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static safe message; escaped at WP boundary.
			throw new InstallationException(
				'Schema installation failed due to a database error.',
				0,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
