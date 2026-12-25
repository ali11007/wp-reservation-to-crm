<?php
/**
 * Explicit schema installer and checksummed migration ledger runner (DB / ADR-002 / ADR-016).
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\WpdbDatabaseConnection;
use MahanClinic\Booking\Support\NonSecretConfig;
use Throwable;

/**
 * Runs preflight checks, verifies historical migration checksums, applies idempotent upgrades, and updates mc_schema_version.
 */
final class SchemaMigrator {

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration for table prefix and option names.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * Schema-version option persistence store.
	 *
	 * @var SchemaVersionOptionStoreInterface
	 */
	private SchemaVersionOptionStoreInterface $option_store;

	/**
	 * Database compatibility and existing-table preflight checker.
	 *
	 * @var SchemaPreflight
	 */
	private SchemaPreflight $preflight;

	/**
	 * Ordered migrations keyed by positive integer version.
	 *
	 * @var array<int, SchemaMigrationInterface>
	 */
	private array $migrations = [];

	/**
	 * Optional preferred utf8mb4 collation (e.g. $wpdb->collate).
	 *
	 * @var string|null
	 */
	private ?string $preferred_collation;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface   $connection          Active database connection.
	 * @param NonSecretConfig|null                   $config              Non-secret plugin config.
	 * @param SchemaVersionOptionStoreInterface|null $option_store      Schema version option store.
	 * @param SchemaPreflight|null                   $preflight           Database preflight checker.
	 * @param SchemaMigrationInterface[]|null        $migrations          Ordered migration definitions (defaults to V1 baseline).
	 * @param string|null                            $preferred_collation Optional utf8mb4 collation override.
	 * @throws InvalidArgumentException When migrations list is empty, duplicated, or malformed.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		?NonSecretConfig $config = null,
		?SchemaVersionOptionStoreInterface $option_store = null,
		?SchemaPreflight $preflight = null,
		?array $migrations = null,
		?string $preferred_collation = null
	) {
		$this->connection          = $connection;
		$this->config              = $config ?? new NonSecretConfig();
		$this->option_store        = $option_store ?? new WpOptionSchemaVersionStore();
		$this->preflight           = $preflight ?? new SchemaPreflight();
		$this->preferred_collation = $preferred_collation;

		$list = $migrations ?? [
			new MigrationV1Baseline(),
			new MigrationV2AddCatalogThumbnails(),
		];
		if ( [] === $list ) {
			throw new InvalidArgumentException( 'At least one schema migration must be registered.' );
		}

		foreach ( $list as $migration ) {
			if ( ! $migration instanceof SchemaMigrationInterface ) {
				throw new InvalidArgumentException( 'Every registered migration must implement SchemaMigrationInterface.' );
			}

			$version  = $migration->version();
			$checksum = $migration->checksum();

			if ( $version < 1 ) {
				throw new InvalidArgumentException( 'Migration version must be at least 1.' );
			}

			if ( isset( $this->migrations[ $version ] ) ) {
				throw new InvalidArgumentException( 'Duplicate schema migration version registered.' );
			}

			if ( 64 !== strlen( $checksum ) || ! ctype_xdigit( $checksum ) ) {
				throw new InvalidArgumentException( 'Migration checksum must be a 64-character SHA-256 hex digest.' );
			}

			$this->migrations[ $version ] = $migration;
		}

		ksort( $this->migrations, SORT_NUMERIC );
	}

	/**
	 * Convenience factory backed by WordPress $wpdb and WordPress options.
	 *
	 * @param object|null                     $wpdb       Optional $wpdb instance.
	 * @param SchemaMigrationInterface[]|null $migrations Optional migration list override.
	 * @return self
	 */
	public static function from_wpdb( ?object $wpdb = null, ?array $migrations = null ): self {
		$resolved = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		$prefix   = ( is_object( $resolved ) && property_exists( $resolved, 'prefix' ) && is_string( $resolved->prefix ) )
			? $resolved->prefix
			: null;
		$collate  = ( is_object( $resolved ) && property_exists( $resolved, 'collate' ) && is_string( $resolved->collate ) && '' !== $resolved->collate )
			? $resolved->collate
			: null;

		return new self(
			new WpdbDatabaseConnection( $resolved ),
			new NonSecretConfig( null, null, $prefix ),
			new WpOptionSchemaVersionStore(),
			new SchemaPreflight(),
			$migrations,
			$collate
		);
	}

	/**
	 * Executes preflight checks, validates migration ledger checksums, and applies pending migrations idempotently.
	 *
	 * A failed migration never advances mc_schema_migrations or mc_schema_version, allowing safe corrected reruns.
	 *
	 * @return MigrationReport
	 * @throws SchemaMigrationException  When preflight, ledger verification, or upgrade fails.
	 * @throws ChecksumMismatchException When a recorded migration checksum mismatches.
	 */
	public function migrate(): MigrationReport {
		$max_registered_version = (int) max( array_keys( $this->migrations ) );
		$stored_option_version  = $this->option_store->get_version();

		if ( $stored_option_version > $max_registered_version ) {
			throw new SchemaMigrationException(
				sprintf(
					'Schema downgrade refused: stored mc_schema_version (%d) is newer than supported schema version (%d).',
					$stored_option_version, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer values in internal exception.
					$max_registered_version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer values in internal exception.
				)
			);
		}

		$collation = $this->preflight->verify_and_resolve_collation(
			$this->connection,
			$this->config,
			$this->preferred_collation
		);

		$context = new SchemaMigrationContext( $this->connection, $this->config, $collation );
		$this->ensure_ledger_table( $context );

		$ledger_rows        = $this->read_ledger( $context );
		$max_ledger_version = 0;

		foreach ( $ledger_rows as $version => $recorded_checksum ) {
			if ( ! isset( $this->migrations[ $version ] ) ) {
				throw new SchemaMigrationException(
					sprintf(
						'Migration ledger contains unknown schema version (%d) not present in plugin migrations.',
						$version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer value in internal exception.
					)
				);
			}

			$expected_checksum = strtolower( $this->migrations[ $version ]->checksum() );
			if ( ! Crypto::equals( $expected_checksum, strtolower( $recorded_checksum ) ) ) {
				throw new ChecksumMismatchException(
					sprintf(
						'Migration checksum mismatch detected for schema version %d.',
						$version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer value in internal exception.
					)
				);
			}

			if ( $version > $max_ledger_version ) {
				$max_ledger_version = $version;
			}
		}

		if ( $stored_option_version > $max_ledger_version ) {
			throw new SchemaMigrationException(
				sprintf(
					'Inconsistent schema state: mc_schema_version (%d) exceeds recorded ledger version (%d).',
					$stored_option_version, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer values.
					$max_ledger_version // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer values.
				)
			);
		}

		$applied_versions = [];
		$skipped_versions = [];
		$current_version  = $max_ledger_version;

		foreach ( $this->migrations as $version => $migration ) {
			if ( isset( $ledger_rows[ $version ] ) ) {
				$skipped_versions[] = $version;
				continue;
			}

			try {
				$migration->up( $context );
			} catch ( SchemaMigrationException $exception ) {
				throw $exception;
			} catch ( Throwable $exception ) {
				throw new SchemaMigrationException(
					sprintf(
						'Schema migration version %d failed: %s',
						$version, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message.
						$exception->getMessage() // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message.
					),
					0,
					$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
				);
			}

			$this->record_ledger_entry( $context, $version, strtolower( $migration->checksum() ) );
			$this->option_store->set_version( $version );

			$applied_versions[] = $version;
			$current_version    = max( $current_version, $version );
		}

		if ( $stored_option_version < $current_version ) {
			$this->option_store->set_version( $current_version );
		}

		return new MigrationReport(
			$applied_versions,
			$skipped_versions,
			$current_version,
			$collation
		);
	}

	/**
	 * Reads all applied migration rows from mc_schema_migrations keyed by version integer.
	 *
	 * @param SchemaMigrationContext $context Migration context.
	 * @return array<int, string> Map of version => lowercase SHA-256 checksum.
	 */
	public function read_ledger( SchemaMigrationContext $context ): array {
		$ledger_table = $context->table( 'mc_schema_migrations' );
		$rows         = $this->connection->get_rows(
			"SELECT version, checksum FROM `{$ledger_table}` ORDER BY version ASC"
		);

		$ledger = [];
		foreach ( $rows as $raw_row ) {
			$row     = array_change_key_case( $raw_row, CASE_LOWER );
			$version = isset( $row['version'] ) ? (int) $row['version'] : 0;
			$sum     = isset( $row['checksum'] ) ? strtolower( trim( (string) $row['checksum'] ) ) : '';
			if ( $version > 0 ) {
				$ledger[ $version ] = $sum;
			}
		}

		return $ledger;
	}

	/**
	 * Ensures the mc_schema_migrations ledger table exists before inspecting historical upgrades.
	 *
	 * @param SchemaMigrationContext $context Migration context.
	 * @return void
	 */
	private function ensure_ledger_table( SchemaMigrationContext $context ): void {
		$ledger_table = $context->table( 'mc_schema_migrations' );
		if ( $context->introspector()->has_table( $ledger_table ) ) {
			return;
		}

		$definitions = MigrationV1Baseline::canonical_table_definitions();
		$sql         = str_replace(
			[ '{table}', '{charset_collate}' ],
			[ $ledger_table, $context->charset_collate_clause() ],
			$definitions['mc_schema_migrations']
		);

		$this->connection->query( $sql );
	}

	/**
	 * Inserts an immutable ledger record for a successfully completed migration version.
	 *
	 * @param SchemaMigrationContext $context  Migration context.
	 * @param int                    $version  Applied migration version.
	 * @param string                 $checksum 64-char SHA-256 hex checksum.
	 * @return void
	 */
	private function record_ledger_entry( SchemaMigrationContext $context, int $version, string $checksum ): void {
		$ledger_table = $context->table( 'mc_schema_migrations' );
		$this->connection->execute(
			"INSERT INTO `{$ledger_table}` (`version`, `applied_at`, `checksum`) VALUES (?, UTC_TIMESTAMP(6), ?)",
			[ $version, $checksum ]
		);
	}
}
