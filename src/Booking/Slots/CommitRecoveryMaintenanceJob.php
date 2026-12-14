<?php
/**
 * Bounded recurring maintenance job transitioning expired booking_in_progress commit leases to needs_review_locked (HOLD / IMP-025 / IMP-039).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;

/**
 * Executes bounded, idempotent commit-lease recovery independent of public booking rejection safety.
 */
final class CommitRecoveryMaintenanceJob implements MaintenanceJobInterface {

	/**
	 * Default schedule interval matching the 120-second commit lease window.
	 *
	 * @var int
	 */
	private const TWO_MINUTES_SECONDS = 120;

	/**
	 * Bounded cleanup & recovery domain service.
	 *
	 * @var BookingCleanupAndRecoveryService
	 */
	private BookingCleanupAndRecoveryService $service;

	/**
	 * Configured bounded batch limit per run (>= 1).
	 *
	 * @var int
	 */
	private int $batch_limit;

	/**
	 * UTC clock provider.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param BookingCleanupAndRecoveryService $service     Cleanup and recovery service.
	 * @param int                              $batch_limit Default bounded batch limit (>= 1).
	 * @param callable|null                    $clock       Optional UTC DateTimeImmutable provider.
	 * @throws InvalidArgumentException When batch_limit < 1.
	 */
	public function __construct(
		BookingCleanupAndRecoveryService $service,
		int $batch_limit = MaintenanceJobRegistry::DEFAULT_BATCH_LIMIT,
		?callable $clock = null
	) {
		if ( $batch_limit < 1 ) {
			throw new InvalidArgumentException( 'Commit recovery batch limit must be at least 1.' );
		}

		$this->service     = $service;
		$this->batch_limit = $batch_limit;
		$this->clock       = $clock ?? static function (): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		};
	}

	/**
	 * Returns canonical WordPress cron hook name.
	 *
	 * @return string
	 */
	public function hook_name(): string {
		return MaintenanceJobRegistry::HOOK_RECOVERY;
	}

	/**
	 * Returns plugin-defined schedule key.
	 *
	 * @return string
	 */
	public function schedule_name(): string {
		return 'mc_two_minutes';
	}

	/**
	 * Returns recurrence interval in seconds (120s).
	 *
	 * @return int
	 */
	public function interval_seconds(): int {
		return self::TWO_MINUTES_SECONDS;
	}

	/**
	 * Returns human-readable cron interval label.
	 *
	 * @return string
	 */
	public function schedule_display_name(): string {
		return 'Every 2 Minutes';
	}

	/**
	 * Returns default bounded batch limit.
	 *
	 * @return int
	 */
	public function batch_limit(): int {
		return $this->batch_limit;
	}

	/**
	 * Executes one bounded, idempotent commit-lease recovery pass reporting only safe counts.
	 *
	 * @param int $batch_limit Effective batch limit (>= 1).
	 * @return MaintenanceRunResult
	 */
	public function run( int $batch_limit ): MaintenanceRunResult {
		$started_at = $this->now_utc();
		$result     = $this->service->recover_expired_commit_leases( $batch_limit );

		return MaintenanceRunResult::completed(
			$this->hook_name(),
			$result->recovered_count(),
			$result->batch_limit(),
			$started_at,
			$result->executed_at_utc(),
			[
				'recovered_commit_leases' => $result->recovered_count(),
			],
			$result->has_more()
		);
	}

	/**
	 * Resolves current UTC DateTimeImmutable from clock provider.
	 *
	 * @return DateTimeImmutable
	 */
	private function now_utc(): DateTimeImmutable {
		$instant = ( $this->clock )();

		if ( $instant instanceof DateTimeImmutable ) {
			return $instant->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
