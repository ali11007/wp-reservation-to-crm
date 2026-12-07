<?php
/**
 * Immutable result of starting or resuming a private administrator+tab calendar draft (CAL / IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Pairs the loaded saved calendar grid with the owner+tab draft and optional freshly minted tab secret.
 */
final class CalendarDraftStartResult {

	/**
	 * Current saved doctor calendar grid view.
	 *
	 * @var DoctorCalendarGridView
	 */
	private DoctorCalendarGridView $calendar;

	/**
	 * Matching owner+tab draft record.
	 *
	 * @var CalendarDraftRecord
	 */
	private CalendarDraftRecord $draft;

	/**
	 * True when an existing unexpired matching draft was resumed; false when freshly created.
	 *
	 * @var bool
	 */
	private bool $resumed;

	/**
	 * Whether the draft's base revisions differ from the current saved calendar revisions.
	 *
	 * @var bool
	 */
	private bool $is_stale;

	/**
	 * Freshly minted raw tab nonce when none was supplied by caller, or null on resume/supplied nonce.
	 *
	 * @var string|null
	 */
	private ?string $minted_tab_nonce;

	/**
	 * Constructor.
	 *
	 * @param DoctorCalendarGridView $calendar         Current saved grid view.
	 * @param CalendarDraftRecord    $draft            Private owner+tab draft record.
	 * @param bool                   $resumed          Whether existing draft was resumed.
	 * @param bool                   $is_stale         Whether draft base revisions are stale.
	 * @param string|null            $minted_tab_nonce Fresh raw tab nonce (only when minted by server).
	 */
	public function __construct(
		DoctorCalendarGridView $calendar,
		CalendarDraftRecord $draft,
		bool $resumed,
		bool $is_stale,
		?string $minted_tab_nonce = null
	) {
		$this->calendar         = $calendar;
		$this->draft            = $draft;
		$this->resumed          = $resumed;
		$this->is_stale         = $is_stale;
		$this->minted_tab_nonce = $minted_tab_nonce;
	}

	/**
	 * Returns current saved doctor calendar grid view.
	 *
	 * @return DoctorCalendarGridView
	 */
	public function calendar(): DoctorCalendarGridView {
		return $this->calendar;
	}

	/**
	 * Returns matching owner+tab draft record.
	 *
	 * @return CalendarDraftRecord
	 */
	public function draft(): CalendarDraftRecord {
		return $this->draft;
	}

	/**
	 * Returns whether an existing unexpired draft was resumed.
	 *
	 * @return bool
	 */
	public function resumed(): bool {
		return $this->resumed;
	}

	/**
	 * Returns whether draft base revisions lag behind the saved calendar.
	 *
	 * @return bool
	 */
	public function is_stale(): bool {
		return $this->is_stale;
	}

	/**
	 * Returns freshly minted raw tab nonce when newly issued by server, or null.
	 *
	 * @return string|null
	 */
	public function minted_tab_nonce(): ?string {
		return $this->minted_tab_nonce;
	}

	/**
	 * Serializes a safe response payload without exposing tab secrets.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'calendar' => $this->calendar->to_array(),
			'draft'    => $this->draft->to_array(),
			'resumed'  => $this->resumed,
			'is_stale' => $this->is_stale,
		];
	}
}
