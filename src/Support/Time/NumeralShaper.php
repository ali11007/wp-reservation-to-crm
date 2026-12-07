<?php
/**
 * Pure character-level Persian/Arabic-Indic and ASCII digit shaping helpers (TZ §6).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

/**
 * Converts numerals independently of calendar-system and timezone arithmetic.
 */
final class NumeralShaper {

	/**
	 * Eastern Arabic / Persian digits (U+06F0..U+06F9).
	 *
	 * @var string[]
	 */
	private const PERSIAN_DIGITS = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];

	/**
	 * Western Arabic / Arabic-Indic digits (U+0660..U+0669).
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
	 * Normalizes Persian and Arabic-Indic digits to ASCII digits without performing any calendar/timezone logic.
	 *
	 * @param string $input Input text containing Latin, Persian, or Arabic-Indic digits.
	 * @return string Text with normalized ASCII digits.
	 */
	public static function normalize_digits_to_ascii( string $input ): string {
		$step1 = str_replace( self::PERSIAN_DIGITS, self::ASCII_DIGITS, $input );

		return str_replace( self::ARABIC_INDIC_DIGITS, self::ASCII_DIGITS, $step1 );
	}

	/**
	 * Shapes ASCII digits into Persian numerals for presentation-only output.
	 *
	 * @param string $ascii_text ASCII-digit text (e.g. '1404/12/29' or '14:30').
	 * @return string Text with Persian numerals.
	 */
	public static function to_persian_digits( string $ascii_text ): string {
		return str_replace( self::ASCII_DIGITS, self::PERSIAN_DIGITS, $ascii_text );
	}
}
