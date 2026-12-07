<?php
/**
 * Explicit, idempotent schema migration contract.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Represents one ordered, checksummed, idempotent schema migration (never relying on dbDelta()).
 */
interface SchemaMigrationInterface {

	/**
	 * Monotonic positive integer migration version.
	 *
	 * @return int
	 */
	public function version(): int;

	/**
	 * Short human-readable migration description.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * Deterministic 64-character lowercase SHA-256 checksum of this migration's canonical schema definition.
	 *
	 * @return string
	 */
	public function checksum(): string;

	/**
	 * Executes the idempotent schema upgrade steps.
	 *
	 * @param SchemaMigrationContext $context Migration execution context.
	 * @return void
	 */
	public function up( SchemaMigrationContext $context ): void;
}
