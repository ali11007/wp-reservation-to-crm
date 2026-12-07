<?php
/**
 * Maintenance-job registration, cron scheduling, and bounded execution coordinator.
 *
 * @package MahanClinic\Booking\Support\Maintenance
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Maintenance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\HookRegistry;
use Throwable;

/**
 * Registers bounded maintenance jobs, manages WordPress cron schedules, and logs redacted failure incidents.
 */
final class MaintenanceJobRegistry {

	/**
	 * Canonical cleanup cron hook reserved in LifecycleManager and Uninstaller.
	 *
	 * @var string
	 */
	public const HOOK_CLEANUP = 'mahan_clinic_booking_cleanup';

	/**
	 * Canonical commit-recovery cron hook reserved in LifecycleManager and Uninstaller.
	 *
	 * @var string
	 */
	public const HOOK_RECOVERY = 'mahan_clinic_booking_recovery';

	/**
	 * Canonical 30-day incident log purge cron hook.
	 *
	 * @var string
	 */
	public const HOOK_INCIDENT_PURGE = 'mahan_clinic_booking_incident_purge';

	/**
	 * Default bounded batch limit per DB cleanup contract.
	 *
	 * @var int
	 */
	public const DEFAULT_BATCH_LIMIT = 100;

	/**
	 * Registered maintenance jobs keyed by hook_name.
	 *
	 * @var array<string, MaintenanceJobInterface>
	 */
	private array $jobs = [];

	/**
	 * Predicate returning true when the plugin lifecycle is active.
	 *
	 * @var callable
	 */
	private $active_check;

	/**
	 * Optional redacted incident logger for failure recording.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * Clock callable returning current UTC DateTimeImmutable.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Optional cron next-scheduled lookup callable: (string $hook): int|false.
	 *
	 * @var callable|null
	 */
	private $next_scheduled_fn;

	/**
	 * Optional cron event scheduler callable: (int $timestamp, string $recurrence, string $hook): bool.
	 *
	 * @var callable|null
	 */
	private $schedule_event_fn;

	/**
	 * Optional cron unscheduler callable: (string $hook): int|false|void.
	 *
	 * @var callable|null
	 */
	private $clear_scheduled_fn;

	/**
	 * Whether cron_schedules filter has been attached to WordPress.
	 *
	 * @var bool
	 */
	private bool $schedule_filter_attached = false;

	/**
	 * Constructor.
	 *
	 * @param callable            $active_check       Callable returning bool for active lifecycle state.
	 * @param IncidentLogger|null $incident_logger    Optional redacted incident logger.
	 * @param callable|null       $clock              Optional UTC DateTimeImmutable provider.
	 * @param callable|null       $next_scheduled_fn  Optional wp_next_scheduled override.
	 * @param callable|null       $schedule_event_fn  Optional wp_schedule_event override.
	 * @param callable|null       $clear_scheduled_fn Optional wp_clear_scheduled_hook override.
	 */
	public function __construct(
		callable $active_check,
		?IncidentLogger $incident_logger = null,
		?callable $clock = null,
		?callable $next_scheduled_fn = null,
		?callable $schedule_event_fn = null,
		?callable $clear_scheduled_fn = null
	) {
		$this->active_check       = $active_check;
		$this->incident_logger    = $incident_logger;
		$this->clock              = $clock ?? static function (): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		};
		$this->next_scheduled_fn  = $next_scheduled_fn;
		$this->schedule_event_fn  = $schedule_event_fn;
		$this->clear_scheduled_fn = $clear_scheduled_fn;
	}

	/**
	 * Registers a maintenance job definition after validating its hook, schedule, interval, and batch limit.
	 *
	 * @param MaintenanceJobInterface $job Maintenance job definition.
	 * @return void
	 * @throws InvalidArgumentException When metadata is invalid or hook is already registered.
	 */
	public function register_job( MaintenanceJobInterface $job ): void {
		$hook          = trim( $job->hook_name() );
		$schedule_name = trim( $job->schedule_name() );

		if ( '' === $hook ) {
			throw new InvalidArgumentException( 'Maintenance job hook name cannot be empty.' );
		}

		if ( '' === $schedule_name ) {
			throw new InvalidArgumentException( 'Maintenance job schedule name cannot be empty.' );
		}

		if ( $job->interval_seconds() < 60 ) {
			throw new InvalidArgumentException( 'Maintenance job interval must be at least 60 seconds.' );
		}

		if ( $job->batch_limit() < 1 ) {
			throw new InvalidArgumentException( 'Maintenance job batch limit must be at least 1.' );
		}

		if ( isset( $this->jobs[ $hook ] ) ) {
			throw new InvalidArgumentException( 'Duplicate maintenance job hook registration.' );
		}

		$this->jobs[ $hook ] = $job;
	}

	/**
	 * Returns a registered job by hook name, or null if absent.
	 *
	 * @param string $hook_name Job hook name.
	 * @return MaintenanceJobInterface|null
	 */
	public function get_job( string $hook_name ): ?MaintenanceJobInterface {
		return $this->jobs[ $hook_name ] ?? null;
	}

	/**
	 * Returns all registered maintenance jobs keyed by hook name.
	 *
	 * @return array<string, MaintenanceJobInterface>
	 */
	public function jobs(): array {
		return $this->jobs;
	}

	/**
	 * WordPress cron_schedules filter callback adding custom intervals declared by registered jobs.
	 *
	 * @param array<string, array{interval:int,display:string}> $schedules Existing schedules map.
	 * @return array<string, array{interval:int,display:string}>
	 */
	public function filter_cron_schedules( array $schedules ): array {
		foreach ( $this->jobs as $job ) {
			$key = trim( $job->schedule_name() );
			if ( '' === $key || isset( $schedules[ $key ] ) ) {
				continue;
			}

			$schedules[ $key ] = [
				'interval' => $job->interval_seconds(),
				'display'  => $job->schedule_display_name(),
			];
		}

		return $schedules;
	}

	/**
	 * Attaches registered maintenance job action callbacks to the provided HookRegistry and cron_schedules filter.
	 *
	 * @param HookRegistry $hooks Plugin hook registry.
	 * @return void
	 */
	public function attach_hooks( HookRegistry $hooks ): void {
		if ( ! $this->schedule_filter_attached && function_exists( 'add_filter' ) ) {
			// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Custom schedule intervals (>= 60s) are supplied dynamically by registered MaintenanceJobInterface definitions.
			add_filter( 'cron_schedules', [ $this, 'filter_cron_schedules' ] );
			$this->schedule_filter_attached = true;
		}

		foreach ( $this->jobs as $hook_name => $job ) {
			unset( $job );
			$hooks->add_action(
				$hook_name,
				function () use ( $hook_name ): void {
					$this->execute( $hook_name );
				}
			);
		}
	}

	/**
	 * Idempotently schedules recurring cron events when active, or clears them when inactive.
	 *
	 * @return void
	 */
	public function ensure_scheduled(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			$this->clear_scheduled();

			return;
		}

		$now_unix = $this->now_utc()->getTimestamp();

		foreach ( $this->jobs as $job ) {
			$hook = trim( $job->hook_name() );
			if ( false !== $this->is_next_scheduled( $hook ) ) {
				continue;
			}

			$this->schedule_event( $now_unix, trim( $job->schedule_name() ), $hook );
		}
	}

	/**
	 * Unschedules all registered maintenance hooks plus standard plugin maintenance hooks.
	 *
	 * @return void
	 */
	public function clear_scheduled(): void {
		$hooks = array_unique(
			array_merge(
				[
					self::HOOK_CLEANUP,
					self::HOOK_RECOVERY,
					self::HOOK_INCIDENT_PURGE,
				],
				array_keys( $this->jobs )
			)
		);

		foreach ( $hooks as $hook ) {
			$this->clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Executes one registered maintenance job in bounded mode, containing errors into redacted incident logs.
	 *
	 * @param string   $hook_name            Registered maintenance hook name.
	 * @param int|null $batch_limit_override Optional upper-bounded batch size override.
	 * @return MaintenanceRunResult Safe counts/status summary.
	 * @throws InvalidArgumentException When the requested hook_name is not registered.
	 */
	public function execute( string $hook_name, ?int $batch_limit_override = null ): MaintenanceRunResult {
		$job = $this->get_job( $hook_name );
		if ( null === $job ) {
			throw new InvalidArgumentException( 'Unknown maintenance job hook.' );
		}

		$configured_limit = $job->batch_limit();
		$effective_limit  = null !== $batch_limit_override
			? min( max( 1, $batch_limit_override ), $configured_limit )
			: $configured_limit;

		$started_at = $this->now_utc();

		if ( ! (bool) ( $this->active_check )() ) {
			return MaintenanceRunResult::skipped_inactive( $hook_name, $effective_limit, $started_at );
		}

		try {
			return $job->run( $effective_limit );
		} catch ( Throwable $exception ) {
			$finished_at = $this->now_utc();

			if ( null !== $this->incident_logger ) {
				$this->incident_logger->log_exception(
					'maintenance_failure',
					'maintenance_job_failed',
					$exception,
					[
						'job_hook'    => $hook_name,
						'batch_limit' => $effective_limit,
					],
					IncidentEntry::SEVERITY_ERROR
				);
			}

			return MaintenanceRunResult::failed(
				$hook_name,
				$effective_limit,
				$started_at,
				$finished_at,
				'maintenance_job_failed'
			);
		}
	}

	/**
	 * Executes all registered maintenance jobs sequentially and returns safe summaries keyed by hook name.
	 *
	 * @return array<string, MaintenanceRunResult>
	 */
	public function execute_all(): array {
		$results = [];

		foreach ( array_keys( $this->jobs ) as $hook_name ) {
			$results[ $hook_name ] = $this->execute( $hook_name );
		}

		return $results;
	}

	/**
	 * Resolves the current UTC DateTimeImmutable from the injected clock.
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

	/**
	 * Checks whether a cron hook already has a scheduled event.
	 *
	 * @param string $hook Cron hook name.
	 * @return int|false Next scheduled timestamp or false.
	 */
	private function is_next_scheduled( string $hook ) {
		if ( null !== $this->next_scheduled_fn ) {
			return ( $this->next_scheduled_fn )( $hook );
		}

		if ( function_exists( 'wp_next_scheduled' ) ) {
			return wp_next_scheduled( $hook );
		}

		return false;
	}

	/**
	 * Schedules a recurring WordPress cron event.
	 *
	 * @param int    $timestamp  First run Unix timestamp.
	 * @param string $recurrence Schedule key.
	 * @param string $hook       Cron hook name.
	 * @return bool
	 */
	private function schedule_event( int $timestamp, string $recurrence, string $hook ): bool {
		if ( null !== $this->schedule_event_fn ) {
			return (bool) ( $this->schedule_event_fn )( $timestamp, $recurrence, $hook );
		}

		if ( function_exists( 'wp_schedule_event' ) ) {
			return false !== wp_schedule_event( $timestamp, $recurrence, $hook );
		}

		return false;
	}

	/**
	 * Clears all scheduled occurrences of a cron hook.
	 *
	 * @param string $hook Cron hook name.
	 * @return void
	 */
	private function clear_scheduled_hook( string $hook ): void {
		if ( null !== $this->clear_scheduled_fn ) {
			( $this->clear_scheduled_fn )( $hook );

			return;
		}

		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
