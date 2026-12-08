<?php
/**
 * Immutable secret-free summary of a bounded expired-commit-lease recovery pass (HOLD recovery / IMP-025).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Reports recovered slot UUIDs, bounded batch state, and UTC execution instant without customer or CRM data.
 */
final class CommitRecoveryResult {

	/**
	 * Canonical UUID strings of slots transitioned from expired booking_in_progress to needs_review_locked.
	 *
	 * @var string[]
	 */
	private array $recovered_slot_ids;

	/**
	 * Effective batch limit applied to this recovery pass.
	 *
	 * @var int
	 */
	private int $batch_limit;

	/**
	 * Whether additional expired commit leases may remain for subsequent bounded passes.
	 *
	 * @var bool
	 */
	private bool $has_more;

	/**
	 * Explicit UTC instant when the recovery pass executed.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $executed_at_utc;

	/**
	 * Constructor.
	 *
	 * @param string[]          $recovered_slot_ids Canonical slot UUID strings moved to needs_review_locked.
	 * @param int               $batch_limit        Effective batch limit (>= 1).
	 * @param bool              $has_more           Whether additional expired commit leases may remain.
	 * @param DateTimeImmutable $executed_at_utc    Explicit UTC execution instant.
	 */
	public function __construct(
		array $recovered_slot_ids,
		int $batch_limit,
		bool $has_more,
		DateTimeImmutable $executed_at_utc
	) {
		$this->recovered_slot_ids = array_values( $recovered_slot_ids );
		$this->batch_limit        = max( 1, $batch_limit );
		$this->has_more           = $has_more;
		$this->executed_at_utc    = $executed_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Returns total number of expired commit leases transitioned to needs_review_locked.
	 *
	 * @return int
	 */
	public function recovered_count(): int {
		return count( $this->recovered_slot_ids );
	}

	/**
	 * Returns canonical UUID strings of recovered slots (zero customer/CRM data).
	 *
	 * @return string[]
	 */
	public function recovered_slot_ids(): array {
		return $this->recovered_slot_ids;
	}

	/**
	 * Returns effective batch limit.
	 *
	 * @return int
	 */
	public function batch_limit(): int {
		return $this->batch_limit;
	}

	/**
	 * Returns whether additional expired commit leases may remain.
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
	 * Returns a safe, secret-free array representation with explicit Z UTC timestamp.
	 *
	 * @return array{
	 *     recovered_count:int,
	 *     recovered_slot_ids:string[],
	 *     batch_limit:int,
	 *     has_more:bool,
	 *     executed_at_utc:string
	 * }
	 */
	public function to_array(): array {
		return [
			'recovered_count'    => $this->recovered_count(),
			'recovered_slot_ids' => $this->recovered_slot_ids,
			'batch_limit'        => $this->batch_limit,
			'has_more'           => $this->has_more,
			'executed_at_utc'    => InstantCodec::format_api_utc( $this->executed_at_utc ),
		];
	}
}
