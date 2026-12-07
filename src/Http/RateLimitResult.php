<?php
/**
 * Immutable rate-limit evaluation outcome.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Reports whether a request is allowed, remaining quota, and Retry-After seconds without exposing subject keys.
 */
final class RateLimitResult {

	/**
	 * Whether the request is within quota.
	 *
	 * @var bool
	 */
	private bool $allowed;

	/**
	 * Configured request quota per window.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * Remaining requests in the current window.
	 *
	 * @var int
	 */
	private int $remaining;

	/**
	 * Seconds until the current window resets (0 when allowed).
	 *
	 * @var int
	 */
	private int $retry_after_seconds;

	/**
	 * Constructor.
	 *
	 * @param bool $allowed             Whether request is allowed.
	 * @param int  $limit               Window quota.
	 * @param int  $remaining           Remaining requests.
	 * @param int  $retry_after_seconds Retry-After seconds when denied.
	 */
	private function __construct( bool $allowed, int $limit, int $remaining, int $retry_after_seconds ) {
		$this->allowed             = $allowed;
		$this->limit               = $limit;
		$this->remaining           = $remaining;
		$this->retry_after_seconds = $retry_after_seconds;
	}

	/**
	 * Creates an allowed result.
	 *
	 * @param int $limit     Maximum requests in window.
	 * @param int $remaining Remaining requests in window.
	 * @return self
	 */
	public static function allowed( int $limit, int $remaining ): self {
		return new self( true, $limit, max( 0, $remaining ), 0 );
	}

	/**
	 * Creates a denied result.
	 *
	 * @param int $limit               Maximum requests in window.
	 * @param int $retry_after_seconds Seconds remaining until window reset.
	 * @return self
	 */
	public static function denied( int $limit, int $retry_after_seconds ): self {
		return new self( false, $limit, 0, max( 1, $retry_after_seconds ) );
	}

	/**
	 * Returns whether the request is permitted.
	 *
	 * @return bool
	 */
	public function is_allowed(): bool {
		return $this->allowed;
	}

	/**
	 * Returns the window request limit.
	 *
	 * @return int
	 */
	public function limit(): int {
		return $this->limit;
	}

	/**
	 * Returns remaining requests in the current window.
	 *
	 * @return int
	 */
	public function remaining(): int {
		return $this->remaining;
	}

	/**
	 * Returns Retry-After seconds when denied (0 when allowed).
	 *
	 * @return int
	 */
	public function retry_after_seconds(): int {
		return $this->retry_after_seconds;
	}
}
