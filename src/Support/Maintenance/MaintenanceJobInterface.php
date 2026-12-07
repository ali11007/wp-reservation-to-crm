<?php
/**
 * Bounded, idempotent maintenance-job contract for operational cleanup and recovery.
 *
 * @package MahanClinic\Booking\Support\Maintenance
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Maintenance;

/**
 * Defines a recurring or manually triggered maintenance job independent of acquisition correctness.
 */
interface MaintenanceJobInterface {

	/**
	 * WordPress cron / action hook name for this maintenance job.
	 *
	 * @return string
	 */
	public function hook_name(): string;

	/**
	 * WordPress cron schedule identifier (e.g. 'daily', 'hourly', or plugin-defined schedule key).
	 *
	 * @return string
	 */
	public function schedule_name(): string;

	/**
	 * Recurrence interval in seconds (>= 60).
	 *
	 * @return int
	 */
	public function interval_seconds(): int;

	/**
	 * Human-readable schedule label for WordPress cron_schedules registration.
	 *
	 * @return string
	 */
	public function schedule_display_name(): string;

	/**
	 * Default bounded batch size for each job execution (>= 1).
	 *
	 * @return int
	 */
	public function batch_limit(): int;

	/**
	 * Executes one bounded, idempotent maintenance pass and returns a secret-free summary.
	 *
	 * @param int $batch_limit Effective batch size limit (>= 1).
	 * @return MaintenanceRunResult
	 */
	public function run( int $batch_limit ): MaintenanceRunResult;
}
