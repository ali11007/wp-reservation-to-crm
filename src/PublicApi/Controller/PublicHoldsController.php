<?php
/**
 * Public REST controller for context-bound slot hold acquisition, same-slot refresh reuse, and release (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Controller;

use MahanClinic\Booking\Booking\Slots\SlotHoldReleaseResult;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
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

/**
 * Handles POST /holds and DELETE /holds (plus POST /holds/release alias) with zero customer/CRM leakage.
 */
final class PublicHoldsController extends AbstractPublicController {

	/**
	 * Allowed top-level payload parameters for hold acquisition.
	 *
	 * @var string[]
	 */
	private const ALLOWED_ACQUIRE_PARAMS = [
		'slotId',
		'slot_id',
		'doctorId',
		'doctor_id',
		'serviceId',
		'service_id',
		'holdId',
		'holdToken',
		'hold_token',
		'expectedSchedulingRevision',
		'expected_scheduling_revision',
		FormContextManager::FORM_TOKEN_PARAM,
	];

	/**
	 * Allowed top-level payload parameters for hold release.
	 *
	 * @var string[]
	 */
	private const ALLOWED_RELEASE_PARAMS = [
		'slotId',
		'slot_id',
		'holdId',
		'holdToken',
		'hold_token',
		'reason',
		FormContextManager::FORM_TOKEN_PARAM,
	];

	/**
	 * Readiness, maintenance, and timezone gate.
	 *
	 * @var PublicReadinessGate
	 */
	private PublicReadinessGate $readiness_gate;

	/**
	 * Atomic slot hold domain service.
	 *
	 * @var SlotHoldService
	 */
	private SlotHoldService $holds;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security       Request security middleware.
	 * @param PublicReadinessGate       $readiness_gate Readiness/maintenance/timezone gate.
	 * @param SlotHoldService           $holds          Atomic slot hold service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		PublicReadinessGate $readiness_gate,
		SlotHoldService $holds
	) {
		parent::__construct( $security );
		$this->readiness_gate = $readiness_gate;
		$this->holds          = $holds;
	}

	/**
	 * Returns handler for POST /holds (atomic acquire, same-slot refresh reuse, or same-context replacement).
	 *
	 * @param SecurityPolicy $policy Context-mutation policy with rate limit.
	 * @return callable
	 */
	public function acquire_hold_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input, SecurityRequest $request, SecurityAuthorizationResult $auth ): PublicRestResponse {
				unset( $request );
				$this->readiness_gate->require_ready_timezone();
				$context = $this->require_form_context( $auth );

				$input->assert_allowed_body_keys( self::ALLOWED_ACQUIRE_PARAMS );

				$slot_id    = $input->require_uuid( [ 'slotId', 'slot_id' ], 'invalid_slot_id', 'slotId' );
				$doctor_id  = $input->require_uuid( [ 'doctorId', 'doctor_id' ], 'invalid_doctor_id', 'doctorId' );
				$service_id = $input->optional_uuid( [ 'serviceId', 'service_id' ], 'invalid_service_id', 'serviceId' );

				$claimed_hold_token = $input->optional_token_string(
					[ 'holdId', 'holdToken', 'hold_token' ],
					'hold_invalid',
					'holdId',
					256
				);

				$expected_scheduling_revision = $input->optional_non_negative_int(
					[ 'expectedSchedulingRevision', 'expected_scheduling_revision' ],
					'expectedSchedulingRevision'
				);

				$result = $this->holds->acquire_hold(
					$slot_id,
					$doctor_id,
					$context,
					$claimed_hold_token,
					$service_id,
					$expected_scheduling_revision
				);

				$payload = $result->to_rest_array();

				return $result->is_reused()
					? PublicRestResponse::ok( $payload )
					: PublicRestResponse::created( $payload );
			}
		);
	}

	/**
	 * Returns handler for DELETE /holds and POST /holds/release (explicit cancel or selection change release).
	 *
	 * @param SecurityPolicy $policy Context-mutation policy with rate limit.
	 * @return callable
	 */
	public function release_hold_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input, SecurityRequest $request, SecurityAuthorizationResult $auth ): PublicRestResponse {
				unset( $request );
				$this->readiness_gate->require_ready_timezone();
				$context = $this->require_form_context( $auth );

				$input->assert_allowed_body_keys( self::ALLOWED_RELEASE_PARAMS );

				$slot_id    = $input->require_uuid( [ 'slotId', 'slot_id' ], 'invalid_slot_id', 'slotId' );
				$hold_token = $input->require_token_string(
					[ 'holdId', 'holdToken', 'hold_token' ],
					'hold_invalid',
					'holdId',
					256
				);

				$reason = $input->optional_token_string( [ 'reason' ], 'invalid_request', 'reason', 64 )
					?? SlotHoldReleaseResult::REASON_CANCEL;

				if ( ! in_array( $reason, SlotHoldReleaseResult::ALLOWED_REASONS, true ) ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
					throw PublicInputValidationException::create(
						Localization::translate( 'Invalid hold release reason.' ),
						'invalid_request',
						400,
						'reason'
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}

				$result = $this->holds->release_hold( $slot_id, $context, $hold_token, $reason );

				return PublicRestResponse::ok( $result->to_rest_array() );
			}
		);
	}
}
