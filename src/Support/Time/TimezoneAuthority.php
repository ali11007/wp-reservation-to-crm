<?php
/**
 * Authoritative WordPress IANA timezone validator and mirror-gating service (TZ §1).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use DateTimeZone;
use MahanClinic\Booking\Support\NonSecretConfig;
use Throwable;

/**
 * Enforces WordPress wp_timezone_string() as sole IANA timezone authority and blocks scheduling on fixed offsets or mirror mismatch.
 */
final class TimezoneAuthority {

	/**
	 * Non-secret configuration reading wp_timezone_string() without PHP/OS timezone fallback.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * Cached map of canonical IANA timezone identifiers.
	 *
	 * @var array<string, bool>|null
	 */
	private static ?array $iana_identifiers = null;

	/**
	 * Constructor.
	 *
	 * @param NonSecretConfig|null $config Optional NonSecretConfig override.
	 */
	public function __construct( ?NonSecretConfig $config = null ) {
		$this->config = $config ?? new NonSecretConfig();
	}

	/**
	 * Validates an explicit IANA timezone identifier, rejecting empty strings, fixed offsets, and abbreviations.
	 *
	 * @param string $raw_timezone Candidate timezone identifier.
	 * @return DateTimeZone
	 * @throws TimezoneConfigurationException When missing, fixed-offset, or invalid IANA identifier.
	 */
	public static function validate_iana_identifier( string $raw_timezone ): DateTimeZone {
		$trimmed = trim( $raw_timezone );

		if ( '' === $trimmed ) {
			$state = new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_MISSING,
				'',
				'',
				null
			);
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Site timezone is not configured. Select an IANA timezone in WordPress General Settings.'
			);
		}

		if ( self::is_fixed_offset_string( $trimmed ) ) {
			$state = new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_FIXED_OFFSET,
				$trimmed,
				'',
				null
			);
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Fixed UTC offset timezones are not supported for scheduling. Configure an IANA timezone (e.g. Asia/Tehran) in WordPress General Settings.'
			);
		}

		if ( ! self::is_canonical_iana_identifier( $trimmed ) ) {
			$state = new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_INVALID_IANA,
				$trimmed,
				'',
				null
			);
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Configured site timezone is not a valid canonical IANA timezone identifier.'
			);
		}

		try {
			$tz = new DateTimeZone( $trimmed );
		} catch ( Throwable $exception ) {
			unset( $exception );
			$state = new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_INVALID_IANA,
				$trimmed,
				'',
				null
			);
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Configured site timezone could not be resolved as an IANA DateTimeZone.'
			);
		}

		if ( $tz->getName() !== $trimmed ) {
			$state = new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_INVALID_IANA,
				$trimmed,
				'',
				null
			);
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Configured site timezone must use its canonical IANA identifier.'
			);
		}

		return $tz;
	}

	/**
	 * Reads and validates the authoritative WordPress site timezone without falling back to PHP/OS timezone.
	 *
	 * @return DateTimeZone
	 * @throws TimezoneConfigurationException When WordPress timezone is missing, fixed-offset, or non-IANA.
	 */
	public function require_configured_timezone(): DateTimeZone {
		return self::validate_iana_identifier( $this->config->wp_timezone_string() );
	}

	/**
	 * Evaluates WordPress timezone validity and mirror equality without throwing.
	 *
	 * @param string|null $stored_mirror_timezone Value stored in mc_scheduling_settings.site_timezone.
	 * @return TimezoneGateState
	 */
	public function evaluate_gate( ?string $stored_mirror_timezone ): TimezoneGateState {
		$raw_wp     = $this->config->wp_timezone_string();
		$raw_mirror = null !== $stored_mirror_timezone ? trim( $stored_mirror_timezone ) : '';

		try {
			$wp_tz = self::validate_iana_identifier( $raw_wp );
		} catch ( TimezoneConfigurationException $exception ) {
			$base = $exception->gate_state();

			return new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				$base->reason(),
				$base->wp_timezone(),
				$raw_mirror,
				null
			);
		}

		if ( '' === $raw_mirror ) {
			return new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_MIRROR_MISSING,
				$wp_tz->getName(),
				'',
				$wp_tz
			);
		}

		if ( $raw_mirror !== $wp_tz->getName() ) {
			return new TimezoneGateState(
				false,
				TimezoneConfigurationException::ERROR_CODE,
				TimezoneGateState::REASON_MIRROR_MISMATCH,
				$wp_tz->getName(),
				$raw_mirror,
				$wp_tz
			);
		}

		return new TimezoneGateState(
			true,
			'ok',
			TimezoneGateState::REASON_OK,
			$wp_tz->getName(),
			$raw_mirror,
			$wp_tz
		);
	}

	/**
	 * Requires both a valid WordPress IANA timezone and an exact match with mc_scheduling_settings.site_timezone.
	 *
	 * @param string|null $stored_mirror_timezone Value stored in mc_scheduling_settings.site_timezone.
	 * @return DateTimeZone Validated site timezone.
	 * @throws TimezoneConfigurationException When WordPress timezone is invalid or disagrees with the stored mirror.
	 */
	public function require_matching_mirror( ?string $stored_mirror_timezone ): DateTimeZone {
		$state = $this->evaluate_gate( $stored_mirror_timezone );
		$tz    = $state->timezone();

		if ( $state->is_healthy() && null !== $tz ) {
			return $tz;
		}

		if ( TimezoneGateState::REASON_MIRROR_MISSING === $state->reason() ) {
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'Scheduling timezone mirror is uninitialized. Initialize or confirm scheduling settings first.'
			);
		}

		if ( TimezoneGateState::REASON_MIRROR_MISMATCH === $state->reason() ) {
			throw new TimezoneConfigurationException(
				$state, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive gate state object.
				'WordPress site timezone changed and requires controlled scheduling timezone migration before scheduling can resume.'
			);
		}

		// Re-run validation to preserve exact missing/fixed_offset/invalid_iana error message.
		return $this->require_configured_timezone();
	}

	/**
	 * Returns whether scheduling maintenance mode is enabled in non-secret options.
	 *
	 * @return bool
	 */
	public function is_maintenance_mode(): bool {
		return $this->config->is_maintenance_mode();
	}

	/**
	 * Checks whether a timezone string represents a fixed UTC/GMT offset (e.g. +03:30, -05:00, UTC+3, GMT-4).
	 *
	 * @param string $timezone_string Candidate timezone string.
	 * @return bool
	 */
	public static function is_fixed_offset_string( string $timezone_string ): bool {
		if ( 1 === preg_match( '/^[+-]\d{1,2}(?::?\d{2})?$/', $timezone_string ) ) {
			return true;
		}

		if ( 1 === preg_match( '/^(?:UTC|GMT)[+-]/i', $timezone_string ) ) {
			return true;
		}

		if ( 1 === preg_match( '/^Etc\/GMT[+-]/i', $timezone_string ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Checks whether a timezone string exists in PHP's canonical IANA timezone identifier table.
	 *
	 * @param string $timezone_string Candidate timezone string.
	 * @return bool
	 */
	public static function is_canonical_iana_identifier( string $timezone_string ): bool {
		if ( null === self::$iana_identifiers ) {
			self::$iana_identifiers = array_fill_keys( DateTimeZone::listIdentifiers( DateTimeZone::ALL ), true );
		}

		return isset( self::$iana_identifiers[ $timezone_string ] );
	}
}
