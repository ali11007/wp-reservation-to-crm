<?php
/**
 * Local single-use localized arithmetic CAPTCHA challenge and verification service (BR-016 / FR-009 / IMP-036).
 *
 * @package MahanClinic\Booking\Captcha
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Captcha;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Http\CaptchaBindingInterface;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\NumeralShaper;

/**
 * Generates localized fa/ar/en arithmetic challenges and verifies/consumes them once via SingleUseCaptchaBinding.
 */
final class ArithmeticCaptchaService implements CaptchaBindingInterface {

	/**
	 * Arabic-Indic digits (U+0660..U+0669) for Arabic locale prompt rendering.
	 *
	 * @var string[]
	 */
	private const ARABIC_INDIC_DIGITS = [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];

	/**
	 * ASCII Latin digits.
	 *
	 * @var string[]
	 */
	private const ASCII_DIGITS = [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ];

	/**
	 * Context-bound single-use CAPTCHA binding.
	 *
	 * @var SingleUseCaptchaBinding
	 */
	private SingleUseCaptchaBinding $binding;

	/**
	 * Optional deterministic operand generator: (): array{left:int,op:string,right:int}.
	 *
	 * @var callable|null
	 */
	private $operand_generator;

	/**
	 * UTC Unix timestamp provider.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param SingleUseCaptchaBinding $binding           Single-use context-bound challenge store wrapper.
	 * @param callable|null           $operand_generator Optional operand generator for deterministic tests.
	 * @param callable|null           $clock             Optional UTC Unix timestamp provider.
	 */
	public function __construct(
		SingleUseCaptchaBinding $binding,
		?callable $operand_generator = null,
		?callable $clock = null
	) {
		$this->binding           = $binding;
		$this->operand_generator = $operand_generator;
		$this->clock             = $clock ?? static function (): int {
			return time();
		};
	}

	/**
	 * Issues a new localized single-use arithmetic CAPTCHA bound to the caller's FormContext.
	 *
	 * @param FormContext $context     Verified opaque browser/form context.
	 * @param string      $locale      Supported locale ('fa', 'ar', or 'en').
	 * @param int         $ttl_seconds Challenge TTL in seconds (default 300).
	 * @return CaptchaChallenge
	 * @throws InvalidArgumentException When locale or generated operands are invalid.
	 */
	public function create_challenge(
		FormContext $context,
		string $locale,
		int $ttl_seconds = SingleUseCaptchaBinding::DEFAULT_TTL_SECONDS
	): CaptchaChallenge {
		$validated_locale = Localization::require_supported_locale( $locale );
		$components       = $this->generate_operands();
		$left             = $components['left'];
		$right            = $components['right'];
		$op               = $components['op'];
		$answer           = '+' === $op ? ( $left + $right ) : ( $left - $right );

		$prompt       = self::format_prompt( $validated_locale, $left, $op, $right );
		$challenge_id = $this->binding->issue_challenge( $context, (string) $answer, $ttl_seconds );
		$now          = (int) ( $this->clock )();
		$expires_at   = ( new DateTimeImmutable( '@' . ( $now + $ttl_seconds ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );

		return new CaptchaChallenge( $challenge_id, $validated_locale, $prompt, $expires_at );
	}

	/**
	 * Verifies and atomically consumes a submitted CAPTCHA challenge, normalizing Persian/Arabic-Indic answer digits.
	 *
	 * @param SecurityRequest $request Incoming request snapshot.
	 * @param FormContext     $context Verified caller form context.
	 * @return bool|SafeErrorEnvelope True once on valid answer, or 400 captcha_invalid envelope.
	 */
	public function verify_and_consume( SecurityRequest $request, FormContext $context ) {
		$raw_challenge = $request->param( SingleUseCaptchaBinding::PARAM_CHALLENGE_ID );
		$raw_answer    = $request->param( SingleUseCaptchaBinding::PARAM_ANSWER );

		$normalized_answer = '';
		if ( is_string( $raw_answer ) || is_int( $raw_answer ) ) {
			$normalized_answer = NumeralShaper::normalize_digits_to_ascii( trim( (string) $raw_answer ) );
		}

		$normalized_request = SecurityRequest::create(
			$request->method(),
			$request->is_https(),
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $raw_challenge,
				SingleUseCaptchaBinding::PARAM_ANSWER => $normalized_answer,
			],
			$request->client_ip()
		);

		return $this->binding->verify_and_consume( $normalized_request, $context );
	}

	/**
	 * Verifies and consumes a CAPTCHA submission directly from challenge ID and answer strings.
	 *
	 * @param FormContext $context      Verified caller form context.
	 * @param string      $challenge_id Submitted challenge ID.
	 * @param string      $answer       Submitted answer (ASCII, Persian, or Arabic-Indic digits).
	 * @return bool|SafeErrorEnvelope True once on valid answer, or 400 captcha_invalid envelope.
	 */
	public function verify_and_consume_values( FormContext $context, string $challenge_id, string $answer ) {
		$request = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_id,
				SingleUseCaptchaBinding::PARAM_ANSWER => $answer,
			]
		);

		return $this->verify_and_consume( $request, $context );
	}

	/**
	 * Formats a localized arithmetic prompt for fa, ar, or en without leaking the answer.
	 *
	 * @param string $locale Validated locale code ('fa', 'ar', or 'en').
	 * @param int    $left   Left operand.
	 * @param string $op     Arithmetic operator ('+' or '-').
	 * @param int    $right  Right operand.
	 * @return string
	 */
	public static function format_prompt( string $locale, int $left, string $op, int $right ): string {
		$ascii_expr = sprintf( '%d %s %d', $left, $op, $right );

		if ( Localization::LOCALE_FA === $locale ) {
			return NumeralShaper::to_persian_digits( $ascii_expr ) . ' = ؟';
		}

		if ( Localization::LOCALE_AR === $locale ) {
			return str_replace( self::ASCII_DIGITS, self::ARABIC_INDIC_DIGITS, $ascii_expr ) . ' = ؟';
		}

		return $ascii_expr . ' = ?';
	}

	/**
	 * Generates non-negative arithmetic operands using CSPRNG random_int() or test override.
	 *
	 * @return array{left:int,op:string,right:int}
	 * @throws InvalidArgumentException When an injected operand generator returns invalid operands.
	 */
	private function generate_operands(): array {
		if ( null !== $this->operand_generator ) {
			$generated = ( $this->operand_generator )();
			if (
				! is_array( $generated )
				|| ! isset( $generated['left'], $generated['op'], $generated['right'] )
				|| ! is_int( $generated['left'] )
				|| ! is_int( $generated['right'] )
				|| ! in_array( $generated['op'], [ '+', '-' ], true )
				|| ( '-' === $generated['op'] && $generated['left'] < $generated['right'] )
			) {
				throw new InvalidArgumentException( 'Invalid CAPTCHA arithmetic operands.' );
			}

			return $generated;
		}

		$use_addition = 1 === random_int( 0, 1 );
		if ( $use_addition ) {
			return [
				'left'  => random_int( 2, 19 ),
				'op'    => '+',
				'right' => random_int( 1, 15 ),
			];
		}

		$right = random_int( 1, 12 );
		$left  = $right + random_int( 1, 15 );

		return [
			'left'  => $left,
			'op'    => '-',
			'right' => $right,
		];
	}
}
