<?php
/**
 * Single-use, context-bound CAPTCHA challenge binding implementation.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;

/**
 * Binds CAPTCHA challenges to the caller's opaque SameSite context_hash and guarantees single-use consumption.
 */
final class SingleUseCaptchaBinding implements CaptchaBindingInterface {

	/**
	 * Request parameter carrying the opaque challenge ID.
	 *
	 * @var string
	 */
	public const PARAM_CHALLENGE_ID = 'captcha_challenge_id';

	/**
	 * Request parameter carrying the submitted CAPTCHA answer.
	 *
	 * @var string
	 */
	public const PARAM_ANSWER = 'captcha_answer';

	/**
	 * Default challenge lifetime in seconds (5 minutes).
	 *
	 * @var int
	 */
	public const DEFAULT_TTL_SECONDS = 300;

	/**
	 * Domain separation tag for challenge answer HMAC.
	 *
	 * @var string
	 */
	private const CHALLENGE_DOMAIN = 'mc_captcha_v1';

	/**
	 * Single-use challenge store.
	 *
	 * @var ChallengeStoreInterface
	 */
	private ChallengeStoreInterface $store;

	/**
	 * Optional explicit HMAC secret override.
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
	 * @param ChallengeStoreInterface $store                Single-use storage implementation.
	 * @param string|null             $hmac_secret_override Optional HMAC secret override.
	 * @param callable|null           $clock                Optional UTC Unix timestamp provider.
	 */
	public function __construct(
		ChallengeStoreInterface $store,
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
	 * Issues a new single-use challenge ID bound to the caller's FormContext and expected normalized answer.
	 *
	 * @param FormContext $context         Verified caller context.
	 * @param string      $expected_answer Canonical expected answer string.
	 * @param int         $ttl_seconds     Challenge TTL in seconds.
	 * @return string Opaque challenge ID.
	 * @throws InvalidArgumentException When expected answer or TTL is invalid.
	 * @throws RuntimeException         When persisting the challenge binding fails.
	 */
	public function issue_challenge(
		FormContext $context,
		string $expected_answer,
		int $ttl_seconds = self::DEFAULT_TTL_SECONDS
	): string {
		$normalized_answer = trim( $expected_answer );
		if ( '' === $normalized_answer ) {
			throw new InvalidArgumentException( 'Expected CAPTCHA answer cannot be empty.' );
		}

		if ( $ttl_seconds < 30 ) {
			throw new InvalidArgumentException( 'CAPTCHA TTL must be at least 30 seconds.' );
		}

		$challenge_id = Crypto::generate_token( 16 );
		$storage_key  = $this->derive_storage_key( $challenge_id, $context );
		$answer_hmac  = $this->compute_answer_hmac( $challenge_id, $context, $normalized_answer );
		$now          = (int) ( $this->clock )();

		$stored = $this->store->put(
			$storage_key,
			[
				'context_hash_hex' => $context->context_hash_hex(),
				'answer_hmac'      => $answer_hmac,
				'expires_at'       => $now + $ttl_seconds,
			],
			$ttl_seconds
		);

		if ( ! $stored ) {
			throw new RuntimeException( 'Failed to persist CAPTCHA challenge binding.' );
		}

		return $challenge_id;
	}

	/**
	 * Atomically consumes and verifies a single-use CAPTCHA challenge bound to the caller's FormContext.
	 *
	 * @param SecurityRequest $request Incoming request snapshot.
	 * @param FormContext     $context Verified caller context.
	 * @return bool|SafeErrorEnvelope True when verified once, or secret-free 400 captcha_invalid envelope.
	 */
	public function verify_and_consume( SecurityRequest $request, FormContext $context ) {
		$raw_challenge = $request->param( self::PARAM_CHALLENGE_ID );
		$raw_answer    = $request->param( self::PARAM_ANSWER );

		if ( ! is_string( $raw_challenge ) || ! self::is_valid_challenge_id_format( $raw_challenge ) ) {
			return $this->deny();
		}

		// Consume the context-bound challenge immediately on presentation so replay or guessing cannot reuse it.
		$storage_key = $this->derive_storage_key( $raw_challenge, $context );
		$record      = $this->store->consume( $storage_key );
		if ( null === $record ) {
			return $this->deny();
		}

		if ( ! is_string( $raw_answer ) && ! is_int( $raw_answer ) ) {
			return $this->deny();
		}

		$normalized_answer = trim( (string) $raw_answer );
		if ( '' === $normalized_answer ) {
			return $this->deny();
		}

		if (
			! isset( $record['context_hash_hex'], $record['answer_hmac'], $record['expires_at'] )
			|| ! is_string( $record['context_hash_hex'] )
			|| ! is_string( $record['answer_hmac'] )
			|| ! is_int( $record['expires_at'] )
		) {
			return $this->deny();
		}

		$now = (int) ( $this->clock )();
		if ( $record['expires_at'] < $now ) {
			return $this->deny();
		}

		if ( ! Crypto::equals( $record['context_hash_hex'], $context->context_hash_hex() ) ) {
			return $this->deny();
		}

		$submitted_hmac = $this->compute_answer_hmac( $raw_challenge, $context, $normalized_answer );
		if ( ! Crypto::equals( $record['answer_hmac'], $submitted_hmac ) ) {
			return $this->deny();
		}

		return true;
	}

	/**
	 * Validates the syntactic shape of an opaque hex challenge ID.
	 *
	 * @param string $challenge_id Candidate challenge ID.
	 * @return bool
	 */
	public static function is_valid_challenge_id_format( string $challenge_id ): bool {
		$length = strlen( $challenge_id );
		if ( $length < 32 || $length > 128 ) {
			return false;
		}

		return ctype_xdigit( $challenge_id );
	}

	/**
	 * Derives a context-bound storage key so another browser context cannot even touch this context's challenge.
	 *
	 * @param string      $challenge_id Raw challenge ID.
	 * @param FormContext $context      Verified caller context.
	 * @return string Short transient-safe storage key (45 chars max).
	 */
	private function derive_storage_key( string $challenge_id, FormContext $context ): string {
		return 'mc_cap_' . substr( Crypto::hmac_sha256_hex( $challenge_id, $context->context_hash() ), 0, 32 );
	}

	/**
	 * Computes an HMAC-SHA256 digest binding challenge ID, context hash, and expected answer.
	 *
	 * @param string      $challenge_id Raw challenge ID.
	 * @param FormContext $context      Verified caller context.
	 * @param string      $answer       Normalized answer string.
	 * @return string 64-char hex digest.
	 */
	private function compute_answer_hmac( string $challenge_id, FormContext $context, string $answer ): string {
		$secret  = Crypto::resolve_site_hmac_secret( $this->hmac_secret_override );
		$payload = self::CHALLENGE_DOMAIN . '|' . $challenge_id . '|' . $context->context_hash_hex() . '|' . $answer;

		return Crypto::hmac_sha256_hex( $payload, $secret );
	}

	/**
	 * Returns a generic secret-free CAPTCHA error envelope.
	 *
	 * @return SafeErrorEnvelope
	 */
	private function deny(): SafeErrorEnvelope {
		return SafeErrorEnvelope::make(
			'captcha_invalid',
			Localization::translate( 'Security verification code is invalid or expired.' ),
			400
		);
	}
}
