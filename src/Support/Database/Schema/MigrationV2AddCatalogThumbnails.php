<?php
/**
 * Schema migration v2 adding nullable WordPress media attachment thumbnail_id columns to mc_doctors and mc_services.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Adds application-managed nullable thumbnail_id BIGINT UNSIGNED NULL columns idempotently for MySQL 5.7+ / MariaDB 10.3+.
 */
final class MigrationV2AddCatalogThumbnails implements SchemaMigrationInterface {

	/**
	 * Returns migration version 2.
	 *
	 * @return int
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * Returns migration description.
	 *
	 * @return string
	 */
	public function description(): string {
		return 'Add nullable thumbnail_id columns to mc_doctors and mc_services';
	}

	/**
	 * Returns deterministic SHA-256 checksum for this migration definition.
	 *
	 * @return string
	 */
	public function checksum(): string {
		return hash(
			'sha256',
			implode(
				"\n",
				[
					'mc_doctors:ADD COLUMN `thumbnail_id` BIGINT UNSIGNED NULL AFTER `is_active`',
					'mc_services:ADD COLUMN `thumbnail_id` BIGINT UNSIGNED NULL AFTER `is_active`',
				]
			)
		);
	}

	/**
	 * Adds nullable thumbnail_id columns idempotently to mc_doctors and mc_services.
	 *
	 * @param SchemaMigrationContext $context Migration execution context.
	 * @return void
	 */
	public function up( SchemaMigrationContext $context ): void {
		$connection   = $context->connection();
		$introspector = $context->introspector();

		foreach ( [ 'mc_doctors', 'mc_services' ] as $suffix ) {
			$table = $context->table( $suffix );
			if ( ! $introspector->has_column( $table, 'thumbnail_id' ) ) {
				$connection->query(
					"ALTER TABLE `{$table}` ADD COLUMN `thumbnail_id` BIGINT UNSIGNED NULL AFTER `is_active`"
				);
			}
		}
	}
}
