<?php
/**
 * Storage contract for the integer mc_schema_version WordPress option.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Abstracts reading and non-autoloaded persistence of mc_schema_version.
 */
interface SchemaVersionOptionStoreInterface {

	/**
	 * Reads the current stored schema version (0 when unset).
	 *
	 * @return int
	 * @throws SchemaMigrationException When stored option value is malformed.
	 */
	public function get_version(): int;

	/**
	 * Persists the integer schema version without autoloading.
	 *
	 * @param int $version Non-negative schema version.
	 * @return void
	 */
	public function set_version( int $version ): void;
}
