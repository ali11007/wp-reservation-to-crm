<?php
/**
 * Immutable redacted diagnostics snapshot for needs_review_locked slots and incident audit events (IMP-026).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Provides safe admin diagnostics for unresolved needs_review_locked slots without CRM/customer payloads.
 */
final class NeedsReviewDiagnostics {

	/**
	 * Total needs_review_locked slots returned in scope.
	 *
	 * @var int
	 */
	private int $total_locked_count;

	/**
	 * Count of future needs_review_locked slots (ends_at_utc > UTC now).
	 *
	 * @var int
	 */
	private int $future_locked_count;

	/**
	 * Count of past needs_review_locked slots pending retention cleanup (ends_at_utc <= UTC now).
	 *
	 * @var int
	 */
	private int $past_pending_cleanup_count;

	/**
	 * Needs-review slot diagnostic items.
	 *
	 * @var NeedsReviewSlotItem[]
	 */
	private array $slots;

	/**
	 * Redacted recent audit events (commit_lease_recovery and needs_review_finalization only).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $recent_audit_events;

	/**
	 * Validated site IANA timezone if healthy, or null.
	 *
	 * @var string|null
	 */
	private ?string $site_timezone;

	/**
	 * Non-sensitive timezone gate status code.
	 *
	 * @var string
	 */
	private string $timezone_gate_code;

	/**
	 * Explicit UTC generation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $generated_at_utc;

	/**
	 * Constructor.
	 *
	 * @param int                              $total_locked_count         Total needs_review_locked count.
	 * @param int                              $future_locked_count        Future needs_review_locked count.
	 * @param int                              $past_pending_cleanup_count Past needs_review_locked count.
	 * @param NeedsReviewSlotItem[]            $slots                      Slot items.
	 * @param array<int, array<string, mixed>> $recent_audit_events        Redacted audit entries.
	 * @param string|null                      $site_timezone              Validated site IANA timezone if healthy.
	 * @param string                           $timezone_gate_code         Non-sensitive timezone gate code.
	 * @param DateTimeImmutable                $generated_at_utc           Explicit UTC generation instant.
	 */
	public function __construct(
		int $total_locked_count,
		int $future_locked_count,
		int $past_pending_cleanup_count,
		array $slots,
		array $recent_audit_events,
		?string $site_timezone,
		string $timezone_gate_code,
		DateTimeImmutable $generated_at_utc
	) {
		$this->total_locked_count         = max( 0, $total_locked_count );
		$this->future_locked_count        = max( 0, $future_locked_count );
		$this->past_pending_cleanup_count = max( 0, $past_pending_cleanup_count );
		$this->slots                      = array_values( $slots );
		$this->recent_audit_events        = array_values( $recent_audit_events );
		$this->site_timezone              = $site_timezone;
		$this->timezone_gate_code         = $timezone_gate_code;
		$this->generated_at_utc           = $generated_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Returns total needs_review_locked count.
	 *
	 * @return int
	 */
	public function total_locked_count(): int {
		return $this->total_locked_count;
	}

	/**
	 * Returns future needs_review_locked count.
	 *
	 * @return int
	 */
	public function future_locked_count(): int {
		return $this->future_locked_count;
	}

	/**
	 * Returns past needs_review_locked count pending retention cleanup.
	 *
	 * @return int
	 */
	public function past_pending_cleanup_count(): int {
		return $this->past_pending_cleanup_count;
	}

	/**
	 * Returns needs_review_locked slot diagnostic items.
	 *
	 * @return NeedsReviewSlotItem[]
	 */
	public function slots(): array {
		return $this->slots;
	}

	/**
	 * Returns redacted recent incident recovery/finalization audit events.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent_audit_events(): array {
		return $this->recent_audit_events;
	}

	/**
	 * Returns validated site IANA timezone if healthy, or null.
	 *
	 * @return string|null
	 */
	public function site_timezone(): ?string {
		return $this->site_timezone;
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
	 * Returns explicit UTC generation instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function generated_at_utc(): DateTimeImmutable {
		return $this->generated_at_utc;
	}

	/**
	 * Returns safe diagnostic array with explicit Z UTC timestamps and zero customer/CRM payloads.
	 *
	 * @return array{
	 *     total_locked_count:int,
	 *     future_locked_count:int,
	 *     past_pending_cleanup_count:int,
	 *     slots:array<int, array<string, mixed>>,
	 *     recent_audit_events:array<int, array<string, mixed>>,
	 *     site_timezone:?string,
	 *     timezone_gate_code:string,
	 *     generated_at_utc:string
	 * }
	 */
	public function to_array(): array {
		return [
			'total_locked_count'         => $this->total_locked_count,
			'future_locked_count'        => $this->future_locked_count,
			'past_pending_cleanup_count' => $this->past_pending_cleanup_count,
			'slots'                      => array_map(
				static function ( NeedsReviewSlotItem $item ): array {
					return $item->to_array();
				},
				$this->slots
			),
			'recent_audit_events'        => $this->recent_audit_events,
			'site_timezone'              => $this->site_timezone,
			'timezone_gate_code'         => $this->timezone_gate_code,
			'generated_at_utc'           => InstantCodec::format_api_utc( $this->generated_at_utc ),
		];
	}
}
