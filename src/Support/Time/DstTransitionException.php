<?php
/**
 * Exception raised when a local wall-clock date/time falls inside a DST gap or ambiguous fold.
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

/**
 * Distinguishes nonexistent DST gaps from ambiguous repeated folds (TZ §3).
 */
final class DstTransitionException extends TimeException {

	/**
	 * Local wall-clock time does not exist because clocks sprang forward.
	 *
	 * @var string
	 */
	public const TYPE_GAP = 'dst_gap';

	/**
	 * Local wall-clock time occurs twice because clocks fell back.
	 *
	 * @var string
	 */
	public const TYPE_FOLD = 'dst_fold';

	/**
	 * Transition classification (TYPE_GAP or TYPE_FOLD).
	 *
	 * @var string
	 */
	private string $transition_type;

	/**
	 * Rejected Gregorian local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * Rejected local wall-clock time (HH:mm or HH:mm:ss).
	 *
	 * @var string
	 */
	private string $local_time;

	/**
	 * Site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Constructor.
	 *
	 * @param string $transition_type TYPE_GAP or TYPE_FOLD.
	 * @param string $local_date      Gregorian local date.
	 * @param string $local_time      Local wall-clock time.
	 * @param string $site_timezone   IANA timezone identifier.
	 * @param string $message         Safe explanation message.
	 */
	public function __construct(
		string $transition_type,
		string $local_date,
		string $local_time,
		string $site_timezone,
		string $message
	) {
		parent::__construct( $message );
		$this->transition_type = $transition_type;
		$this->local_date      = $local_date;
		$this->local_time      = $local_time;
		$this->site_timezone   = $site_timezone;
	}

	/**
	 * Returns TYPE_GAP or TYPE_FOLD.
	 *
	 * @return string
	 */
	public function transition_type(): string {
		return $this->transition_type;
	}

	/**
	 * Returns the rejected Gregorian local date.
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns the rejected local time.
	 *
	 * @return string
	 */
	public function local_time(): string {
		return $this->local_time;
	}

	/**
	 * Returns the site IANA timezone identifier.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}
}
