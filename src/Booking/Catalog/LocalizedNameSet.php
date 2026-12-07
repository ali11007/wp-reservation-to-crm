<?php
/**
 * Explicit three-locale text set (fa, ar, en) without cross-locale fallback (BR-003 / BR-004).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Localization;

/**
 * Enforces explicit non-empty Persian, Arabic, and English strings up to 191 characters.
 */
final class LocalizedNameSet {

	/**
	 * Maximum VARCHAR(191) character length matching database-design.md.
	 *
	 * @var int
	 */
	public const MAX_LENGTH = 191;

	/**
	 * Persian string.
	 *
	 * @var string
	 */
	private string $fa;

	/**
	 * Arabic string.
	 *
	 * @var string
	 */
	private string $ar;

	/**
	 * English string.
	 *
	 * @var string
	 */
	private string $en;

	/**
	 * Constructor.
	 *
	 * @param string $fa Persian text.
	 * @param string $ar Arabic text.
	 * @param string $en English text.
	 * @throws CatalogValidationException When any locale text is empty, contains control chars, or exceeds 191 chars.
	 */
	public function __construct( string $fa, string $ar, string $en ) {
		$this->fa = self::sanitize_and_validate( $fa, Localization::LOCALE_FA );
		$this->ar = self::sanitize_and_validate( $ar, Localization::LOCALE_AR );
		$this->en = self::sanitize_and_validate( $en, Localization::LOCALE_EN );
	}

	/**
	 * Builds a LocalizedNameSet from an associative array keyed by 'fa', 'ar', and 'en'.
	 *
	 * @param array<string, mixed> $input Input map.
	 * @return self
	 * @throws CatalogValidationException When any locale key is missing or invalid.
	 */
	public static function from_array( array $input ): self {
		foreach ( Localization::SUPPORTED_LOCALES as $locale ) {
			if ( ! isset( $input[ $locale ] ) || ! is_string( $input[ $locale ] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier in internal domain exception.
				throw new CatalogValidationException( sprintf( 'Missing explicit "%s" translation.', $locale ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return new self(
			(string) $input[ Localization::LOCALE_FA ],
			(string) $input[ Localization::LOCALE_AR ],
			(string) $input[ Localization::LOCALE_EN ]
		);
	}

	/**
	 * Returns Persian text.
	 *
	 * @return string
	 */
	public function fa(): string {
		return $this->fa;
	}

	/**
	 * Returns Arabic text.
	 *
	 * @return string
	 */
	public function ar(): string {
		return $this->ar;
	}

	/**
	 * Returns English text.
	 *
	 * @return string
	 */
	public function en(): string {
		return $this->en;
	}

	/**
	 * Returns the explicit translation for the exact requested locale without fallback.
	 *
	 * @param string $locale Supported locale code ('fa', 'ar', or 'en').
	 * @return string
	 * @throws CatalogValidationException When locale is unsupported.
	 */
	public function for_locale( string $locale ): string {
		try {
			return Localization::select_explicit_localized_value( $this->to_array(), $locale );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Returns an associative map keyed by fa, ar, en.
	 *
	 * @return array{fa:string,ar:string,en:string}
	 */
	public function to_array(): array {
		return [
			Localization::LOCALE_FA => $this->fa,
			Localization::LOCALE_AR => $this->ar,
			Localization::LOCALE_EN => $this->en,
		];
	}

	/**
	 * Validates and trims a single localized string.
	 *
	 * @param string $value  Raw value.
	 * @param string $locale Locale identifier.
	 * @return string
	 * @throws CatalogValidationException When empty, contains control chars, or exceeds 191 characters.
	 */
	private static function sanitize_and_validate( string $value, string $locale ): string {
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier in internal domain exception.
			throw new CatalogValidationException( sprintf( 'Translation for "%s" cannot be empty.', $locale ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $trimmed ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier in internal domain exception.
			throw new CatalogValidationException( sprintf( 'Translation for "%s" contains invalid control characters.', $locale ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $trimmed, 'UTF-8' ) : strlen( $trimmed );
		if ( $len > self::MAX_LENGTH ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier in internal domain exception.
			throw new CatalogValidationException( sprintf( 'Translation for "%s" exceeds 191 characters.', $locale ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $trimmed;
	}
}
