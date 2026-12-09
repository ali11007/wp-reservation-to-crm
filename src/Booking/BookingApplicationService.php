<?php
/**
 * Booking application service orchestrating validation, atomic commit lease, Didar Person/Deal sequence, and safe local outcomes (IMP-031).
 *
 * @package MahanClinic\Booking\Booking
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Slots\BookingCommitException;
use MahanClinic\Booking\Booking\Slots\BookingCommitLease;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsRequest;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Booking\Validation\PublicBookingValidationException;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterInterface;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\Uuid;
use Throwable;

/**
 * Enforces no Didar HTTP prior to local commit lease, single Person->Deal execution, and safe outcomes without CRM leaks.
 */
final class BookingApplicationService {

	/**
	 * Local integration readiness evaluator (zero network calls).
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $readiness;

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Service repository.
	 *
	 * @var ServiceRepository
	 */
	private ServiceRepository $services;

	/**
	 * Public details and single-use CAPTCHA validator.
	 *
	 * @var PublicBookingDetailsValidator
	 */
	private PublicBookingDetailsValidator $details_validator;

	/**
	 * Atomic booking commit lease service.
	 *
	 * @var BookingCommitService
	 */
	private BookingCommitService $commit_service;

	/**
	 * Person resolution policy service.
	 *
	 * @var PersonResolutionService
	 */
	private PersonResolutionService $person_resolver;

	/**
	 * Deal payload mapper.
	 *
	 * @var DealPayloadMapper
	 */
	private DealPayloadMapper $deal_mapper;

	/**
	 * Didar CRM adapter boundary.
	 *
	 * @var DidarAdapterInterface
	 */
	private DidarAdapterInterface $didar_adapter;

	/**
	 * Optional redacted operational incident logger.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * Constructor.
	 *
	 * @param IntegrationReadinessEvaluator $readiness         Local readiness gate evaluator.
	 * @param DoctorRepository              $doctors           Doctor repository.
	 * @param ServiceRepository             $services          Service repository.
	 * @param PublicBookingDetailsValidator $details_validator Public details & CAPTCHA validator.
	 * @param BookingCommitService          $commit_service    Atomic commit lease & outcome service.
	 * @param PersonResolutionService       $person_resolver   Didar Person resolution policy service.
	 * @param DealPayloadMapper             $deal_mapper       Didar Deal payload mapper.
	 * @param DidarAdapterInterface         $didar_adapter     Didar adapter boundary.
	 * @param IncidentLogger|null           $incident_logger   Optional redacted incident logger.
	 */
	public function __construct(
		IntegrationReadinessEvaluator $readiness,
		DoctorRepository $doctors,
		ServiceRepository $services,
		PublicBookingDetailsValidator $details_validator,
		BookingCommitService $commit_service,
		PersonResolutionService $person_resolver,
		DealPayloadMapper $deal_mapper,
		DidarAdapterInterface $didar_adapter,
		?IncidentLogger $incident_logger = null
	) {
		$this->readiness         = $readiness;
		$this->doctors           = $doctors;
		$this->services          = $services;
		$this->details_validator = $details_validator;
		$this->commit_service    = $commit_service;
		$this->person_resolver   = $person_resolver;
		$this->deal_mapper       = $deal_mapper;
		$this->didar_adapter     = $didar_adapter;
		$this->incident_logger   = $incident_logger;
	}

	/**
	 * Validates an untrusted public submission, consumes single-use CAPTCHA, acquires commit lease, and executes Person->Deal sequence.
	 *
	 * @param array<string, mixed> $input   Public submission map (supports flat or nested `customer` plus snake_case/camelCase keys).
	 * @param FormContext          $context Verified opaque caller form context.
	 * @return BookingApplicationResult
	 */
	public function submit_booking( array $input, FormContext $context ): BookingApplicationResult {
		if ( ! $this->readiness->is_booking_enabled() ) {
			return BookingApplicationResult::booking_unavailable();
		}

		$normalized_input = self::flatten_submission_input( $input );

		$slot_uuid    = self::extract_uuid_string( $normalized_input, 'slot_id', 'slotId' );
		$doctor_uuid  = self::extract_uuid_string( $normalized_input, 'doctor_id', 'doctorId' );
		$service_uuid = self::extract_uuid_string( $normalized_input, 'service_id', 'serviceId' );

		if ( null === $slot_uuid || null === $doctor_uuid || null === $service_uuid ) {
			return BookingApplicationResult::validation_error(
				null,
				[
					'selection' => 'Valid service, doctor, and slot identifiers are required.',
				]
			);
		}

		$raw_hold_token = self::pick_field( $normalized_input, 'hold_token', 'holdToken' );
		if ( null === $raw_hold_token ) {
			$raw_hold_token = self::pick_field( $normalized_input, 'hold_id', 'holdId' );
		}

		$hold_token = is_string( $raw_hold_token ) ? trim( $raw_hold_token ) : '';
		if ( '' === $hold_token ) {
			return BookingApplicationResult::hold_expired();
		}

		$expected_revision = self::extract_optional_revision( $normalized_input );

		$service = $this->services->find_by_id( Uuid::to_binary( $service_uuid ) );
		$doctor  = $this->doctors->find_by_id( Uuid::to_binary( $doctor_uuid ) );

		if ( null === $service || ! $service->is_active() || null === $doctor || ! $doctor->is_active() ) {
			return BookingApplicationResult::slot_unavailable();
		}

		try {
			$validated_details = $this->details_validator->validate_submission( $normalized_input, $service, $context );
		} catch ( PublicBookingValidationException $exception ) {
			return $this->map_validation_exception( $exception );
		}

		return $this->execute_committed_booking(
			$slot_uuid,
			$doctor_uuid,
			$service_uuid,
			$hold_token,
			$validated_details,
			$service,
			$doctor,
			$context,
			$expected_revision
		);
	}

	/**
	 * Executes booking commit lease acquisition, Person resolution, single Deal creation, and final local outcome for pre-validated details.
	 *
	 * @param string                      $slot_uuid                    Canonical slot UUID.
	 * @param string                      $doctor_uuid                  Canonical doctor UUID.
	 * @param string                      $service_uuid                 Canonical service UUID.
	 * @param string                      $hold_token                   Raw opaque hold token.
	 * @param PublicBookingDetailsRequest $validated_details            Validated booking details DTO.
	 * @param FormContext                 $context                      Verified opaque caller form context.
	 * @param int|null                    $expected_scheduling_revision Optional scheduling revision guard.
	 * @return BookingApplicationResult
	 */
	public function commit_validated_booking(
		string $slot_uuid,
		string $doctor_uuid,
		string $service_uuid,
		string $hold_token,
		PublicBookingDetailsRequest $validated_details,
		FormContext $context,
		?int $expected_scheduling_revision = null
	): BookingApplicationResult {
		if ( ! $this->readiness->is_booking_enabled() ) {
			return BookingApplicationResult::booking_unavailable();
		}

		try {
			$norm_slot    = Uuid::normalize( $slot_uuid );
			$norm_doctor  = Uuid::normalize( $doctor_uuid );
			$norm_service = Uuid::normalize( $service_uuid );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );

			return BookingApplicationResult::validation_error();
		}

		if ( '' === trim( $hold_token ) ) {
			return BookingApplicationResult::hold_expired();
		}

		$service = $this->services->find_by_id( Uuid::to_binary( $norm_service ) );
		$doctor  = $this->doctors->find_by_id( Uuid::to_binary( $norm_doctor ) );

		if ( null === $service || ! $service->is_active() || null === $doctor || ! $doctor->is_active() ) {
			return BookingApplicationResult::slot_unavailable();
		}

		if ( ! $service->is_customer_eligible( $validated_details->age(), $validated_details->gender() ) ) {
			return BookingApplicationResult::validation_error(
				null,
				[
					'eligibility' => 'Customer details do not meet service eligibility requirements.',
				]
			);
		}

		return $this->execute_committed_booking(
			$norm_slot,
			$norm_doctor,
			$norm_service,
			trim( $hold_token ),
			$validated_details,
			$service,
			$doctor,
			$context,
			$expected_scheduling_revision
		);
	}

	/**
	 * Acquires atomic commit lease before any Didar HTTP call, runs Person->Deal once, and finalizes/releases safely.
	 *
	 * @param string                      $slot_uuid                    Canonical slot UUID.
	 * @param string                      $doctor_uuid                  Canonical doctor UUID.
	 * @param string                      $service_uuid                 Canonical service UUID.
	 * @param string                      $hold_token                   Raw hold token.
	 * @param PublicBookingDetailsRequest $validated_details            Validated booking details.
	 * @param ServiceRecord               $service                      Active service record.
	 * @param DoctorRecord                $doctor                       Active doctor record.
	 * @param FormContext                 $context                      Verified caller context.
	 * @param int|null                    $expected_scheduling_revision Optional scheduling revision guard.
	 * @return BookingApplicationResult
	 */
	private function execute_committed_booking(
		string $slot_uuid,
		string $doctor_uuid,
		string $service_uuid,
		string $hold_token,
		PublicBookingDetailsRequest $validated_details,
		ServiceRecord $service,
		DoctorRecord $doctor,
		FormContext $context,
		?int $expected_scheduling_revision
	): BookingApplicationResult {
		// Step 1: Atomically convert exact active hold -> 120s booking_in_progress lease BEFORE any Didar HTTP.
		try {
			$lease = $this->commit_service->start_commit_lease(
				$slot_uuid,
				$doctor_uuid,
				$service_uuid,
				$context,
				$hold_token,
				$expected_scheduling_revision
			);
		} catch ( BookingCommitException $exception ) {
			return $this->map_commit_exception( $exception );
		}

		// Step 2: Execute Didar Person resolution -> Deal payload mapping -> single Deal creation.
		$deal_confirmed = false;

		try {
			// Verify local fixed-field maps and settings remain ready before contacting Didar.
			$this->readiness->resolve_ready_fixed_maps_for_server();

			$person_result = $this->person_resolver->resolve(
				$validated_details->first_name(),
				$validated_details->last_name(),
				$validated_details->mobile_e164()
			);

			if ( ! $person_result->is_resolved() ) {
				$this->release_lease_safely( $lease );
				$this->log_person_failure_incident(
					'didar_' . $person_result->reason(),
					$validated_details->mobile_e164(),
					$lease
				);

				return BookingApplicationResult::didar_unavailable();
			}

			$deal_request = $this->deal_mapper->map_to_create_deal_request(
				$person_result->require_person_id(),
				$lease,
				$service,
				$doctor,
				$validated_details->to_deal_booking_input()
			);

			$deal_result = $this->didar_adapter->create_deal( $deal_request );
			if ( ! $deal_result->is_created() ) {
				$this->release_lease_safely( $lease );
				$this->log_deal_failure_incident(
					'didar_' . $deal_result->reason(),
					$validated_details->mobile_e164(),
					$lease
				);

				return BookingApplicationResult::didar_unavailable();
			}

			$deal_confirmed = true;
		} catch ( Throwable $exception ) {
			if ( ! $deal_confirmed ) {
				$this->release_lease_safely( $lease );
				$this->log_unexpected_didar_exception( $exception, $validated_details->mobile_e164(), $lease );

				return BookingApplicationResult::didar_unavailable();
			}
		}

		// Step 3: Deal was confirmed with a non-empty Deal ID. Finalize booked state or retain booking_in_progress for recovery.
		try {
			$commit_outcome = $this->commit_service->finalize_booked_safe( $lease );

			return BookingApplicationResult::booked(
				$lease->slot_id(),
				$commit_outcome->is_local_persisted(),
				$commit_outcome->requires_recovery()
			);
		} catch ( BookingCommitException $exception ) {
			// Even if the 120s commit lease expired into needs_review_locked while Deal succeeded, visitor still sees booked (FR-022 / AC-009).
			$this->log_unexpected_didar_exception( $exception, $validated_details->mobile_e164(), $lease );

			return BookingApplicationResult::booked( $lease->slot_id(), false, true );
		}
	}

	/**
	 * Releases ONLY the matching unexpired commit lease back to available without unlocking needs_review_locked.
	 *
	 * @param BookingCommitLease $lease Active commit lease.
	 * @return void
	 */
	private function release_lease_safely( BookingCommitLease $lease ): void {
		try {
			$this->commit_service->release_commit_on_failure( $lease );
		} catch ( BookingCommitException $exception ) {
			// If lease already expired / transitioned to needs_review_locked, keep it locked safely.
			unset( $exception );
		}
	}

	/**
	 * Maps PublicBookingValidationException into safe application outcome.
	 *
	 * @param PublicBookingValidationException $exception Validation exception.
	 * @return BookingApplicationResult
	 */
	private function map_validation_exception( PublicBookingValidationException $exception ): BookingApplicationResult {
		if ( PublicBookingValidationException::CODE_CAPTCHA_INVALID === $exception->error_code() ) {
			return BookingApplicationResult::captcha_invalid( $exception->getMessage() );
		}

		if ( PublicBookingValidationException::CODE_SERVICE_UNAVAILABLE === $exception->error_code() ) {
			return BookingApplicationResult::slot_unavailable( $exception->getMessage() );
		}

		return BookingApplicationResult::validation_error( $exception->getMessage(), $exception->field_errors() );
	}

	/**
	 * Maps BookingCommitException prior to Didar work into safe application outcome.
	 *
	 * @param BookingCommitException $exception Commit lease acquisition exception.
	 * @return BookingApplicationResult
	 */
	private function map_commit_exception( BookingCommitException $exception ): BookingApplicationResult {
		$code = $exception->error_code();

		if ( BookingCommitException::CODE_HOLD_EXPIRED === $code ) {
			return BookingApplicationResult::hold_expired( $exception->getMessage() );
		}

		if ( BookingCommitException::CODE_SLOT_UNAVAILABLE === $code || BookingCommitException::CODE_COMMIT_MISMATCH === $code ) {
			return BookingApplicationResult::slot_unavailable( $exception->getMessage() );
		}

		if (
			BookingCommitException::CODE_BOOKING_UNAVAILABLE === $code
			|| BookingCommitException::CODE_MAINTENANCE === $code
			|| BookingCommitException::CODE_UNINITIALIZED === $code
		) {
			return BookingApplicationResult::booking_unavailable( $exception->getMessage() );
		}

		if ( BookingCommitException::CODE_VALIDATION_ERROR === $code ) {
			return BookingApplicationResult::validation_error( $exception->getMessage() );
		}

		return BookingApplicationResult::internal_error();
	}

	/**
	 * Logs redacted Person-failure incident with permitted 30-day encrypted normalized mobile only.
	 *
	 * @param string             $error_code        Safe normalized error code.
	 * @param string             $normalized_mobile Normalized E.164 mobile.
	 * @param BookingCommitLease $lease             Active lease metadata (slot/doctor/service UUIDs).
	 * @return void
	 */
	private function log_person_failure_incident(
		string $error_code,
		string $normalized_mobile,
		BookingCommitLease $lease
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log_person_failure(
				$error_code,
				'Booking stopped during Didar Person resolution; matching commit lease released.',
				$normalized_mobile,
				[
					'slot_id'    => $lease->slot_id(),
					'doctor_id'  => $lease->doctor_id(),
					'service_id' => $lease->service_id(),
				],
				$lease->site_timezone()
			);
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Logs redacted Deal-failure incident with permitted 30-day encrypted normalized mobile only.
	 *
	 * @param string             $error_code        Safe normalized error code.
	 * @param string             $normalized_mobile Normalized E.164 mobile.
	 * @param BookingCommitLease $lease             Active lease metadata.
	 * @return void
	 */
	private function log_deal_failure_incident(
		string $error_code,
		string $normalized_mobile,
		BookingCommitLease $lease
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log_deal_failure(
				$error_code,
				'Booking stopped during Didar Deal creation; matching commit lease released.',
				$normalized_mobile,
				[
					'slot_id'    => $lease->slot_id(),
					'doctor_id'  => $lease->doctor_id(),
					'service_id' => $lease->service_id(),
				],
				$lease->site_timezone()
			);
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Logs unexpected internal exception during booking commit without raw message or customer payload.
	 *
	 * @param Throwable          $exception         Captured exception.
	 * @param string             $normalized_mobile Normalized E.164 mobile.
	 * @param BookingCommitLease $lease             Commit lease metadata.
	 * @return void
	 */
	private function log_unexpected_didar_exception(
		Throwable $exception,
		string $normalized_mobile,
		BookingCommitLease $lease
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log_exception(
				'didar_deal_failure',
				'didar_unavailable',
				$exception,
				[
					'slot_id'    => $lease->slot_id(),
					'doctor_id'  => $lease->doctor_id(),
					'service_id' => $lease->service_id(),
				],
				'error',
				$normalized_mobile,
				$lease->site_timezone()
			);
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Flattens nested `customer` object fields from REST-shaped submissions without overwriting top-level controls.
	 *
	 * @param array<string, mixed> $input Raw submission payload.
	 * @return array<string, mixed>
	 */
	private static function flatten_submission_input( array $input ): array {
		if ( ! isset( $input['customer'] ) || ! is_array( $input['customer'] ) ) {
			return $input;
		}

		$flattened = $input;
		foreach ( $input['customer'] as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $flattened ) ) {
				$flattened[ $key ] = $value;
			}
		}

		return $flattened;
	}

	/**
	 * Extracts and normalizes a canonical UUID parameter or returns null.
	 *
	 * @param array<string, mixed> $input     Input payload.
	 * @param string               $snake_key Primary snake_case key.
	 * @param string               $camel_key CamelCase alias.
	 * @return string|null
	 */
	private static function extract_uuid_string( array $input, string $snake_key, string $camel_key ): ?string {
		$raw = self::pick_field( $input, $snake_key, $camel_key );
		if ( ! is_string( $raw ) ) {
			return null;
		}

		try {
			return Uuid::normalize( trim( $raw ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );

			return null;
		}
	}

	/**
	 * Extracts optional integer scheduling revision guard if present.
	 *
	 * @param array<string, mixed> $input Input payload.
	 * @return int|null
	 */
	private static function extract_optional_revision( array $input ): ?int {
		foreach ( [ 'expected_scheduling_revision', 'scheduling_revision', 'schedulingRevision' ] as $key ) {
			if ( array_key_exists( $key, $input ) && null !== $input[ $key ] ) {
				if ( is_int( $input[ $key ] ) ) {
					return $input[ $key ];
				}

				if ( is_string( $input[ $key ] ) && ctype_digit( trim( $input[ $key ] ) ) ) {
					return (int) trim( $input[ $key ] );
				}
			}
		}

		return null;
	}

	/**
	 * Selects snake_case key or camelCase alias if absent.
	 *
	 * @param array<string, mixed> $input     Input payload.
	 * @param string               $snake_key Primary snake_case key.
	 * @param string               $camel_key CamelCase alias.
	 * @return mixed
	 */
	private static function pick_field( array $input, string $snake_key, string $camel_key ) {
		if ( array_key_exists( $snake_key, $input ) ) {
			return $input[ $snake_key ];
		}

		if ( array_key_exists( $camel_key, $input ) ) {
			return $input[ $camel_key ];
		}

		return null;
	}
}
