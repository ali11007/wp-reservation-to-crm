<?php
/**
 * Public REST controller exposing readiness-gated active services, doctors, availability slots, and session bootstrap (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Controller;

use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\PublicApi\Http\PublicCatalogSerializer;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRequestInput;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Handles GET /services, GET /services/{serviceId}/doctors, and GET /doctors/{doctorId}/slots.
 */
final class PublicCatalogAndSlotsController extends AbstractPublicController {

	/**
	 * Readiness, maintenance, and timezone gate.
	 *
	 * @var PublicReadinessGate
	 */
	private PublicReadinessGate $readiness_gate;

	/**
	 * Service catalog domain service.
	 *
	 * @var ServiceDomainService
	 */
	private ServiceDomainService $services;

	/**
	 * Service-doctor assignment service.
	 *
	 * @var ServiceDoctorAssignmentService
	 */
	private ServiceDoctorAssignmentService $assignments;

	/**
	 * Localized plain-text booking terms service.
	 *
	 * @var BookingTermsService
	 */
	private BookingTermsService $terms;

	/**
	 * Public availability grid service.
	 *
	 * @var PublicAvailabilityService
	 */
	private PublicAvailabilityService $availability;

	/**
	 * Form context & CSRF token manager.
	 *
	 * @var FormContextManager
	 */
	private FormContextManager $form_context_manager;

	/**
	 * Public catalog serializer.
	 *
	 * @var PublicCatalogSerializer
	 */
	private PublicCatalogSerializer $serializer;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware      $security             Request security middleware.
	 * @param PublicReadinessGate            $readiness_gate       Readiness/maintenance/timezone gate.
	 * @param ServiceDomainService           $services             Service catalog domain service.
	 * @param ServiceDoctorAssignmentService $assignments          Service-doctor assignment service.
	 * @param BookingTermsService            $terms                Plain-text terms service.
	 * @param PublicAvailabilityService      $availability         Public availability service.
	 * @param FormContextManager             $form_context_manager Form context and token manager.
	 * @param PublicCatalogSerializer|null   $serializer           Optional public catalog serializer.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		PublicReadinessGate $readiness_gate,
		ServiceDomainService $services,
		ServiceDoctorAssignmentService $assignments,
		BookingTermsService $terms,
		PublicAvailabilityService $availability,
		FormContextManager $form_context_manager,
		?PublicCatalogSerializer $serializer = null
	) {
		parent::__construct( $security );
		$this->readiness_gate       = $readiness_gate;
		$this->services             = $services;
		$this->assignments          = $assignments;
		$this->terms                = $terms;
		$this->availability         = $availability;
		$this->form_context_manager = $form_context_manager;
		$this->serializer           = $serializer ?? new PublicCatalogSerializer();
	}

	/**
	 * Returns handler for GET /services (also bootstrapping or preserving mc_booking_ctx and issuing a bound formToken).
	 *
	 * @param SecurityPolicy $policy Public read security policy (including route rate limit).
	 * @return callable
	 */
	public function list_services_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input, SecurityRequest $request ): PublicRestResponse {
				$site_timezone = $this->readiness_gate->require_ready_timezone();
				$locale        = $input->optional_locale( [ 'locale' ] );

				$context_bootstrap = $this->resolve_or_issue_context( $request );
				$services          = [];

				foreach ( $this->services->list_active_for_public() as $service ) {
					$published_extras = $this->services->published_extras_for_service( $service );
					$services[]       = $this->serializer->serialize_service( $service, $published_extras );
				}

				$terms = $this->load_localized_terms( $locale );

				return PublicRestResponse::ok(
					[
						'services'     => $services,
						'terms'        => $terms,
						'siteTimezone' => $site_timezone,
						'formToken'    => $context_bootstrap['form_token'],
					],
					$context_bootstrap['headers']
				);
			}
		);
	}

	/**
	 * Returns handler for GET /services/{service_id}/doctors.
	 *
	 * @param SecurityPolicy $policy Public read security policy (including route rate limit).
	 * @return callable
	 */
	public function list_service_doctors_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input ) {
				$this->readiness_gate->require_ready_timezone();

				$service_id = $input->require_uuid(
					[ 'service_id', 'serviceId' ],
					'invalid_service_id',
					'serviceId'
				);

				$service = $this->services->find_active_for_public( $service_id );
				if ( null === $service ) {
					return SafeErrorEnvelope::make(
						'service_not_found',
						Localization::translate( 'Selected service is not available.' ),
						404
					);
				}

				$doctors = $this->assignments->list_eligible_doctors_for_service_public( $service->service_id() );

				return PublicRestResponse::ok(
					[
						'serviceId' => $service->service_id(),
						'doctors'   => $this->serializer->serialize_doctors( $doctors ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for GET /doctors/{doctor_id}/slots.
	 *
	 * @param SecurityPolicy $policy Public read security policy (including route rate limit).
	 * @return callable
	 */
	public function list_doctor_slots_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input ): PublicRestResponse {
				$this->readiness_gate->require_ready_timezone();

				$doctor_id  = $input->require_uuid(
					[ 'doctor_id', 'doctorId' ],
					'invalid_doctor_id',
					'doctorId'
				);
				$service_id = $input->optional_uuid(
					[ 'service_id', 'serviceId' ],
					'invalid_service_id',
					'serviceId'
				);

				$grid = $this->availability->get_doctor_availability( $doctor_id, $service_id );

				return PublicRestResponse::ok( $grid->to_rest_array() );
			}
		);
	}

	/**
	 * Preserves an existing valid context cookie across page refresh (issuing a fresh bound form token),
	 * or mints a new HttpOnly SameSite=Lax/Strict cookie when absent or invalid.
	 *
	 * @param SecurityRequest $request Incoming request snapshot.
	 * @return array{form_token:string,headers:array<string, string>}
	 */
	private function resolve_or_issue_context( SecurityRequest $request ): array {
		$existing_cookie = $request->cookie( $this->form_context_manager->cookie_name() );
		if ( is_string( $existing_cookie ) && '' !== $existing_cookie ) {
			$verified = $this->form_context_manager->verify_context( $request, false );
			if ( $verified instanceof FormContext ) {
				return [
					'form_token' => $this->form_context_manager->issue_form_token( $verified->context_hash() ),
					'headers'    => [],
				];
			}
		}

		$issued = $this->form_context_manager->issue_context();

		return [
			'form_token' => $issued['form_token'],
			'headers'    => [
				'Set-Cookie' => PublicRestResponse::format_set_cookie_header(
					$issued['cookie_name'],
					$issued['raw_cookie_value'],
					$issued['cookie_attributes']
				),
			],
		];
	}

	/**
	 * Reads localized plain-text booking terms without cross-locale fallback.
	 *
	 * @param string|null $locale Optional specific locale (`fa`, `ar`, `en`).
	 * @return array<string, string|null>
	 */
	private function load_localized_terms( ?string $locale ): array {
		if ( null !== $locale ) {
			return [
				$locale => $this->terms->get_terms_for_locale( $locale ),
			];
		}

		$terms = [];
		foreach ( Localization::SUPPORTED_LOCALES as $supported ) {
			$terms[ $supported ] = $this->terms->get_terms_for_locale( $supported );
		}

		return $terms;
	}
}
