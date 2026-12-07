<?php
/**
 * Immutable plain-text booking terms entity matching mc_booking_terms_settings (BR-016 / DB).
 *
 * @package MahanClinic\Booking\Booking\Terms
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Terms;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Holds explicit plain-text booking terms for fa, ar, and en without acceptance persistence.
 */
final class BookingTermsRecord {

	/**
	 * Singleton row ID in mc_booking_terms_settings.
	 *
	 * @var int
	 */
	public const SETTINGS_ID = 1;

	/**
	 * Plain-text Persian terms.
	 *
	 * @var string
	 */
	private string $terms_fa;

	/**
	 * Plain-text Arabic terms.
	 *
	 * @var string
	 */
	private string $terms_ar;

	/**
	 * Plain-text English terms.
	 *
	 * @var string
	 */
	private string $terms_en;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * UTC update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param string            $terms_fa   Raw/plain Persian terms.
	 * @param string            $terms_ar   Raw/plain Arabic terms.
	 * @param string            $terms_en   Raw/plain English terms.
	 * @param DateTimeImmutable $created_at UTC creation timestamp.
	 * @param DateTimeImmutable $updated_at UTC update timestamp.
	 */
	public function __construct(
		string $terms_fa,
		string $terms_ar,
		string $terms_en,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		$utc              = new DateTimeZone( 'UTC' );
		$this->terms_fa   = self::sanitize_plain_text( $terms_fa, Localization::LOCALE_FA );
		$this->terms_ar   = self::sanitize_plain_text( $terms_ar, Localization::LOCALE_AR );
		$this->terms_en   = self::sanitize_plain_text( $terms_en, Localization::LOCALE_EN );
		$this->created_at = $created_at->setTimezone( $utc );
		$this->updated_at = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a BookingTermsRecord from an associative mc_booking_terms_settings row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws CatalogValidationException When required columns are missing.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'terms_fa', 'terms_ar', 'terms_en', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new CatalogValidationException( sprintf( 'Missing required mc_booking_terms_settings column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return new self(
			(string) $row['terms_fa'],
			(string) $row['terms_ar'],
			(string) $row['terms_en'],
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
		);
	}

	/**
	 * Normalizes and validates plain-text terms for one locale, stripping any HTML markup.
	 *
	 * @param string $raw_text Input terms text.
	 * @param string $locale   Locale identifier.
	 * @return string Validated plain-text terms.
	 * @throws CatalogValidationException When plain-text terms are empty after sanitization.
	 */
	public static function sanitize_plain_text( string $raw_text, string $locale ): string {
		$normalized = str_replace( [ "\r\n", "\r" ], "\n", $raw_text );
		$stripped   = function_exists( 'wp_strip_all_tags' )
			? (string) wp_strip_all_tags( $normalized, false )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback when WordPress is not loaded.
			: strip_tags( $normalized );
		$cleaned = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $stripped );
		$trimmed = trim( is_string( $cleaned ) ? $cleaned : $stripped );

		if ( '' === $trimmed ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier.
			throw new CatalogValidationException( sprintf( 'Plain-text booking terms for "%s" cannot be empty.', $locale ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $trimmed;
	}

	/**
	 * Returns Persian plain-text terms.
	 *
	 * @return string
	 */
	public function terms_fa(): string {
		return $this->terms_fa;
	}

	/**
	 * Returns Arabic plain-text terms.
	 *
	 * @return string
	 */
	public function terms_ar(): string {
		return $this->terms_ar;
	}

	/**
	 * Returns English plain-text terms.
	 *
	 * @return string
	 */
	public function terms_en(): string {
		return $this->terms_en;
	}

	/**
	 * Returns plain-text terms for the exact supported locale without fallback.
	 *
	 * @param string $locale Supported locale ('fa', 'ar', or 'en').
	 * @return string
	 */
	public function for_locale( string $locale ): string {
		$validated = Localization::require_supported_locale( $locale );

		if ( Localization::LOCALE_FA === $validated ) {
			return $this->terms_fa;
		}

		if ( Localization::LOCALE_AR === $validated ) {
			return $this->terms_ar;
		}

		return $this->terms_en;
	}

	/**
	 * Returns map keyed by supported locale.
	 *
	 * @return array{fa:string,ar:string,en:string}
	 */
	public function to_locale_map(): array {
		return [
			Localization::LOCALE_FA => $this->terms_fa,
			Localization::LOCALE_AR => $this->terms_ar,
			Localization::LOCALE_EN => $this->terms_en,
		];
	}

	/**
	 * Returns UTC creation timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}
}
