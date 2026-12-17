<?php
/**
 * Translates domain and validation exceptions into safe, localized public REST error envelopes (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityException;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use Throwable;

/**
 * Normalizes public booking exceptions into secret-free SafeErrorEnvelope or WP_Error instances.
 */
final class PublicErrorMapper {

	/**
	 * Converts a Throwable into a WordPress WP_Error or SafeErrorEnvelope depending on runtime availability.
	 *
	 * @param Throwable $exception Raised public boundary exception.
	 * @return \WP_Error|SafeErrorEnvelope
	 */
	public static function to_response( Throwable $exception ) {
		return self::envelope_to_boundary( self::to_envelope( $exception ) );
	}

	/**
	 * Converts a SafeErrorEnvelope into WP_Error when WordPress REST runtime is active.
	 *
	 * @param SafeErrorEnvelope $envelope Safe error envelope.
	 * @return \WP_Error|SafeErrorEnvelope
	 */
	public static function envelope_to_boundary( SafeErrorEnvelope $envelope ) {
		if ( class_exists( \WP_Error::class ) ) {
			return $envelope->to_wp_error();
		}

		return $envelope;
	}

	/**
	 * Maps a Throwable into a redacted, localized SafeErrorEnvelope.
	 *
	 * @param Throwable $exception Raised exception.
	 * @return SafeErrorEnvelope
	 */
	public static function to_envelope( Throwable $exception ): SafeErrorEnvelope {
		if ( $exception instanceof PublicInputValidationException ) {
			return $exception->to_safe_envelope();
		}

		if ( $exception instanceof PublicAvailabilityException ) {
			return $exception->to_safe_envelope();
		}

		if ( $exception instanceof SlotHoldException ) {
			return $exception->to_safe_envelope();
		}

		if ( $exception instanceof TimezoneConfigurationException ) {
			return SafeErrorEnvelope::make(
				$exception->error_code(),
				Localization::translate( 'Booking is temporarily unavailable while site timezone settings are being verified.' ),
				503
			);
		}

		if ( $exception instanceof CatalogValidationException ) {
			$status = (int) $exception->getCode();
			$status = $status >= 400 && $status <= 599 ? $status : 400;

			return SafeErrorEnvelope::make(
				'invalid_request',
				Localization::translate( 'Invalid booking catalog request.' ),
				$status
			);
		}

		if ( $exception instanceof InvalidArgumentException ) {
			return SafeErrorEnvelope::make(
				'invalid_request',
				Localization::translate( 'Invalid request parameters.' ),
				400
			);
		}

		if ( $exception instanceof UtcSessionException ) {
			return SafeErrorEnvelope::from_throwable( $exception );
		}

		return SafeErrorEnvelope::from_throwable( $exception );
	}
}
