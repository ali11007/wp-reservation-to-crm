<?php
/**
 * Explicit capability-guarded route registrar for IMP-047 administrator catalog and settings endpoints.
 *
 * @package MahanClinic\Booking\Admin
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin;

use MahanClinic\Booking\Admin\Controller\AdminAssignmentsController;
use MahanClinic\Booking\Admin\Controller\AdminDidarController;
use MahanClinic\Booking\Admin\Controller\AdminDoctorsController;
use MahanClinic\Booking\Admin\Controller\AdminSchedulingController;
use MahanClinic\Booking\Admin\Controller\AdminServicesController;
use MahanClinic\Booking\Admin\Controller\AdminTermsController;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SecurityPolicy;

/**
 * Registers all manage_options REST routes for doctors, services, assignments, terms, Didar, and scheduling.
 */
final class AdminCatalogSettingsRoutes {

	/**
	 * Regex fragment matching UUID path segments cleanly for strict routing and DTO validation.
	 *
	 * @var string
	 */
	private const UUID_PATTERN = '[0-9a-fA-F-]{36}';

	/**
	 * Request security middleware.
	 *
	 * @var RequestSecurityMiddleware
	 */
	private RequestSecurityMiddleware $security;

	/**
	 * Doctors controller.
	 *
	 * @var AdminDoctorsController
	 */
	private AdminDoctorsController $doctors;

	/**
	 * Services controller.
	 *
	 * @var AdminServicesController
	 */
	private AdminServicesController $services;

	/**
	 * Assignments controller.
	 *
	 * @var AdminAssignmentsController
	 */
	private AdminAssignmentsController $assignments;

	/**
	 * Terms controller.
	 *
	 * @var AdminTermsController
	 */
	private AdminTermsController $terms;

	/**
	 * Didar settings & readiness controller.
	 *
	 * @var AdminDidarController
	 */
	private AdminDidarController $didar;

	/**
	 * Scheduling & timezone migration controller.
	 *
	 * @var AdminSchedulingController
	 */
	private AdminSchedulingController $scheduling;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware  $security    HTTP security middleware.
	 * @param AdminDoctorsController     $doctors     Doctors controller.
	 * @param AdminServicesController    $services    Services controller.
	 * @param AdminAssignmentsController $assignments Assignments controller.
	 * @param AdminTermsController       $terms       Booking terms controller.
	 * @param AdminDidarController       $didar       Didar settings/readiness controller.
	 * @param AdminSchedulingController  $scheduling  Scheduling/timezone controller.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		AdminDoctorsController $doctors,
		AdminServicesController $services,
		AdminAssignmentsController $assignments,
		AdminTermsController $terms,
		AdminDidarController $didar,
		AdminSchedulingController $scheduling
	) {
		$this->security    = $security;
		$this->doctors     = $doctors;
		$this->services    = $services;
		$this->assignments = $assignments;
		$this->terms       = $terms;
		$this->didar       = $didar;
		$this->scheduling  = $scheduling;
	}

	/**
	 * Registers all IMP-047 administrator endpoints onto the plugin RouteRegistry.
	 *
	 * @param RouteRegistry $routes Route registry under mahan-clinic/v1.
	 * @return void
	 */
	public function register_routes( RouteRegistry $routes ): void {
		$read_permission     = $this->security->create_rest_permission_callback( SecurityPolicy::admin_read() );
		$mutation_permission = $this->security->create_rest_permission_callback( SecurityPolicy::admin_mutation() );

		$doctor_id_path  = '(?P<doctor_id>' . self::UUID_PATTERN . ')';
		$service_id_path = '(?P<service_id>' . self::UUID_PATTERN . ')';

		// Doctors & tombstones.
		$routes->add_admin_route( '/admin/doctors', 'GET', $this->doctors->list_doctors_handler(), $read_permission );
		$routes->add_admin_route( '/admin/doctors', 'POST', $this->doctors->create_doctor_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path, 'GET', $this->doctors->get_doctor_handler(), $read_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path, [ 'PUT', 'PATCH' ], $this->doctors->update_doctor_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/deactivate/preview', 'POST', $this->doctors->preview_deactivate_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/deactivate', 'POST', $this->doctors->deactivate_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/delete/preview', 'POST', $this->doctors->preview_delete_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path, 'DELETE', $this->doctors->delete_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/tombstones', 'GET', $this->doctors->list_tombstones_handler(), $read_permission );

		// Services & mapped extras.
		$routes->add_admin_route( '/admin/services', 'GET', $this->services->list_services_handler(), $read_permission );
		$routes->add_admin_route( '/admin/services/mapped-extras', 'GET', $this->services->list_mapped_extras_handler(), $read_permission );
		$routes->add_admin_route( '/admin/services', 'POST', $this->services->create_service_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path, 'GET', $this->services->get_service_handler(), $read_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path, [ 'PUT', 'PATCH' ], $this->services->update_service_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/deactivate/preview', 'POST', $this->services->preview_deactivate_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/deactivate', 'POST', $this->services->deactivate_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/delete/preview', 'POST', $this->services->preview_delete_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path, 'DELETE', $this->services->delete_handler(), $mutation_permission );

		// Service-doctor assignments.
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors', 'GET', $this->assignments->list_service_doctors_handler(), $read_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/services', 'GET', $this->assignments->list_doctor_services_handler(), $read_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors/assign', 'POST', $this->assignments->assign_doctor_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors/' . $doctor_id_path . '/unassign/preview', 'POST', $this->assignments->preview_unassign_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors/' . $doctor_id_path . '/unassign', 'POST', $this->assignments->unassign_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors/sync/preview', 'POST', $this->assignments->preview_sync_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/services/' . $service_id_path . '/doctors', 'PUT', $this->assignments->sync_handler(), $mutation_permission );

		// Localized plain-text booking terms.
		$routes->add_admin_route( '/admin/terms', 'GET', $this->terms->get_terms_handler(), $read_permission );
		$routes->add_admin_route( '/admin/terms', 'PUT', $this->terms->save_terms_handler(), $mutation_permission );

		// Didar settings, readiness evaluation, and field-map compatibility review.
		$routes->add_admin_route( '/admin/didar/settings', 'GET', $this->didar->get_settings_handler(), $read_permission );
		$routes->add_admin_route( '/admin/didar/settings', 'PUT', $this->didar->save_settings_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/didar/readiness', 'GET', $this->didar->get_readiness_handler(), $read_permission );
		$routes->add_admin_route( '/admin/didar/field-maps', 'GET', $this->didar->review_field_maps_handler(), $read_permission );
		$routes->add_admin_route( '/admin/didar/field-maps/sync', 'POST', $this->didar->sync_field_maps_handler(), $mutation_permission );

		// Scheduling settings & UTC-preserving timezone migration gate/preview/confirmation.
		$routes->add_admin_route( '/admin/scheduling', 'GET', $this->scheduling->get_scheduling_handler(), $read_permission );
		$routes->add_admin_route( '/admin/scheduling/grid/preview', 'POST', $this->scheduling->preview_global_grid_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/scheduling/grid', 'PUT', $this->scheduling->save_global_grid_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/scheduling/timezone/gate', 'GET', $this->scheduling->get_timezone_gate_handler(), $read_permission );
		$routes->add_admin_route( '/admin/scheduling/timezone/preview', 'POST', $this->scheduling->preview_timezone_migration_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/scheduling/timezone/migrate', 'POST', $this->scheduling->migrate_timezone_handler(), $mutation_permission );
	}
}
