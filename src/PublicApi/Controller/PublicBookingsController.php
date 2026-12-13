<?php
/**
 * Guarded public booking submission controller for POST /bookings (IMP-049).
 *
 * @package MahanClinic\Booking\PublicApi\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Controller;

use MahanClinic\Booking\Booking\BookingApplicationResult;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityAuthorizationResult;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\PublicApi\Http\PublicInputValidationException;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRequestInput;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Validates documented REST submission shape, delegates DTO/CAPTCHA validation & atomic commit to BookingApplicationService,
 * and emits strictly documented safe public outcomes without direct Didar access or CRM leakage.
 */
final class PublicBookingsController extends AbstractPublicController {

	/**
	 * Allowed top-level keys on POST /bookings matching rest-schema.md and BookingApplicationService aliases.
	 *
	 * @var string[]
	 */
	private const ALLOWED_TOP_LEVEL_KEYS = [
		'serviceId',
		'service_id',
		'doctorId',
		'doctor_id',
		'slotId',
		'slot_id',
		'holdId',
		'hold_id',
		'holdToken',
		'hold_token',
		'expectedSchedulingRevision',
		'expected_scheduling_revision',
		'schedulingRevision',
		'scheduling_revision',
		'locale',
		'termsAccepted',
		'terms_accepted',
		'customer',
		'captcha',
		'captchaChallengeId',
		'captcha_challenge_id',
		'captchaAnswer',
		'captcha_answer',
		'firstName',
		'first_name',
		'lastName',
		'last_name',
		'mobile',
		'age',
		'gender',
		'extras',
		FormContextManager::FORM_TOKEN_PARAM,
	];

	/**
	 * Allowed keys inside optional nested `customer` object.
	 *
	 * @var string[]
	 */
	private const ALLOWED_CUSTOMER_KEYS = [
		'firstName',
		'first_name',
		'lastName',
		'last_name',
		'mobile',
		'age',
		'gender',
		'extras',
	];

	/**
	 * Allowed keys inside optional nested `captcha` object.
	 *
	 * @var string[]
	 */
	private const ALLOWED_CAPTCHA_KEYS = [
		'challengeId',
		'challenge_id',
		'answer',
	];

	/**
	 * Readiness, maintenance, and timezone gate.
	 *
	 * @var PublicReadinessGate
	 */
	private PublicReadinessGate $readiness_gate;

	/**
	 * Booking application orchestrator (IMP-031 / IMP-036).
	 *
	 * @var BookingApplicationService
	 */
	private BookingApplicationService $booking_app;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security       Request security middleware.
	 * @param PublicReadinessGate       $readiness_gate Readiness/maintenance/timezone gate.
	 * @param BookingApplicationService $booking_app    Booking application service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		PublicReadinessGate $readiness_gate,
		BookingApplicationService $booking_app
	) {
		parent::__construct( $security );
		$this->readiness_gate = $readiness_gate;
		$this->booking_app    = $booking_app;
	}

	/**
	 * Returns guarded handler for POST /bookings.
	 *
	 * @param SecurityPolicy $policy Context-mutation security policy (single-use CAPTCHA validated by application service).
	 * @return callable
	 */
	public function submit_booking_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input, SecurityRequest $request, SecurityAuthorizationResult $auth ) {
				unset( $request );
				$this->readiness_gate->require_ready_timezone();
				$context = $this->require_form_context( $auth );

				$input->assert_allowed_body_keys( self::ALLOWED_TOP_LEVEL_KEYS, BookingApplicationResult::OUTCOME_VALIDATION_ERROR );

				$body = $input->body_params();
				if ( [] === $body ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
					throw PublicInputValidationException::create(
						Localization::translate( 'Booking submission payload is required.' ),
						BookingApplicationResult::OUTCOME_VALIDATION_ERROR,
						400
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}

				$normalized_payload = $this->validate_and_normalize_nested_shapes( $body );
				$result             = $this->booking_app->submit_booking( $normalized_payload, $context );

				return $this->map_application_result( $result );
			}
		);
	}

	/**
	 * Validates optional nested `customer` and `captcha` objects against documented keys and flattens nested `captcha`.
	 *
	 * @param array<string, mixed> $body Top-level allowlisted request body.
	 * @return array<string, mixed>
	 * @throws PublicInputValidationException When nested `customer` or `captcha` has invalid type or unexpected keys.
	 */
	private function validate_and_normalize_nested_shapes( array $body ): array {
		if ( array_key_exists( 'customer', $body ) ) {
			if ( ! is_array( $body['customer'] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
				throw PublicInputValidationException::create(
					Localization::translate( 'Customer details must be provided as an object.' ),
					BookingApplicationResult::OUTCOME_VALIDATION_ERROR,
					400,
					'customer'
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$this->assert_allowed_nested_keys( $body['customer'], self::ALLOWED_CUSTOMER_KEYS, 'customer' );
		}

		if ( array_key_exists( 'captcha', $body ) ) {
			if ( ! is_array( $body['captcha'] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
				throw PublicInputValidationException::create(
					Localization::translate( 'Security verification payload must be an object.' ),
					BookingApplicationResult::OUTCOME_VALIDATION_ERROR,
					400,
					'captcha'
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$this->assert_allowed_nested_keys( $body['captcha'], self::ALLOWED_CAPTCHA_KEYS, 'captcha' );

			if ( ! array_key_exists( 'captcha_challenge_id', $body ) && ! array_key_exists( 'captchaChallengeId', $body ) ) {
				$body['captcha_challenge_id'] = $body['captcha']['challengeId'] ?? ( $body['captcha']['challenge_id'] ?? null );
			}

			if ( ! array_key_exists( 'captcha_answer', $body ) && ! array_key_exists( 'captchaAnswer', $body ) ) {
				$body['captcha_answer'] = $body['captcha']['answer'] ?? null;
			}
		}

		return $body;
	}

	/**
	 * Rejects any unexpected key inside nested request sections (`customer` or `captcha`).
	 *
	 * @param array<mixed> $section      Candidate nested section map.
	 * @param string[]     $allowed_keys Permitted key list.
	 * @param string       $section_name Top-level section name for safe field metadata.
	 * @return void
	 * @throws PublicInputValidationException When any key is non-string or outside the allowlist.
	 */
	private function assert_allowed_nested_keys( array $section, array $allowed_keys, string $section_name ): void {
		$permitted = array_flip( $allowed_keys );

		foreach ( array_keys( $section ) as $key ) {
			if ( ! is_string( $key ) || ! isset( $permitted[ $key ] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and section key only.
				throw PublicInputValidationException::create(
					Localization::translate( 'Request contains an unexpected parameter.' ),
					BookingApplicationResult::OUTCOME_VALIDATION_ERROR,
					400,
					is_string( $key ) ? $section_name . '.' . $key : $section_name
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/**
	 * Maps a BookingApplicationResult strictly to documented safe REST response or SafeErrorEnvelope.
	 *
	 * @param BookingApplicationResult $result Application service outcome DTO.
	 * @return PublicRestResponse|SafeErrorEnvelope
	 */
	private function map_application_result( BookingApplicationResult $result ) {
		if ( $result->is_booked() ) {
			return PublicRestResponse::ok( $result->to_public_array() );
		}

		$extra = [] === $result->field_errors() ? [] : [ 'fields' => $result->field_errors() ];

		return SafeErrorEnvelope::make(
			$result->outcome(),
			$result->message(),
			$result->http_status(),
			$extra
		);
	}
}
