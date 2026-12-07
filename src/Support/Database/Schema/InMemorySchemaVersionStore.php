<?php
/**
 * In-memory mc_schema_version option store for deterministic unit testing.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use InvalidArgumentException;

/**
 * Tracks mc_schema_version in memory for unit tests.
 */
final class InMemorySchemaVersionStore implements SchemaVersionOptionStoreInterface {

	/**
	 * Current schema version integer.
	 *
	 * @var int
	 */
	private int $version;

	/**
	 * Constructor.
	 *
	 * @param int $initial_version Initial schema version (default 0).
	 * @throws InvalidArgumentException When initial_version is negative.
	 */
	public function __construct( int $initial_version = 0 ) {
		if ( $initial_version < 0 ) {
			throw new InvalidArgumentException( 'Schema version cannot be negative.' );
		}

		$this->version = $initial_version;
	}

	/**
	 * Returns the stored schema version.
	 *
	 * @return int
	 */
	public function get_version(): int {
		return $this->version;
	}

	/**
	 * Updates the stored schema version.
	 *
	 * @param int $version Non-negative schema version.
	 * @return void
	 * @throws InvalidArgumentException When version is negative.
	 */
	public function set_version( int $version ): void {
		if ( $version < 0 ) {
			throw new InvalidArgumentException( 'Schema version cannot be negative.' );
		}

		$this->version = $version;
	}
}
