<?php
/**
 * Bounded maintenance job purging expired 30-day diagnostic incident records.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;

/**
 * Purges expired redacted incident logs in bounded batches without touching customer or booking tables.
 */
final class IncidentPurgeMaintenanceJob implements MaintenanceJobInterface {

	/**
	 * Daily recurrence interval in seconds.
	 *
	 * @var int
	 */
	private const DAILY_SECONDS = 86400;

	/**
	 * Redacted incident logger.
	 *
	 * @var IncidentLogger
	 */
	private IncidentLogger $logger;

	/**
	 * Bounded batch limit per pass.
	 *
	 * @var int
	 */
	private int $batch_limit;

	/**
	 * Clock callable returning current UTC DateTimeImmutable.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param IncidentLogger $logger      Redacted incident logger.
	 * @param int            $batch_limit Bounded purge batch size (>= 1).
	 * @param callable|null  $clock       Optional UTC DateTimeImmutable provider.
	 * @throws InvalidArgumentException When batch_limit is less than 1.
	 */
	public function __construct(
		IncidentLogger $logger,
		int $batch_limit = MaintenanceJobRegistry::DEFAULT_BATCH_LIMIT,
		?callable $clock = null
	) {
		if ( $batch_limit < 1 ) {
			throw new InvalidArgumentException( 'Incident purge batch limit must be at least 1.' );
		}

		$this->logger      = $logger;
		$this->batch_limit = $batch_limit;
		$this->clock       = $clock ?? static function (): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		};
	}

	/**
	 * Returns the cron hook name.
	 *
	 * @return string
	 */
	public function hook_name(): string {
		return MaintenanceJobRegistry::HOOK_INCIDENT_PURGE;
	}

	/**
	 * Returns the schedule identifier.
	 *
	 * @return string
	 */
	public function schedule_name(): string {
		return 'daily';
	}

	/**
	 * Returns the recurrence interval in seconds.
	 *
	 * @return int
	 */
	public function interval_seconds(): int {
		return self::DAILY_SECONDS;
	}

	/**
	 * Returns the human-readable schedule label.
	 *
	 * @return string
	 */
	public function schedule_display_name(): string {
		return 'Once Daily';
	}

	/**
	 * Returns the default bounded batch limit.
	 *
	 * @return int
	 */
	public function batch_limit(): int {
		return $this->batch_limit;
	}

	/**
	 * Executes one bounded, idempotent purge pass for expired 30-day incident records.
	 *
	 * @param int $batch_limit Effective batch size limit.
	 * @return MaintenanceRunResult
	 */
	public function run( int $batch_limit ): MaintenanceRunResult {
		$started_at  = $this->now_utc();
		$purged      = $this->logger->purge_expired_incidents( $batch_limit );
		$finished_at = $this->now_utc();

		return MaintenanceRunResult::completed(
			$this->hook_name(),
			$purged,
			$batch_limit,
			$started_at,
			$finished_at,
			[
				'purged_incidents' => $purged,
			]
		);
	}

	/**
	 * Resolves current UTC DateTimeImmutable.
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
