<?php
/**
 * Translates domain and validation exceptions into safe, secret-free administrator HTTP error responses (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactException;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsException;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationException;
use MahanClinic\Booking\Booking\Slots\NeedsReviewFinalizationException;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapException;
use MahanClinic\Booking\Didar\Settings\DidarSettingsException;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use Throwable;

/**
 * Maps domain exceptions to non-leaky SafeErrorEnvelope or WP_Error objects with explicit HTTP statuses.
 */
final class AdminErrorMapper {

	/**
	 * Converts a Throwable into a WordPress WP_Error or SafeErrorEnvelope depending on runtime availability.
	 *
	 * @param Throwable $exception Raised domain or validation exception.
	 * @return \WP_Error|SafeErrorEnvelope
	 */
	public static function to_response( Throwable $exception ) {
		$envelope = self::to_envelope( $exception );

		if ( class_exists( \WP_Error::class ) ) {
			return $envelope->to_wp_error();
		}

		return $envelope;
	}

	/**
	 * Converts a Throwable into a redacted SafeErrorEnvelope.
	 *
	 * @param Throwable $exception Raised exception.
	 * @return SafeErrorEnvelope
	 */
	public static function to_envelope( Throwable $exception ): SafeErrorEnvelope {
		if ( $exception instanceof AdminInputValidationException ) {
			$data = null !== $exception->field() ? [ 'field' => $exception->field() ] : [];

			return SafeErrorEnvelope::make(
				$exception->error_code(),
				$exception->getMessage(),
				$exception->status_code(),
				$data
			);
		}

		if ( $exception instanceof DoctorCalendarException ) {
			return self::map_doctor_calendar_exception( $exception );
		}

		if ( $exception instanceof CalendarDraftException ) {
			return self::map_calendar_draft_exception( $exception );
		}

		if ( $exception instanceof NeedsReviewFinalizationException ) {
			$status = (int) $exception->getCode();
			$status = $status >= 400 && $status < 600 ? $status : 400;

			return SafeErrorEnvelope::make(
				'mc_' . $exception->error_code(),
				$exception->getMessage(),
				$status
			);
		}

		if ( $exception instanceof CatalogImpactException ) {
			return self::map_catalog_impact_exception( $exception );
		}

		if ( $exception instanceof CatalogValidationException ) {
			return self::map_catalog_validation_exception( $exception );
		}

		if ( $exception instanceof DidarSettingsException ) {
			$status = 403 === (int) $exception->getCode() ? 403 : 400;
			$code   = 403 === $status ? 'mc_forbidden' : 'mc_didar_settings_invalid';

			return SafeErrorEnvelope::make( $code, $exception->getMessage(), $status );
		}

		if ( $exception instanceof DidarFieldMapException ) {
			$status = 403 === (int) $exception->getCode() ? 403 : 409;
			$code   = 403 === $status ? 'mc_forbidden' : 'mc_didar_field_map_invalid';

			return SafeErrorEnvelope::make( $code, $exception->getMessage(), $status );
		}

		if ( $exception instanceof SchedulingSettingsException ) {
			$data    = [];
			$warning = $exception->warning();
			if ( null !== $warning ) {
				$data['warning'] = $warning->to_array();
			}

			return SafeErrorEnvelope::make(
				'mc_' . $exception->error_code(),
				$exception->getMessage(),
				$exception->status_code(),
				$data
			);
		}

		if ( $exception instanceof TimezoneMigrationException ) {
			$data    = [];
			$preview = $exception->preview();
			if ( null !== $preview ) {
				$data['preview'] = $preview->to_array();
			}

			return SafeErrorEnvelope::make(
				'mc_' . $exception->error_code(),
				$exception->getMessage(),
				$exception->status_code(),
				$data
			);
		}

		if ( $exception instanceof TimezoneConfigurationException ) {
			return SafeErrorEnvelope::make(
				'mc_' . $exception->error_code(),
				$exception->getMessage(),
				409,
				[ 'gate_state' => $exception->gate_state()->to_diagnostic_array() ]
			);
		}

		if ( $exception instanceof TimeException ) {
			return SafeErrorEnvelope::make(
				'mc_scheduling_invalid_input',
				$exception->getMessage(),
				400
			);
		}

		if ( $exception instanceof InvalidArgumentException ) {
			return SafeErrorEnvelope::make(
				'mc_admin_invalid_input',
				$exception->getMessage(),
				400
			);
		}

		if ( $exception instanceof UtcSessionException ) {
			return SafeErrorEnvelope::from_throwable( $exception );
		}

		return SafeErrorEnvelope::internal_error();
	}

	/**
	 * Maps CatalogImpactException with optional non-sensitive warning summary.
	 *
	 * @param CatalogImpactException $exception Catalog impact domain exception.
	 * @return SafeErrorEnvelope
	 */
	private static function map_catalog_impact_exception( CatalogImpactException $exception ): SafeErrorEnvelope {
		$status  = (int) $exception->getCode();
		$status  = $status >= 400 && $status < 600 ? $status : 400;
		$data    = [];
		$warning = $exception->warning();
		if ( null !== $warning ) {
			$data['warning'] = $warning->to_array();
		}

		return SafeErrorEnvelope::make(
			'mc_' . $exception->error_code(),
			$exception->getMessage(),
			$status,
			$data
		);
	}

	/**
	 * Maps CatalogValidationException distinguishing capability denials, missing records, and validation errors.
	 *
	 * @param CatalogValidationException $exception Validation exception.
	 * @return SafeErrorEnvelope
	 */
	private static function map_catalog_validation_exception( CatalogValidationException $exception ): SafeErrorEnvelope {
		$code_int = (int) $exception->getCode();
		$message  = $exception->getMessage();

		if ( 403 === $code_int ) {
			return SafeErrorEnvelope::make( 'mc_forbidden', $message, 403 );
		}

		if ( false !== stripos( $message, 'not found' ) ) {
			return SafeErrorEnvelope::make( 'mc_not_found', $message, 404 );
		}

		return SafeErrorEnvelope::make( 'mc_catalog_validation_error', $message, 400 );
	}

	/**
	 * Builds a redacted 409 calendar_conflict response carrying current revisions and canonical reload URL/path.
	 *
	 * @param DoctorCalendarException $exception Calendar conflict domain exception.
	 * @param string                  $doctor_id Canonical doctor UUID string.
	 * @return SafeErrorEnvelope
	 */
	public static function calendar_conflict_envelope( DoctorCalendarException $exception, string $doctor_id ): SafeErrorEnvelope {
		return SafeErrorEnvelope::make(
			'mc_' . $exception->error_code(),
			$exception->getMessage(),
			$exception->status_code(),
			[
				'current_revision'            => $exception->current_revision(),
				'current_scheduling_revision' => $exception->current_scheduling_revision(),
				'reload_path'                 => '/mahan-clinic/v1/admin/doctors/' . $doctor_id . '/calendar',
			]
		);
	}

	/**
	 * Maps DoctorCalendarException preserving 409 calendar_conflict revision metadata without draft/hold leaks.
	 *
	 * @param DoctorCalendarException $exception Calendar domain exception.
	 * @return SafeErrorEnvelope
	 */
	private static function map_doctor_calendar_exception( DoctorCalendarException $exception ): SafeErrorEnvelope {
		$data = [];
		if ( DoctorCalendarException::CODE_CONFLICT === $exception->error_code() ) {
			$data = [
				'current_revision'            => $exception->current_revision(),
				'current_scheduling_revision' => $exception->current_scheduling_revision(),
			];
		}

		return SafeErrorEnvelope::make(
			'mc_' . $exception->error_code(),
			$exception->getMessage(),
			$exception->status_code(),
			$data
		);
	}

	/**
	 * Maps CalendarDraftException preserving 409 draft_conflict revision metadata without exposing other admins' drafts.
	 *
	 * @param CalendarDraftException $exception Calendar draft domain exception.
	 * @return SafeErrorEnvelope
	 */
	private static function map_calendar_draft_exception( CalendarDraftException $exception ): SafeErrorEnvelope {
		$data = [];
		if ( null !== $exception->current_draft_revision() ) {
			$data['current_draft_revision'] = $exception->current_draft_revision();
		}

		return SafeErrorEnvelope::make(
			'mc_' . $exception->error_code(),
			$exception->getMessage(),
			$exception->status_code(),
			$data
		);
	}
}
