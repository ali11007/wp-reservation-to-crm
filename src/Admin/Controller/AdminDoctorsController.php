<?php
/**
 * Administrator HTTP boundary controller for doctor CRUD, deactivation/deletion previews, and active tombstones (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\DoctorWriteRequest;
use MahanClinic\Booking\Admin\Dto\ImpactConfirmationRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactException;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options endpoints for managing clinic doctors and previewing/confirming catalog impact.
 */
final class AdminDoctorsController extends AbstractAdminController {

	/**
	 * Doctor domain service.
	 *
	 * @var DoctorService
	 */
	private DoctorService $doctors;

	/**
	 * Confirmation-gated catalog impact service.
	 *
	 * @var CatalogImpactService
	 */
	private CatalogImpactService $impact;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security HTTP request security middleware.
	 * @param DoctorService             $doctors  Doctor domain service.
	 * @param CatalogImpactService      $impact   Catalog impact service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		DoctorService $doctors,
		CatalogImpactService $impact
	) {
		parent::__construct( $security );
		$this->doctors = $doctors;
		$this->impact  = $impact;
	}

	/**
	 * Returns handler for listing all doctors for admin management.
	 *
	 * @return callable
	 */
	public function list_doctors_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'doctors' => AdminCatalogSerializer::doctors( $this->doctors->list_for_admin() ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for fetching a single doctor record.
	 *
	 * @return callable
	 */
	public function get_doctor_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$doctor    = $this->doctors->get_for_admin( $doctor_id );
				if ( null === $doctor ) {
					throw CatalogImpactException::not_found( 'Doctor record not found.' );
				}

				return AdminRestResponse::ok(
					[
						'doctor' => AdminCatalogSerializer::doctor( $doctor ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for creating a new doctor.
	 *
	 * @return callable
	 */
	public function create_doctor_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto    = DoctorWriteRequest::from_input( $input, false );
				$doctor = $this->doctors->create( $dto->names(), $dto->is_active(), $dto->thumbnail_id() );

				return AdminRestResponse::created(
					[
						'doctor' => AdminCatalogSerializer::doctor( $doctor ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for updating doctor names or active state.
	 *
	 * @return callable
	 */
	public function update_doctor_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$dto       = DoctorWriteRequest::from_input( $input, true );
				$doctor    = $this->doctors->update( $doctor_id, $dto->names(), $dto->is_active(), $dto->thumbnail_id(), $dto->has_thumbnail_id() );

				return AdminRestResponse::ok(
					[
						'doctor' => AdminCatalogSerializer::doctor( $doctor ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing doctor deactivation impact.
	 *
	 * @return callable
	 */
	public function preview_deactivate_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$warning   = $this->impact->preview_doctor_deactivation( $doctor_id );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated doctor deactivation.
	 *
	 * @return callable
	 */
	public function deactivate_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$dto       = ImpactConfirmationRequest::from_input( $input );
				$result    = $this->impact->deactivate_doctor( $doctor_id, $dto->confirm_impact() );

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing doctor deletion impact (including commit-lease checks and tombstones).
	 *
	 * @return callable
	 */
	public function preview_delete_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$warning   = $this->impact->preview_doctor_deletion( $doctor_id );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated doctor deletion.
	 *
	 * @return callable
	 */
	public function delete_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$dto       = ImpactConfirmationRequest::from_input( $input );
				$result    = $this->impact->delete_doctor( $doctor_id, $dto->confirm_impact() );

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for listing non-sensitive active terminal tombstones.
	 *
	 * @return callable
	 */
	public function list_tombstones_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'tombstones' => AdminCatalogSerializer::tombstones(
							$this->impact->list_active_tombstones_for_admin()
						),
					]
				);
			}
		);
	}
}
