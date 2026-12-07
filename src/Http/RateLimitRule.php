<?php
/**
 * Immutable rate-limit rule definition.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use InvalidArgumentException;

/**
 * Defines scope, request quota, fixed window duration, and privacy-safe subject keying strategy.
 */
final class RateLimitRule {

	/**
	 * Rate-limit keyed by hashed client IP address.
	 *
	 * @var string
	 */
	public const KEY_IP = 'ip';

	/**
	 * Rate-limit keyed by verified opaque context_hash.
	 *
	 * @var string
	 */
	public const KEY_CONTEXT = 'context';

	/**
	 * Rate-limit keyed by combined hashed IP and opaque context_hash.
	 *
	 * @var string
	 */
	public const KEY_IP_AND_CONTEXT = 'ip_and_context';

	/**
	 * Supported key strategies.
	 *
	 * @var string[]
	 */
	private const ALLOWED_STRATEGIES = [
		self::KEY_IP,
		self::KEY_CONTEXT,
		self::KEY_IP_AND_CONTEXT,
	];

	/**
	 * Rate-limit bucket scope identifier.
	 *
	 * @var string
	 */
	private string $scope;

	/**
	 * Maximum allowed requests per window.
	 *
	 * @var int
	 */
	private int $max_requests;

	/**
	 * Fixed window duration in seconds.
	 *
	 * @var int
	 */
	private int $window_seconds;

	/**
	 * Subject keying strategy.
	 *
	 * @var string
	 */
	private string $key_strategy;

	/**
	 * Constructor.
	 *
	 * @param string $scope          Non-empty bucket scope (e.g. 'hold', 'captcha', 'booking').
	 * @param int    $max_requests   Maximum requests allowed within window (>= 1).
	 * @param int    $window_seconds Window length in seconds (>= 1).
	 * @param string $key_strategy   One of KEY_IP, KEY_CONTEXT, or KEY_IP_AND_CONTEXT.
	 * @throws InvalidArgumentException When any rule parameter is invalid.
	 */
	public function __construct(
		string $scope,
		int $max_requests,
		int $window_seconds,
		string $key_strategy = self::KEY_IP_AND_CONTEXT
	) {
		$trimmed_scope = trim( $scope );
		if ( '' === $trimmed_scope ) {
			throw new InvalidArgumentException( 'Rate limit scope cannot be empty.' );
		}

		if ( $max_requests < 1 ) {
			throw new InvalidArgumentException( 'Rate limit max_requests must be at least 1.' );
		}

		if ( $window_seconds < 1 ) {
			throw new InvalidArgumentException( 'Rate limit window_seconds must be at least 1.' );
		}

		if ( ! in_array( $key_strategy, self::ALLOWED_STRATEGIES, true ) ) {
			throw new InvalidArgumentException( 'Invalid rate limit key strategy.' );
		}

		$this->scope          = $trimmed_scope;
		$this->max_requests   = $max_requests;
		$this->window_seconds = $window_seconds;
		$this->key_strategy   = $key_strategy;
	}

	/**
	 * Returns the rate-limit bucket scope.
	 *
	 * @return string
	 */
	public function scope(): string {
		return $this->scope;
	}

	/**
	 * Returns the maximum allowed requests per window.
	 *
	 * @return int
	 */
	public function max_requests(): int {
		return $this->max_requests;
	}

	/**
	 * Returns the window duration in seconds.
	 *
	 * @return int
	 */
	public function window_seconds(): int {
		return $this->window_seconds;
	}

	/**
	 * Returns the subject keying strategy.
	 *
	 * @return string
	 */
	public function key_strategy(): string {
		return $this->key_strategy;
	}
}
