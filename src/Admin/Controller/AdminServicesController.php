<?php
/**
 * Administrator HTTP boundary controller for clinic service CRUD, mapped extra diagnostics, and impact confirmation (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\ImpactConfirmationRequest;
use MahanClinic\Booking\Admin\Dto\ServiceWriteRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactException;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options endpoints for managing services, published extras, and impact confirmation.
 */
final class AdminServicesController extends AbstractAdminController {

	/**
	 * Service domain service.
	 *
	 * @var ServiceDomainService
	 */
	private ServiceDomainService $services;

	/**
	 * Confirmation-gated catalog impact service.
	 *
	 * @var CatalogImpactService
	 */
	private CatalogImpactService $impact;

	/**
	 * Didar field-map review service for mapped extra compatibility visibility.
	 *
	 * @var DidarFieldMapService
	 */
	private DidarFieldMapService $field_maps;

	/**
	 * Optional extra-field mapping checker used during response serialization.
	 *
	 * @var ExtraFieldMappingCheckerInterface|null
	 */
	private ?ExtraFieldMappingCheckerInterface $mapping_checker;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware              $security        HTTP request security middleware.
	 * @param ServiceDomainService                   $services        Service domain service.
	 * @param CatalogImpactService                   $impact          Catalog impact service.
	 * @param DidarFieldMapService                   $field_maps      Didar field-map service.
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker Optional mapping checker.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		ServiceDomainService $services,
		CatalogImpactService $impact,
		DidarFieldMapService $field_maps,
		?ExtraFieldMappingCheckerInterface $mapping_checker = null
	) {
		parent::__construct( $security );
		$this->services        = $services;
		$this->impact          = $impact;
		$this->field_maps      = $field_maps;
		$this->mapping_checker = $mapping_checker;
	}

	/**
	 * Returns handler for listing all services without mapping secrets.
	 *
	 * @return callable
	 */
	public function list_services_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'services' => AdminCatalogSerializer::services(
							$this->services->list_for_admin(),
							$this->mapping_checker
						),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for listing compatible non-fixed extra keys eligible for public service publication.
	 *
	 * @return callable
	 */
	public function list_mapped_extras_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'mapped_extras' => AdminCatalogSerializer::mapped_extra_candidates(
							$this->field_maps->review_for_admin()
						),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for fetching one service record.
	 *
	 * @return callable
	 */
	public function get_service_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$service    = $this->services->get_for_admin( $service_id );
				if ( null === $service ) {
					throw CatalogImpactException::not_found( 'Service record not found.' );
				}

				return AdminRestResponse::ok(
					[
						'service' => AdminCatalogSerializer::service( $service, $this->mapping_checker ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for creating a new service with strict eligibility & extra-mapping gate validation.
	 *
	 * @return callable
	 */
	public function create_service_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto     = ServiceWriteRequest::from_input( $input, false );
				$service = $this->services->create(
					$dto->names(),
					$dto->is_active(),
					$dto->gender_rule(),
					$dto->min_age(),
					$dto->max_age(),
					$dto->extras(),
					$dto->thumbnail_id()
				);

				return AdminRestResponse::created(
					[
						'service' => AdminCatalogSerializer::service( $service, $this->mapping_checker ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for updating an existing service.
	 *
	 * @return callable
	 */
	public function update_service_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$dto        = ServiceWriteRequest::from_input( $input, true );
				$service    = $this->services->update(
					$service_id,
					$dto->names(),
					$dto->is_active(),
					$dto->gender_rule(),
					$dto->min_age(),
					$dto->max_age(),
					$dto->extras(),
					$dto->thumbnail_id(),
					$dto->has_thumbnail_id()
				);

				return AdminRestResponse::ok(
					[
						'service' => AdminCatalogSerializer::service( $service, $this->mapping_checker ),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing service deactivation impact.
	 *
	 * @return callable
	 */
	public function preview_deactivate_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$service_id = $input->require_uuid( 'service_id' );
				$warning    = $this->impact->preview_service_deactivation( $service_id );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated service deactivation.
	 *
	 * @return callable
	 */
	public function deactivate_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$dto        = ImpactConfirmationRequest::from_input( $input );
				$result     = $this->impact->deactivate_service( $service_id, $dto->confirm_impact() );

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing service deletion impact.
	 *
	 * @return callable
	 */
	public function preview_delete_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$service_id = $input->require_uuid( 'service_id' );
				$warning    = $this->impact->preview_service_deletion( $service_id );

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated service deletion.
	 *
	 * @return callable
	 */
	public function delete_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$service_id = $input->require_uuid( 'service_id' );
				$dto        = ImpactConfirmationRequest::from_input( $input );
				$result     = $this->impact->delete_service( $service_id, $dto->confirm_impact() );

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					]
				);
			}
		);
	}
}
