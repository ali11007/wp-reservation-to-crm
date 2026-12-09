<?php
/**
 * Administrator HTTP boundary controller for managing service-doctor assignments and confirmation-gated removals (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\ImpactConfirmationRequest;
use MahanClinic\Booking\Admin\Dto\ServiceDoctorsSyncRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options endpoints for assigning, unassigning, syncing, and listing service-doctor links.
 */
final class AdminAssignmentsController extends AbstractAdminController {

	/**
	 * Service-doctor assignment domain service.
	 *
	 * @var ServiceDoctorAssignmentService
	 */
	private ServiceDoctorAssignmentService $assignments;

	/**
	 * Confirmation-gated catalog impact service.
	 *
	 * @var CatalogImpactService
	 */
	private CatalogImpactService $impact;

	/**
	 * Optional extra-field mapping checker for service serialization.
	 *
	 * @var ExtraFieldMappingCheckerInterface|null
	 */
	private ?ExtraFieldMappingCheckerInterface $mapping_checker;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware              $security        HTTP request security middleware.
	 * @param ServiceDoctorAssignmentService         $assignments     Assignment domain service.
	 * @param CatalogImpactService                   $impact          Catalog impact service.
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker Optional mapping checker.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		ServiceDoctorAssignmentService $assignments,
		CatalogImpactService $impact,
		?ExtraFieldMappingCheckerInterface $mapping_checker = null
	) {
		parent::__construct( $security );
		$this->assignments     = $assignments;
		$this->impact          = $impact;
		$this->mapping_checker = $mapping_checker;
	}

	/**
	 * Returns handler for listing doctors assigned to a service.
	 *
	 * @return callable
	 */
	public function list_service_doctors_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );

				return AdminRestResponse::ok(
					[
						'service_id' => $service_id,
						'doctors'    => AdminCatalogSerializer::doctors(
							$this->assignments->list_assigned_doctors_for_admin( $service_id )
						),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for listing services assigned to a doctor.
	 *
	 * @return callable
	 */
	public function list_doctor_services_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );

				return AdminRestResponse::ok(
					[
						'doctor_id' => $doctor_id,
						'services'  => AdminCatalogSerializer::services(
							$this->assignments->list_assigned_services_for_admin( $doctor_id ),
							$this->mapping_checker
						),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for assigning a doctor to a service.
	 *
	 * @return callable
	 */
	public function assign_doctor_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [ 'doctor_id' ] );
				$service_id = $input->require_uuid( 'service_id' );
				$doctor_id  = $input->require_uuid( 'doctor_id' );

				$this->assignments->assign( $service_id, $doctor_id );

				return AdminRestResponse::ok(
					[
						'service_id' => $service_id,
						'doctor_id'  => $doctor_id,
						'assigned'   => true,
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing assignment removal impact.
	 *
	 * @return callable
	 */
	public function preview_unassign_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$service_id = $input->require_uuid( 'service_id' );
				$doctor_id  = $input->require_uuid( 'doctor_id' );
				$warning    = $this->impact->preview_assignment_removal( $service_id, $doctor_id );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated assignment removal.
	 *
	 * @return callable
	 */
	public function unassign_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$doctor_id  = $input->require_uuid( 'doctor_id' );
				$dto        = ImpactConfirmationRequest::from_input( $input );
				$result     = $this->impact->remove_assignment( $service_id, $doctor_id, $dto->confirm_impact() );

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing full service-doctor list sync impact.
	 *
	 * @return callable
	 */
	public function preview_sync_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$dto        = ServiceDoctorsSyncRequest::from_input( $input, true );
				$warning    = $this->impact->preview_service_assignments_sync( $service_id, $dto->doctor_ids() );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated service-doctor list sync.
	 *
	 * @return callable
	 */
	public function sync_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$dto        = ServiceDoctorsSyncRequest::from_input( $input, false );
				$result     = $this->impact->sync_service_doctors(
					$service_id,
					$dto->doctor_ids(),
					$dto->confirm_impact()
				);

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}
}
