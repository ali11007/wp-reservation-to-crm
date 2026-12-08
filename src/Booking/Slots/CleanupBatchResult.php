<?php
/**
 * Immutable secret-free summary of a bounded cleanup batch run (DB cleanup / TZ §5 / IMP-025).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Reports bounded deletion counts per table, timezone-gate diagnostic status, and explicit UTC execution instant.
 */
final class CleanupBatchResult {

	/**
	 * Deleted expired hold count.
	 *
	 * @var int
	 */
	private int $expired_holds_deleted;

	/**
	 * Deleted orphan context count.
	 *
	 * @var int
	 */
	private int $orphan_contexts_deleted;

	/**
	 * Deleted expired draft count.
	 *
	 * @var int
	 */
	private int $expired_drafts_deleted;

	/**
	 * Deleted past slot count.
	 *
	 * @var int
	 */
	private int $past_slots_deleted;

	/**
	 * Deleted past tombstone count.
	 *
	 * @var int
	 */
	private int $past_tombstones_deleted;

	/**
	 * Effective bounded batch limit per category.
	 *
	 * @var int
	 */
	private int $batch_limit;

	/**
	 * Whether any cleanup category may have remaining backlog.
	 *
	 * @var bool
	 */
	private bool $has_more;

	/**
	 * Explicit UTC instant when cleanup ran.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $executed_at_utc;

	/**
	 * Non-sensitive timezone gate health flag.
	 *
	 * @var bool
	 */
	private bool $timezone_gate_healthy;

	/**
	 * Non-sensitive timezone gate status code.
	 *
	 * @var string
	 */
	private string $timezone_gate_code;

	/**
	 * Constructor.
	 *
	 * @param int               $expired_holds_deleted   Deleted expired holds.
	 * @param int               $orphan_contexts_deleted Deleted orphan contexts.
	 * @param int               $expired_drafts_deleted  Deleted expired drafts.
	 * @param int               $past_slots_deleted      Deleted past slots.
	 * @param int               $past_tombstones_deleted Deleted past tombstones.
	 * @param int               $batch_limit             Bounded batch limit (>= 1).
	 * @param bool              $has_more                Whether any category hit the batch bound.
	 * @param DateTimeImmutable $executed_at_utc         Explicit UTC execution instant.
	 * @param bool              $timezone_gate_healthy   Timezone gate health boolean.
	 * @param string            $timezone_gate_code      Non-sensitive timezone gate status code.
	 */
	public function __construct(
		int $expired_holds_deleted,
		int $orphan_contexts_deleted,
		int $expired_drafts_deleted,
		int $past_slots_deleted,
		int $past_tombstones_deleted,
		int $batch_limit,
		bool $has_more,
		DateTimeImmutable $executed_at_utc,
		bool $timezone_gate_healthy,
		string $timezone_gate_code
	) {
		$this->expired_holds_deleted   = max( 0, $expired_holds_deleted );
		$this->orphan_contexts_deleted = max( 0, $orphan_contexts_deleted );
		$this->expired_drafts_deleted  = max( 0, $expired_drafts_deleted );
		$this->past_slots_deleted      = max( 0, $past_slots_deleted );
		$this->past_tombstones_deleted = max( 0, $past_tombstones_deleted );
		$this->batch_limit             = max( 1, $batch_limit );
		$this->has_more                = $has_more;
		$this->executed_at_utc         = $executed_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );
		$this->timezone_gate_healthy   = $timezone_gate_healthy;
		$this->timezone_gate_code      = $timezone_gate_code;
	}

	/**
	 * Returns deleted expired holds count.
	 *
	 * @return int
	 */
	public function expired_holds_deleted(): int {
		return $this->expired_holds_deleted;
	}

	/**
	 * Returns deleted orphan hold contexts count.
	 *
	 * @return int
	 */
	public function orphan_contexts_deleted(): int {
		return $this->orphan_contexts_deleted;
	}

	/**
	 * Returns deleted expired calendar drafts count.
	 *
	 * @return int
	 */
	public function expired_drafts_deleted(): int {
		return $this->expired_drafts_deleted;
	}

	/**
	 * Returns deleted past slots count.
	 *
	 * @return int
	 */
	public function past_slots_deleted(): int {
		return $this->past_slots_deleted;
	}

	/**
	 * Returns deleted past tombstones count.
	 *
	 * @return int
	 */
	public function past_tombstones_deleted(): int {
		return $this->past_tombstones_deleted;
	}

	/**
	 * Returns sum of rows deleted across all cleanup categories.
	 *
	 * @return int
	 */
	public function total_deleted(): int {
		return $this->expired_holds_deleted
			+ $this->orphan_contexts_deleted
			+ $this->expired_drafts_deleted
			+ $this->past_slots_deleted
			+ $this->past_tombstones_deleted;
	}

	/**
	 * Returns effective bounded batch limit.
	 *
	 * @return int
	 */
	public function batch_limit(): int {
		return $this->batch_limit;
	}

	/**
	 * Returns whether any cleanup category hit the batch bound.
	 *
	 * @return bool
	 */
	public function has_more(): bool {
		return $this->has_more;
	}

	/**
	 * Returns explicit UTC execution instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function executed_at_utc(): DateTimeImmutable {
		return $this->executed_at_utc;
	}

	/**
	 * Returns whether the WordPress/mirror timezone gate was healthy during cleanup.
	 *
	 * @return bool
	 */
	public function timezone_gate_healthy(): bool {
		return $this->timezone_gate_healthy;
	}

	/**
	 * Returns non-sensitive timezone gate status code.
	 *
	 * @return string
	 */
	public function timezone_gate_code(): string {
		return $this->timezone_gate_code;
	}

	/**
	 * Returns non-negative integer counters keyed by cleanup metric.
	 *
	 * @return array<string, int>
	 */
	public function to_counts(): array {
		return [
			'expired_holds_deleted'   => $this->expired_holds_deleted,
			'orphan_contexts_deleted' => $this->orphan_contexts_deleted,
			'expired_drafts_deleted'  => $this->expired_drafts_deleted,
			'past_slots_deleted'      => $this->past_slots_deleted,
			'past_tombstones_deleted' => $this->past_tombstones_deleted,
		];
	}

	/**
	 * Returns safe diagnostic array with explicit Z UTC timestamp.
	 *
	 * @return array{
	 *     expired_holds_deleted:int,
	 *     orphan_contexts_deleted:int,
	 *     expired_drafts_deleted:int,
	 *     past_slots_deleted:int,
	 *     past_tombstones_deleted:int,
	 *     total_deleted:int,
	 *     batch_limit:int,
	 *     has_more:bool,
	 *     timezone_gate_healthy:bool,
	 *     timezone_gate_code:string,
	 *     executed_at_utc:string
	 * }
	 */
	public function to_array(): array {
		return [
			'expired_holds_deleted'   => $this->expired_holds_deleted,
			'orphan_contexts_deleted' => $this->orphan_contexts_deleted,
			'expired_drafts_deleted'  => $this->expired_drafts_deleted,
			'past_slots_deleted'      => $this->past_slots_deleted,
			'past_tombstones_deleted' => $this->past_tombstones_deleted,
			'total_deleted'           => $this->total_deleted(),
			'batch_limit'             => $this->batch_limit,
			'has_more'                => $this->has_more,
			'timezone_gate_healthy'   => $this->timezone_gate_healthy,
			'timezone_gate_code'      => $this->timezone_gate_code,
			'executed_at_utc'         => InstantCodec::format_api_utc( $this->executed_at_utc ),
		];
	}
}
