<?php
/**
 * Immutable summary report returned by SchemaMigrator::migrate().
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Reports applied/skipped migration versions, current schema version, and validated utf8mb4 collation.
 */
final class MigrationReport {

	/**
	 * Versions applied during this run.
	 *
	 * @var int[]
	 */
	private array $applied_versions;

	/**
	 * Versions already recorded in the ledger and skipped idempotently.
	 *
	 * @var int[]
	 */
	private array $skipped_versions;

	/**
	 * Resulting schema version stored in mc_schema_version.
	 *
	 * @var int
	 */
	private int $current_version;

	/**
	 * Validated utf8mb4 collation used during the run.
	 *
	 * @var string
	 */
	private string $collation;

	/**
	 * Constructor.
	 *
	 * @param int[]  $applied_versions Versions applied in this run.
	 * @param int[]  $skipped_versions Versions already applied and skipped.
	 * @param int    $current_version  Resulting schema version.
	 * @param string $collation        Validated utf8mb4 collation.
	 */
	public function __construct(
		array $applied_versions,
		array $skipped_versions,
		int $current_version,
		string $collation
	) {
		$this->applied_versions = $applied_versions;
		$this->skipped_versions = $skipped_versions;
		$this->current_version  = $current_version;
		$this->collation        = $collation;
	}

	/**
	 * Returns migration versions applied in this run.
	 *
	 * @return int[]
	 */
	public function applied_versions(): array {
		return $this->applied_versions;
	}

	/**
	 * Returns migration versions skipped as already applied.
	 *
	 * @return int[]
	 */
	public function skipped_versions(): array {
		return $this->skipped_versions;
	}

	/**
	 * Returns the resulting schema version.
	 *
	 * @return int
	 */
	public function current_version(): int {
		return $this->current_version;
	}

	/**
	 * Returns the validated utf8mb4 collation.
	 *
	 * @return string
	 */
	public function collation(): string {
		return $this->collation;
	}
}
