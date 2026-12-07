<?php
/**
 * Privacy-safe internal rate limiter for public booking routes.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Evaluates fixed-window rate limits using HMAC-hashed IP/context bucket keys without logging raw IPs or tokens.
 */
final class RateLimiter {

	/**
	 * Counter storage backend.
	 *
	 * @var RateLimitStoreInterface
	 */
	private RateLimitStoreInterface $store;

	/**
	 * Optional site HMAC secret override.
	 *
	 * @var string|null
	 */
	private ?string $hmac_secret_override;

	/**
	 * Clock callable returning current UTC Unix timestamp.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param RateLimitStoreInterface $store                Counter storage backend.
	 * @param string|null             $hmac_secret_override Optional HMAC secret override.
	 * @param callable|null           $clock                Optional UTC Unix timestamp provider.
	 */
	public function __construct(
		RateLimitStoreInterface $store,
		?string $hmac_secret_override = null,
		?callable $clock = null
	) {
		$this->store                = $store;
		$this->hmac_secret_override = $hmac_secret_override;
		$this->clock                = $clock ?? static function (): int {
			return time();
		};
	}

	/**
	 * Increments and evaluates the rate limit for the given rule, request, and optional verified context.
	 *
	 * @param RateLimitRule    $rule    Rate-limit rule.
	 * @param SecurityRequest  $request Normalized incoming request.
	 * @param FormContext|null $context Optional verified opaque form context.
	 * @return RateLimitResult
	 */
	public function check( RateLimitRule $rule, SecurityRequest $request, ?FormContext $context = null ): RateLimitResult {
		$now        = (int) ( $this->clock )();
		$bucket_key = $this->derive_bucket_key( $rule, $request, $context );
		$window     = $this->store->increment_window( $bucket_key, $rule->window_seconds(), $now );

		$count    = $window['count'];
		$reset_at = $window['reset_at'];

		if ( $count > $rule->max_requests() ) {
			return RateLimitResult::denied( $rule->max_requests(), max( 1, $reset_at - $now ) );
		}

		return RateLimitResult::allowed( $rule->max_requests(), $rule->max_requests() - $count );
	}

	/**
	 * Evaluates a rate limit and returns true or a safe 429 SafeErrorEnvelope when exceeded.
	 *
	 * @param RateLimitRule    $rule    Rate-limit rule.
	 * @param SecurityRequest  $request Normalized incoming request.
	 * @param FormContext|null $context Optional verified opaque form context.
	 * @return bool|SafeErrorEnvelope True when allowed, or secret-free 429 rate_limited envelope.
	 */
	public function enforce( RateLimitRule $rule, SecurityRequest $request, ?FormContext $context = null ) {
		$result = $this->check( $rule, $request, $context );
		if ( $result->is_allowed() ) {
			return true;
		}

		return SafeErrorEnvelope::make(
			'rate_limited',
			Localization::translate( 'Too many requests. Please wait a moment and try again.' ),
			429,
			[
				'retry_after' => $result->retry_after_seconds(),
			]
		);
	}

	/**
	 * Derives a short privacy-safe HMAC bucket key so raw IPs or context tokens never enter storage.
	 *
	 * @param RateLimitRule    $rule    Rate-limit rule.
	 * @param SecurityRequest  $request Incoming request.
	 * @param FormContext|null $context Verified form context when available.
	 * @return string Short transient-safe hashed bucket key.
	 */
	private function derive_bucket_key( RateLimitRule $rule, SecurityRequest $request, ?FormContext $context ): string {
		$ip          = '' !== $request->client_ip() ? $request->client_ip() : 'unknown_ip';
		$context_hex = null !== $context ? $context->context_hash_hex() : 'no_context';

		switch ( $rule->key_strategy() ) {
			case RateLimitRule::KEY_CONTEXT:
				$subject = null !== $context ? $context_hex : $ip;
				break;

			case RateLimitRule::KEY_IP:
				$subject = $ip;
				break;

			case RateLimitRule::KEY_IP_AND_CONTEXT:
			default:
				$subject = $ip . '|' . $context_hex;
				break;
		}

		$secret = Crypto::resolve_site_hmac_secret( $this->hmac_secret_override );
		$digest = Crypto::hmac_sha256_hex( $rule->scope() . '|' . $rule->key_strategy() . '|' . $subject, $secret );

		return 'mc_rl_' . substr( $digest, 0, 32 );
	}
}
