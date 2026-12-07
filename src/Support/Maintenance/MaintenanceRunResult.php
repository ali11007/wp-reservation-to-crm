<?php
/**
 * Immutable secret-free diagnostic summary for a maintenance job run.
 *
 * @package MahanClinic\Booking\Support\Maintenance
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Maintenance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Logging\IncidentEntry;

/**
 * Reports only safe execution status, bounded counts, and explicit UTC timestamps.
 */
final class MaintenanceRunResult {

	/**
	 * Maintenance pass completed normally.
	 *
	 * @var string
	 */
	public const STATUS_COMPLETED = 'completed';

	/**
	 * Maintenance pass skipped because the plugin lifecycle is inactive.
	 *
	 * @var string
	 */
	public const STATUS_SKIPPED_INACTIVE = 'skipped_inactive';

	/**
	 * Maintenance pass failed and was logged as a redacted incident.
	 *
	 * @var string
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * Allowlisted run status values.
	 *
	 * @var string[]
	 */
	private const ALLOWED_STATUSES = [
		self::STATUS_COMPLETED,
		self::STATUS_SKIPPED_INACTIVE,
		self::STATUS_FAILED,
	];

	/**
	 * Hook name of the executed job.
	 *
	 * @var string
	 */
	private string $job_hook;

	/**
	 * Outcome status.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Total items processed or purged in this bounded pass.
	 *
	 * @var int
	 */
	private int $processed_count;

	/**
	 * Effective batch limit applied to this run.
	 *
	 * @var int
	 */
	private int $batch_limit;

	/**
	 * Whether additional items may remain for subsequent bounded passes.
	 *
	 * @var bool
	 */
	private bool $has_more;

	/**
	 * UTC start timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $started_at_utc;

	/**
	 * UTC finish timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $finished_at_utc;

	/**
	 * Safe error code when status is failed, otherwise null.
	 *
	 * @var string|null
	 */
	private ?string $safe_error_code;

	/**
	 * Non-sensitive integer counters by metric key.
	 *
	 * @var array<string, int>
	 */
	private array $counts;

	/**
	 * Constructor.
	 *
	 * @param string             $job_hook        Job hook name.
	 * @param string             $status          Outcome status.
	 * @param int                $processed_count Processed count (>= 0).
	 * @param int                $batch_limit     Batch limit (>= 1).
	 * @param bool               $has_more        Whether additional backlog may exist.
	 * @param DateTimeImmutable  $started_at_utc  UTC start instant.
	 * @param DateTimeImmutable  $finished_at_utc UTC finish instant.
	 * @param string|null        $safe_error_code Safe machine error code.
	 * @param array<string, int> $counts          Integer metric counters.
	 * @throws InvalidArgumentException When invariants fail.
	 */
	private function __construct(
		string $job_hook,
		string $status,
		int $processed_count,
		int $batch_limit,
		bool $has_more,
		DateTimeImmutable $started_at_utc,
		DateTimeImmutable $finished_at_utc,
		?string $safe_error_code = null,
		array $counts = []
	) {
		$trimmed_hook = trim( $job_hook );
		if ( '' === $trimmed_hook ) {
			throw new InvalidArgumentException( 'Maintenance job hook name cannot be empty.' );
		}

		if ( ! in_array( $status, self::ALLOWED_STATUSES, true ) ) {
			throw new InvalidArgumentException( 'Invalid maintenance run status.' );
		}

		if ( $processed_count < 0 ) {
			throw new InvalidArgumentException( 'Processed count cannot be negative.' );
		}

		if ( $batch_limit < 1 ) {
			throw new InvalidArgumentException( 'Batch limit must be at least 1.' );
		}

		$clean_counts = [];
		foreach ( $counts as $metric => $value ) {
			if ( ! is_string( $metric ) || '' === trim( $metric ) || ! is_int( $value ) || $value < 0 ) {
				throw new InvalidArgumentException( 'Maintenance counts must be non-negative integer metrics.' );
			}
			$clean_counts[ trim( $metric ) ] = $value;
		}

		$utc                   = new DateTimeZone( 'UTC' );
		$this->job_hook        = $trimmed_hook;
		$this->status          = $status;
		$this->processed_count = $processed_count;
		$this->batch_limit     = $batch_limit;
		$this->has_more        = $has_more;
		$this->started_at_utc  = $started_at_utc->setTimezone( $utc );
		$this->finished_at_utc = $finished_at_utc->setTimezone( $utc );
		$this->safe_error_code = null !== $safe_error_code && '' !== trim( $safe_error_code )
			? trim( $safe_error_code )
			: null;
		$this->counts          = $clean_counts;
	}

	/**
	 * Creates a completed maintenance run result.
	 *
	 * @param string             $job_hook        Job hook name.
	 * @param int                $processed_count Number of items processed.
	 * @param int                $batch_limit     Effective batch limit.
	 * @param DateTimeImmutable  $started_at_utc  UTC start instant.
	 * @param DateTimeImmutable  $finished_at_utc UTC finish instant.
	 * @param array<string, int> $counts          Optional safe integer counters.
	 * @param bool|null          $has_more        Optional explicit has_more flag (defaults to processed >= batch_limit).
	 * @return self
	 */
	public static function completed(
		string $job_hook,
		int $processed_count,
		int $batch_limit,
		DateTimeImmutable $started_at_utc,
		DateTimeImmutable $finished_at_utc,
		array $counts = [],
		?bool $has_more = null
	): self {
		$more = null !== $has_more ? $has_more : ( $processed_count >= $batch_limit );

		return new self(
			$job_hook,
			self::STATUS_COMPLETED,
			$processed_count,
			$batch_limit,
			$more,
			$started_at_utc,
			$finished_at_utc,
			null,
			$counts
		);
	}

	/**
	 * Creates a skipped-inactive maintenance run result.
	 *
	 * @param string            $job_hook    Job hook name.
	 * @param int               $batch_limit Effective batch limit.
	 * @param DateTimeImmutable $at_utc      UTC timestamp.
	 * @return self
	 */
	public static function skipped_inactive(
		string $job_hook,
		int $batch_limit,
		DateTimeImmutable $at_utc
	): self {
		return new self(
			$job_hook,
			self::STATUS_SKIPPED_INACTIVE,
			0,
			$batch_limit,
			false,
			$at_utc,
			$at_utc,
			'mc_plugin_inactive',
			[]
		);
	}

	/**
	 * Creates a failed maintenance run result with only a safe machine error code.
	 *
	 * @param string            $job_hook        Job hook name.
	 * @param int               $batch_limit     Effective batch limit.
	 * @param DateTimeImmutable $started_at_utc  UTC start instant.
	 * @param DateTimeImmutable $finished_at_utc UTC finish instant.
	 * @param string            $safe_error_code Safe machine error code.
	 * @return self
	 */
	public static function failed(
		string $job_hook,
		int $batch_limit,
		DateTimeImmutable $started_at_utc,
		DateTimeImmutable $finished_at_utc,
		string $safe_error_code = 'maintenance_job_failed'
	): self {
		return new self(
			$job_hook,
			self::STATUS_FAILED,
			0,
			$batch_limit,
			false,
			$started_at_utc,
			$finished_at_utc,
			$safe_error_code,
			[]
		);
	}

	/**
	 * Returns the job hook name.
	 *
	 * @return string
	 */
	public function job_hook(): string {
		return $this->job_hook;
	}

	/**
	 * Returns the run outcome status.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Returns the processed item count.
	 *
	 * @return int
	 */
	public function processed_count(): int {
		return $this->processed_count;
	}

	/**
	 * Returns the applied batch limit.
	 *
	 * @return int
	 */
	public function batch_limit(): int {
		return $this->batch_limit;
	}

	/**
	 * Returns whether additional items may remain for subsequent passes.
	 *
	 * @return bool
	 */
	public function has_more(): bool {
		return $this->has_more;
	}

	/**
	 * Returns the UTC start timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function started_at_utc(): DateTimeImmutable {
		return $this->started_at_utc;
	}

	/**
	 * Returns the UTC finish timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function finished_at_utc(): DateTimeImmutable {
		return $this->finished_at_utc;
	}

	/**
	 * Returns the safe machine error code when failed/skipped, or null.
	 *
	 * @return string|null
	 */
	public function safe_error_code(): ?string {
		return $this->safe_error_code;
	}

	/**
	 * Returns the non-sensitive integer metric counters.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return $this->counts;
	}

	/**
	 * Serializes the safe maintenance run summary to an array with explicit UTC ISO instants.
	 *
	 * @return array{
	 *     job_hook:string,
	 *     status:string,
	 *     processed_count:int,
	 *     batch_limit:int,
	 *     has_more:bool,
	 *     started_at_utc:string,
	 *     finished_at_utc:string,
	 *     safe_error_code:?string,
	 *     counts:array<string,int>
	 * }
	 */
	public function to_array(): array {
		return [
			'job_hook'        => $this->job_hook,
			'status'          => $this->status,
			'processed_count' => $this->processed_count,
			'batch_limit'     => $this->batch_limit,
			'has_more'        => $this->has_more,
			'started_at_utc'  => $this->started_at_utc->format( IncidentEntry::UTC_ISO_FORMAT ),
			'finished_at_utc' => $this->finished_at_utc->format( IncidentEntry::UTC_ISO_FORMAT ),
			'safe_error_code' => $this->safe_error_code,
			'counts'          => $this->counts,
		];
	}
}
