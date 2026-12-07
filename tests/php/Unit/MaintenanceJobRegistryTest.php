<?php
/**
 * Unit tests for maintenance-job registration abstraction, cron scheduling, and failure logging (IMP-005).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\IncidentPurgeMaintenanceJob;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-005 maintenance-job registration, bounded execution, lifecycle gating, and redacted failure alerts.
 */
final class MaintenanceJobRegistryTest extends TestCase {

	/**
	 * Deterministic test master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-005-maintenance-only';

	/**
	 * Verifies job registration validation, custom cron schedule filtering, and idempotent schedule management.
	 */
	public function test_job_registration_schedule_filtering_and_lifecycle_scheduling(): void {
		$active    = true;
		$now       = new DateTimeImmutable( '2026-12-07T06:00:00Z', new DateTimeZone( 'UTC' ) );
		$scheduled = [];
		$cleared   = [];

		$registry = new MaintenanceJobRegistry(
			static function () use ( &$active ): bool {
				return $active;
			},
			null,
			static function () use ( &$now ): DateTimeImmutable {
				return $now;
			},
			static function ( string $hook ) use ( &$scheduled ) {
				return $scheduled[ $hook ]['timestamp'] ?? false;
			},
			static function ( int $timestamp, string $recurrence, string $hook ) use ( &$scheduled ): bool {
				$scheduled[ $hook ] = [
					'timestamp'  => $timestamp,
					'recurrence' => $recurrence,
				];

				return true;
			},
			static function ( string $hook ) use ( &$scheduled, &$cleared ): void {
				unset( $scheduled[ $hook ] );
				$cleared[] = $hook;
			}
		);

		$cleanup_job = new class() implements MaintenanceJobInterface {
			/**
			 * Returns hook name.
			 *
			 * @return string
			 */
			public function hook_name(): string {
				return MaintenanceJobRegistry::HOOK_CLEANUP;
			}

			/**
			 * Returns schedule key.
			 *
			 * @return string
			 */
			public function schedule_name(): string {
				return 'mc_five_minutes';
			}

			/**
			 * Returns interval seconds.
			 *
			 * @return int
			 */
			public function interval_seconds(): int {
				return 300;
			}

			/**
			 * Returns label.
			 *
			 * @return string
			 */
			public function schedule_display_name(): string {
				return 'Every 5 Minutes';
			}

			/**
			 * Returns batch limit.
			 *
			 * @return int
			 */
			public function batch_limit(): int {
				return 100;
			}

			/**
			 * Runs job.
			 *
			 * @param int $batch_limit Batch limit.
			 * @return MaintenanceRunResult
			 */
			public function run( int $batch_limit ): MaintenanceRunResult {
				$at = new DateTimeImmutable( '2026-12-07T06:00:00Z', new DateTimeZone( 'UTC' ) );

				return MaintenanceRunResult::completed(
					$this->hook_name(),
					3,
					$batch_limit,
					$at,
					$at,
					[ 'expired_holds_deleted' => 3 ]
				);
			}
		};

		$registry->register_job( $cleanup_job );
		$this->assertSame( $cleanup_job, $registry->get_job( MaintenanceJobRegistry::HOOK_CLEANUP ) );

		// Custom schedule filter preserves existing schedules and adds plugin schedule.
		$schedules = $registry->filter_cron_schedules(
			[
				'hourly' => [
					'interval' => 3600,
					'display'  => 'Once Hourly',
				],
			]
		);
		$this->assertArrayHasKey( 'hourly', $schedules );
		$this->assertSame( 300, $schedules['mc_five_minutes']['interval'] );

		// ensure_scheduled() schedules once and is idempotent.
		$registry->ensure_scheduled();
		$registry->ensure_scheduled();
		$this->assertArrayHasKey( MaintenanceJobRegistry::HOOK_CLEANUP, $scheduled );
		$this->assertSame( 'mc_five_minutes', $scheduled[ MaintenanceJobRegistry::HOOK_CLEANUP ]['recurrence'] );

		// Attach to HookRegistry without affecting standalone defaults.
		$hooks = new HookRegistry();
		$registry->attach_hooks( $hooks );
		$this->assertSame( [ MaintenanceJobRegistry::HOOK_CLEANUP ], $hooks->hook_names() );

		// When inactive, ensure_scheduled() clears scheduled hooks and execute() skips safely.
		$active  = false;
		$cleared = [];
		$registry->ensure_scheduled();
		$this->assertSame( [], $scheduled );
		$this->assertContains( MaintenanceJobRegistry::HOOK_CLEANUP, $cleared );
		$this->assertContains( MaintenanceJobRegistry::HOOK_RECOVERY, $cleared );

		$skipped = $registry->execute( MaintenanceJobRegistry::HOOK_CLEANUP );
		$this->assertSame( MaintenanceRunResult::STATUS_SKIPPED_INACTIVE, $skipped->status() );
		$this->assertSame( 0, $skipped->processed_count() );

		// Duplicate registration is rejected.
		$this->expectException( InvalidArgumentException::class );
		$registry->register_job( $cleanup_job );
	}

	/**
	 * Verifies job failures are contained, logged without raw secrets/messages, and IncidentPurgeMaintenanceJob runs bounded passes.
	 */
	public function test_job_execution_contains_failures_into_redacted_logs_and_runs_incident_purge_job(): void {
		$now   = new DateTimeImmutable( '2026-12-01T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$clock = static function () use ( &$now ): DateTimeImmutable {
			return $now;
		};

		$store  = new InMemoryIncidentStore();
		$logger = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ), $clock );

		$logger->log_person_failure( 'err_1', 'Old incident 1', '+989121111111' );
		$logger->log_deal_failure( 'err_2', 'Old incident 2', '+989122222222' );

		// Advance 31 days so both incidents are expired.
		$now = new DateTimeImmutable( '2027-01-01T00:00:00Z', new DateTimeZone( 'UTC' ) );

		$purge_job   = new IncidentPurgeMaintenanceJob( $logger, 1, $clock );
		$failing_job = new class() implements MaintenanceJobInterface {
			/**
			 * Returns hook name.
			 *
			 * @return string
			 */
			public function hook_name(): string {
				return MaintenanceJobRegistry::HOOK_RECOVERY;
			}

			/**
			 * Returns schedule name.
			 *
			 * @return string
			 */
			public function schedule_name(): string {
				return 'mc_five_minutes';
			}

			/**
			 * Returns interval seconds.
			 *
			 * @return int
			 */
			public function interval_seconds(): int {
				return 300;
			}

			/**
			 * Returns label.
			 *
			 * @return string
			 */
			public function schedule_display_name(): string {
				return 'Every 5 Minutes';
			}

			/**
			 * Returns batch limit.
			 *
			 * @return int
			 */
			public function batch_limit(): int {
				return 50;
			}

			/**
			 * Throws exception containing simulated secret/SQL.
			 *
			 * @param int $batch_limit Batch limit.
			 * @return MaintenanceRunResult
			 * @throws RuntimeException Always thrown to test redacted failure containment.
			 */
			public function run( int $batch_limit ): MaintenanceRunResult {
				if ( $batch_limit > 0 ) {
					throw new RuntimeException( 'SELECT * FROM wp_mc_didar_settings apikey=leak123 mobile=+989121234567', 1205 );
				}

				$at = new DateTimeImmutable( '2027-01-01T00:00:00Z', new DateTimeZone( 'UTC' ) );

				return MaintenanceRunResult::completed( $this->hook_name(), 0, 1, $at, $at );
			}
		};

		$registry = new MaintenanceJobRegistry(
			static function (): bool {
				return true;
			},
			$logger,
			$clock
		);
		$registry->register_job( $purge_job );
		$registry->register_job( $failing_job );

		// Execute all jobs: purge deletes bounded batch of 1; failing job is contained and logged safely.
		$results = $registry->execute_all();

		$purge_res = $results[ MaintenanceJobRegistry::HOOK_INCIDENT_PURGE ];
		$this->assertSame( MaintenanceRunResult::STATUS_COMPLETED, $purge_res->status() );
		$this->assertSame( 1, $purge_res->processed_count() );
		$this->assertTrue( $purge_res->has_more() );
		$this->assertSame( [ 'purged_incidents' => 1 ], $purge_res->counts() );

		// Second purge removes the remaining expired incident (batch_limit clamped to job's max=1 even if override=500).
		$second_purge = $registry->execute( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE, 500 );
		$this->assertSame( 1, $second_purge->batch_limit() );
		$this->assertSame( 1, $second_purge->processed_count() );

		// Failing job produced safe failure result and logged a redacted incident without raw SQL/API key/mobile.
		$fail_res = $results[ MaintenanceJobRegistry::HOOK_RECOVERY ];
		$this->assertSame( MaintenanceRunResult::STATUS_FAILED, $fail_res->status() );
		$this->assertSame( 'maintenance_job_failed', $fail_res->safe_error_code() );

		$active = $logger->recent_incidents( 10 );
		$this->assertCount( 1, $active );
		$this->assertSame( 'maintenance_failure', $active[0]->incident_type() );
		$this->assertSame(
			[
				'job_hook'        => MaintenanceJobRegistry::HOOK_RECOVERY,
				'batch_limit'     => 50,
				'exception_class' => RuntimeException::class,
				'code'            => 1205,
			],
			$active[0]->context()
		);
		$this->assertStringNotContainsString( 'leak123', $active[0]->to_json() );
		$this->assertStringNotContainsString( '+989121234567', $active[0]->to_json() );
	}
}
