<?php
/**
 * Strict administrator request DTO for saving per-locale plain-text booking terms (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Validates plain-text three-locale booking terms (`fa`, `ar`, `en`) without permitting HTML markup.
 */
final class SaveBookingTermsRequest {

	/**
	 * Localized plain-text terms (`fa`, `ar`, `en`).
	 *
	 * @var array{fa:string, ar:string, en:string}
	 */
	private array $terms;

	/**
	 * Constructor.
	 *
	 * @param array{fa:string, ar:string, en:string} $terms Localized plain-text terms.
	 */
	public function __construct( array $terms ) {
		$this->terms = $terms;
	}

	/**
	 * Parses and validates booking terms payload strictly.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws AdminInputValidationException When locales are missing/empty or contain HTML markup.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys( [ 'terms' ] );

		$terms     = $input->require_locale_map( 'terms' );
		$sanitized = [];

		foreach ( $terms as $locale => $text ) {
			$trimmed = trim( $text );
			if ( '' === $trimmed ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Locale identifier only.
				throw new AdminInputValidationException( sprintf( 'Booking terms for "%s" cannot be empty.', $locale ), 'mc_admin_invalid_input', 400, 'terms' );
			}

			if ( self::strip_tags_safe( $trimmed ) !== $trimmed ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Locale identifier only.
				throw new AdminInputValidationException( sprintf( 'Booking terms for "%s" must be plain text without HTML tags.', $locale ), 'mc_admin_invalid_input', 400, 'terms' );
			}

			$sanitized[ $locale ] = $trimmed;
		}

		return new self( $sanitized );
	}

	/**
	 * Returns validated localized terms map.
	 *
	 * @return array{fa:string, ar:string, en:string}
	 */
	public function terms(): array {
		return $this->terms;
	}

	/**
	 * Strips HTML tags cleanly in both WordPress runtime and isolated unit tests.
	 *
	 * @param string $value Candidate text.
	 * @return string
	 */
	private static function strip_tags_safe( string $value ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			return wp_strip_all_tags( $value );
		}

		return strip_tags( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Standalone PHPUnit fallback outside WordPress.
	}
}
