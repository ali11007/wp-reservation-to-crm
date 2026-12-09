<?php
/**
 * Immutable local arithmetic CAPTCHA challenge DTO (BR-016 / FR-009 / IMP-036).
 *
 * @package MahanClinic\Booking\Captcha
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Captcha;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Exposes only the opaque challenge ID, localized prompt, direction, and explicit UTC expiry (never the answer).
 */
final class CaptchaChallenge {

	/**
	 * Opaque single-use hex challenge identifier.
	 *
	 * @var string
	 */
	private string $challenge_id;

	/**
	 * Supported locale code ('fa', 'ar', or 'en').
	 *
	 * @var string
	 */
	private string $locale;

	/**
	 * Localized arithmetic prompt string.
	 *
	 * @var string
	 */
	private string $prompt;

	/**
	 * UTC expiration instant for the temporary challenge record.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at_utc;

	/**
	 * Constructor.
	 *
	 * @param string            $challenge_id   Opaque challenge ID.
	 * @param string            $locale         Supported locale ('fa', 'ar', or 'en').
	 * @param string            $prompt         Localized arithmetic prompt.
	 * @param DateTimeImmutable $expires_at_utc Explicit UTC expiry instant.
	 */
	public function __construct(
		string $challenge_id,
		string $locale,
		string $prompt,
		DateTimeImmutable $expires_at_utc
	) {
		$this->challenge_id   = $challenge_id;
		$this->locale         = Localization::require_supported_locale( $locale );
		$this->prompt         = $prompt;
		$this->expires_at_utc = $expires_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Returns opaque challenge ID.
	 *
	 * @return string
	 */
	public function challenge_id(): string {
		return $this->challenge_id;
	}

	/**
	 * Returns supported locale code.
	 *
	 * @return string
	 */
	public function locale(): string {
		return $this->locale;
	}

	/**
	 * Returns text direction ('rtl' or 'ltr') for the challenge locale.
	 *
	 * @return string
	 */
	public function direction(): string {
		return Localization::direction( $this->locale );
	}

	/**
	 * Returns localized arithmetic challenge prompt.
	 *
	 * @return string
	 */
	public function prompt(): string {
		return $this->prompt;
	}

	/**
	 * Returns explicit UTC expiration timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function expires_at_utc(): DateTimeImmutable {
		return $this->expires_at_utc;
	}

	/**
	 * Serializes public challenge fields without leaking any answer or context secret.
	 *
	 * @return array{challenge_id:string,locale:string,direction:string,prompt:string,expires_at:string}
	 */
	public function to_array(): array {
		return [
			'challenge_id' => $this->challenge_id,
			'locale'       => $this->locale,
			'direction'    => $this->direction(),
			'prompt'       => $this->prompt,
			'expires_at'   => InstantCodec::format_api_utc( $this->expires_at_utc ),
		];
	}
}
