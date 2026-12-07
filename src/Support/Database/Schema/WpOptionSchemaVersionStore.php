<?php
/**
 * WordPress option-backed mc_schema_version store enforcing non-autoloaded persistence.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use InvalidArgumentException;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Reads and updates mc_schema_version via WordPress options (autoload=false) or injected test callbacks.
 */
final class WpOptionSchemaVersionStore implements SchemaVersionOptionStoreInterface {

	/**
	 * Optional option reader callable: (string $name, mixed $default): mixed.
	 *
	 * @var callable|null
	 */
	private $reader;

	/**
	 * Optional option writer callable: (string $name, int $value, bool $autoload): bool.
	 *
	 * @var callable|null
	 */
	private $writer;

	/**
	 * Constructor.
	 *
	 * @param callable|null $reader Optional option reader override.
	 * @param callable|null $writer Optional option writer override.
	 */
	public function __construct( ?callable $reader = null, ?callable $writer = null ) {
		$this->reader = $reader;
		$this->writer = $writer;
	}

	/**
	 * Reads and validates the stored mc_schema_version option (0 when unset).
	 *
	 * @return int
	 * @throws SchemaMigrationException When stored value is malformed or negative.
	 */
	public function get_version(): int {
		$raw = $this->read_option();
		if ( false === $raw || null === $raw ) {
			return 0;
		}

		if ( is_int( $raw ) ) {
			if ( $raw < 0 ) {
				throw new SchemaMigrationException( 'Stored mc_schema_version option cannot be negative.' );
			}

			return $raw;
		}

		if ( is_string( $raw ) && ctype_digit( $raw ) ) {
			return (int) $raw;
		}

		throw new SchemaMigrationException( 'Stored mc_schema_version option must be a non-negative integer.' );
	}

	/**
	 * Updates mc_schema_version with autoload explicitly disabled.
	 *
	 * @param int $version Non-negative schema version.
	 * @return void
	 * @throws InvalidArgumentException When version is negative.
	 * @throws SchemaMigrationException When option persistence fails.
	 */
	public function set_version( int $version ): void {
		if ( $version < 0 ) {
			throw new InvalidArgumentException( 'Schema version cannot be negative.' );
		}

		if ( null !== $this->writer ) {
			$ok = (bool) ( $this->writer )( NonSecretConfig::OPTION_SCHEMA_VERSION, $version, false );
			if ( ! $ok ) {
				throw new SchemaMigrationException( 'Failed to persist mc_schema_version option.' );
			}

			return;
		}

		if ( function_exists( 'update_option' ) ) {
			$current = $this->read_option();
			if ( (string) $current === (string) $version && false !== $current ) {
				return;
			}

			update_option( NonSecretConfig::OPTION_SCHEMA_VERSION, $version, false );

			return;
		}

		throw new SchemaMigrationException( 'WordPress option storage is unavailable for mc_schema_version.' );
	}

	/**
	 * Reads the raw option value.
	 *
	 * @return mixed
	 */
	private function read_option() {
		if ( null !== $this->reader ) {
			return ( $this->reader )( NonSecretConfig::OPTION_SCHEMA_VERSION, false );
		}

		if ( function_exists( 'get_option' ) ) {
			return get_option( NonSecretConfig::OPTION_SCHEMA_VERSION, false );
		}

		return false;
	}
}
