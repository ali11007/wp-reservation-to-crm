<?php
/**
 * Operational maintenance coordinator for monitored cron execution, manage_options manual triggers, safe diagnostics, and failure alerts (IMP-039).
 *
 * @package MahanClinic\Booking\Support\Maintenance
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Maintenance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Coordinates safe operational diagnostics, manual triggers, non-autoloaded last-run tracking, and redacted failure alerts.
 */
final class MaintenanceOperationsService {

	/**
	 * Non-autoloaded WordPress option storing safe last-run diagnostics keyed by job hook.
	 *
	 * @var string
	 */
	public const OPTION_LAST_RUNS = 'mc_maintenance_last_runs';

	/**
	 * Action hook fired with redacted metadata when a scheduled or manual maintenance pass fails.
	 *
	 * @var string
	 */
	public const ACTION_FAILURE_ALERT = 'mahan_clinic_booking_maintenance_failure_alert';

	/**
	 * Maintenance job registry.
	 *
	 * @var MaintenanceJobRegistry
	 */
	private MaintenanceJobRegistry $registry;

	/**
	 * Administrative capability guard enforcing manage_options on manual trigger and diagnostics.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Optional redacted incident logger for failure alert retrieval.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * Optional non-autoloaded option reader callable: (string $name, mixed $default): mixed.
	 *
	 * @var callable|null
	 */
	private $option_reader;

	/**
	 * Optional non-autoloaded option writer callable: (string $name, mixed $value, bool $autoload): bool.
	 *
	 * @var callable|null
	 */
	private $option_writer;

	/**
	 * Optional next-scheduled lookup callable: (string $hook): int|false.
	 *
	 * @var callable|null
	 */
	private $next_scheduled_fn;

	/**
	 * Optional failure alert listener callback: (array<string, mixed> $alert): void.
	 *
	 * @var callable|null
	 */
	private $alert_callback;

	/**
	 * Constructor.
	 *
	 * @param MaintenanceJobRegistry $registry          Maintenance job registry.
	 * @param CapabilityGuard        $capability_guard  Capability guard enforcing manage_options.
	 * @param IncidentLogger|null    $incident_logger   Optional redacted incident logger.
	 * @param callable|null          $option_reader     Optional option reader override for tests.
	 * @param callable|null          $option_writer     Optional option writer override for tests.
	 * @param callable|null          $next_scheduled_fn Optional wp_next_scheduled override for tests.
	 * @param callable|null          $alert_callback    Optional redacted alert callback override for tests.
	 */
	public function __construct(
		MaintenanceJobRegistry $registry,
		CapabilityGuard $capability_guard,
		?IncidentLogger $incident_logger = null,
		?callable $option_reader = null,
		?callable $option_writer = null,
		?callable $next_scheduled_fn = null,
		?callable $alert_callback = null
	) {
		$this->registry          = $registry;
		$this->capability_guard  = $capability_guard;
		$this->incident_logger   = $incident_logger;
		$this->option_reader     = $option_reader;
		$this->option_writer     = $option_writer;
		$this->next_scheduled_fn = $next_scheduled_fn;
		$this->alert_callback    = $alert_callback;
	}

	/**
	 * Attaches cron_schedules filter and monitored job callbacks onto HookRegistry so cron runs record safe diagnostics and failure alerts.
	 *
	 * @param HookRegistry $hooks Target plugin hook registry.
	 * @return void
	 */
	public function register_cron_hooks( HookRegistry $hooks ): void {
		if ( function_exists( 'add_filter' ) ) {
			// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Custom schedule intervals (>= 60s) are supplied dynamically by registered MaintenanceJobInterface definitions.
			add_filter( 'cron_schedules', [ $this->registry, 'filter_cron_schedules' ] );
		}

		foreach ( array_keys( $this->registry->jobs() ) as $hook_name ) {
			$hooks->add_action(
				$hook_name,
				function () use ( $hook_name ): void {
					$this->execute_and_record( $hook_name );
				}
			);
		}
	}

	/**
	 * Executes one registered maintenance job in bounded mode, persists safe status/counts, and dispatches a safe failure alert if failed.
	 *
	 * @param string   $hook_name            Registered job hook name.
	 * @param int|null $batch_limit_override Optional bounded batch limit override.
	 * @return MaintenanceRunResult
	 * @throws InvalidArgumentException When hook_name is not registered.
	 */
	public function execute_and_record( string $hook_name, ?int $batch_limit_override = null ): MaintenanceRunResult {
		$result = $this->registry->execute( $hook_name, $batch_limit_override );
		$this->record_run_result( $result );

		if ( MaintenanceRunResult::STATUS_FAILED === $result->status() ) {
			$this->dispatch_failure_alert( $result );
		}

		return $result;
	}

	/**
	 * Manually triggers either one registered job or all registered jobs in bounded mode (manage_options required).
	 *
	 * @param string|null $hook_name            Optional specific registered hook name (null = all jobs).
	 * @param int|null    $batch_limit_override Optional bounded batch limit override (>= 1).
	 * @return array<string, array<string, mixed>> Safe run summary map keyed by hook_name.
	 * @throws InvalidArgumentException When hook_name is unknown or batch_limit_override < 1.
	 */
	public function trigger_manual( ?string $hook_name = null, ?int $batch_limit_override = null ): array {
		$this->capability_guard->assert_admin_access();

		if ( null !== $batch_limit_override && $batch_limit_override < 1 ) {
			throw new InvalidArgumentException( 'Maintenance batch limit must be at least 1.' );
		}

		if ( null !== $hook_name ) {
			$trimmed = trim( $hook_name );
			if ( null === $this->registry->get_job( $trimmed ) ) {
				throw new InvalidArgumentException( 'Unknown maintenance job hook.' );
			}

			$result = $this->execute_and_record( $trimmed, $batch_limit_override );

			return [
				$trimmed => $result->to_array(),
			];
		}

		$outcomes = [];
		foreach ( array_keys( $this->registry->jobs() ) as $registered_hook ) {
			$outcomes[ $registered_hook ] = $this->execute_and_record( $registered_hook, $batch_limit_override )->to_array();
		}

		return $outcomes;
	}

	/**
	 * Returns safe maintenance schedule status, last-run counts/timestamps, and recent redacted failure alerts (manage_options required).
	 *
	 * @param int $alert_limit Maximum recent failure alerts returned (default 20).
	 * @return array{
	 *     cron_optimization_only:bool,
	 *     jobs:array<int, array<string, mixed>>,
	 *     failure_alerts:array<int, array<string, mixed>>
	 * }
	 */
	public function get_diagnostics( int $alert_limit = 20 ): array {
		$this->capability_guard->assert_admin_access();

		$last_runs = $this->read_last_runs();
		$jobs_view = [];

		foreach ( $this->registry->jobs() as $hook_name => $job ) {
			$next_ts       = $this->next_scheduled( $hook_name );
			$next_utc_iso  = is_int( $next_ts ) && $next_ts > 0
				? InstantCodec::format_api_utc( ( new DateTimeImmutable( '@' . $next_ts ) )->setTimezone( new DateTimeZone( 'UTC' ) ) )
				: null;
			$recorded_last = $last_runs[ $hook_name ] ?? null;

			$jobs_view[] = [
				'hook_name'          => $hook_name,
				'schedule_name'      => $job->schedule_name(),
				'interval_seconds'   => $job->interval_seconds(),
				'batch_limit'        => $job->batch_limit(),
				'next_scheduled_utc' => $next_utc_iso,
				'last_run'           => is_array( $recorded_last ) ? $recorded_last : null,
			];
		}

		$alerts = [];
		if ( null !== $this->incident_logger ) {
			$recent = $this->incident_logger->recent_incidents( max( 1, min( 100, $alert_limit ) ) );
			foreach ( $recent as $entry ) {
				if ( 'maintenance_failure' !== $entry->incident_type() ) {
					continue;
				}
				$alerts[] = [
					'id'              => $entry->incident_id(),
					'category'        => $entry->incident_type(),
					'error_code'      => $entry->error_code(),
					'severity'        => $entry->severity(),
					'occurred_at_utc' => $entry->occurred_at_utc()->format( IncidentEntry::UTC_ISO_FORMAT ),
					'metadata'        => $entry->context(),
				];
			}
		}

		return [
			'cron_optimization_only' => true,
			'jobs'                   => $jobs_view,
			'failure_alerts'         => $alerts,
		];
	}

	/**
	 * Persists safe MaintenanceRunResult counts/status into non-autoloaded option storage.
	 *
	 * @param MaintenanceRunResult $result Safe run outcome summary.
	 * @return void
	 */
	private function record_run_result( MaintenanceRunResult $result ): void {
		$runs                        = $this->read_last_runs();
		$runs[ $result->job_hook() ] = $result->to_array();
		$this->write_last_runs( $runs );
	}

	/**
	 * Fires a redacted administrator maintenance failure alert without raw exceptions, PII, or CRM secrets.
	 *
	 * @param MaintenanceRunResult $result Failed maintenance run summary.
	 * @return void
	 */
	private function dispatch_failure_alert( MaintenanceRunResult $result ): void {
		$alert = [
			'job_hook'        => $result->job_hook(),
			'safe_error_code' => $result->safe_error_code() ?? 'maintenance_job_failed',
			'batch_limit'     => $result->batch_limit(),
			'occurred_at_utc' => $result->finished_at_utc()->format( IncidentEntry::UTC_ISO_FORMAT ),
		];

		if ( null !== $this->alert_callback ) {
			( $this->alert_callback )( $alert );
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( self::ACTION_FAILURE_ALERT, $alert );
		}
	}

	/**
	 * Reads stored last-run diagnostic map safely.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function read_last_runs(): array {
		if ( null !== $this->option_reader ) {
			$raw = ( $this->option_reader )( self::OPTION_LAST_RUNS, [] );

			return is_array( $raw ) ? $raw : [];
		}

		if ( function_exists( 'get_option' ) ) {
			$raw = get_option( self::OPTION_LAST_RUNS, [] );

			return is_array( $raw ) ? $raw : [];
		}

		return [];
	}

	/**
	 * Writes non-autoloaded last-run diagnostics safely.
	 *
	 * @param array<string, array<string, mixed>> $runs Safe diagnostic summaries keyed by job hook.
	 * @return void
	 */
	private function write_last_runs( array $runs ): void {
		if ( null !== $this->option_writer ) {
			( $this->option_writer )( self::OPTION_LAST_RUNS, $runs, false );

			return;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_LAST_RUNS, $runs, false );
		}
	}

	/**
	 * Queries next scheduled cron Unix timestamp for a job hook.
	 *
	 * @param string $hook Hook name.
	 * @return int|false
	 */
	private function next_scheduled( string $hook ) {
		if ( null !== $this->next_scheduled_fn ) {
			return ( $this->next_scheduled_fn )( $hook );
		}

		if ( function_exists( 'wp_next_scheduled' ) ) {
			return wp_next_scheduled( $hook );
		}

		return false;
	}
}
