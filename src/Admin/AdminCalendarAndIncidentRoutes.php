<?php
/**
 * Explicit capability-guarded route registrar for IMP-048 administrator calendar, draft, and needs-review incident endpoints.
 *
 * @package MahanClinic\Booking\Admin
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin;

use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminMaintenanceController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SecurityPolicy;

/**
 * Registers all manage_options REST routes for doctor calendars, private tab drafts, and needs_review_locked incidents.
 */
final class AdminCalendarAndIncidentRoutes {

	/**
	 * Regex matching canonical 36-character UUID path segments.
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
	 * Calendar load/save controller.
	 *
	 * @var AdminCalendarController
	 */
	private AdminCalendarController $calendars;

	/**
	 * Private tab draft lifecycle controller.
	 *
	 * @var AdminCalendarDraftsController
	 */
	private AdminCalendarDraftsController $drafts;

	/**
	 * Needs-review incident finalization/diagnostics controller.
	 *
	 * @var AdminNeedsReviewController
	 */
	private AdminNeedsReviewController $incidents;

	/**
	 * Optional scheduled/manual maintenance operations controller (IMP-039).
	 *
	 * @var AdminMaintenanceController|null
	 */
	private ?AdminMaintenanceController $maintenance;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware       $security    HTTP security middleware.
	 * @param AdminCalendarController         $calendars   Calendar load/save controller.
	 * @param AdminCalendarDraftsController   $drafts      Draft lifecycle controller.
	 * @param AdminNeedsReviewController      $incidents   Needs-review incident controller.
	 * @param AdminMaintenanceController|null $maintenance Optional maintenance controller (IMP-039).
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		AdminCalendarController $calendars,
		AdminCalendarDraftsController $drafts,
		AdminNeedsReviewController $incidents,
		?AdminMaintenanceController $maintenance = null
	) {
		$this->security    = $security;
		$this->calendars   = $calendars;
		$this->drafts      = $drafts;
		$this->incidents   = $incidents;
		$this->maintenance = $maintenance;
	}

	/**
	 * Registers all IMP-048 administrator routes onto the plugin RouteRegistry.
	 *
	 * @param RouteRegistry $routes Route registry under mahan-clinic/v1.
	 * @return void
	 */
	public function register_routes( RouteRegistry $routes ): void {
		$read_permission     = $this->security->create_rest_permission_callback( SecurityPolicy::admin_read() );
		$mutation_permission = $this->security->create_rest_permission_callback( SecurityPolicy::admin_mutation() );

		$doctor_id_path = '(?P<doctor_id>' . self::UUID_PATTERN . ')';
		$draft_id_path  = '(?P<draft_id>' . self::UUID_PATTERN . ')';
		$slot_id_path   = '(?P<slot_id>' . self::UUID_PATTERN . ')';

		// Revisioned doctor calendar load & complete-grid save.
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/calendar', 'GET', $this->calendars->load_calendar_handler(), $read_permission );
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/calendar', 'PUT', $this->calendars->save_calendar_handler(), $mutation_permission );

		// Owner+tab private draft lifecycle and If-Match CAS updates.
		$routes->add_admin_route( '/admin/doctors/' . $doctor_id_path . '/drafts/start', 'POST', $this->drafts->start_or_resume_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/drafts/' . $draft_id_path, 'GET', $this->drafts->load_draft_handler(), $read_permission );
		$routes->add_admin_route( '/admin/drafts/' . $draft_id_path, 'PUT', $this->drafts->update_draft_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/drafts/' . $draft_id_path . '/rebase', 'POST', $this->drafts->rebase_draft_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/drafts/' . $draft_id_path, 'DELETE', $this->drafts->discard_draft_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/drafts/' . $draft_id_path . '/save', 'POST', $this->drafts->save_draft_handler(), $mutation_permission );
		$routes->add_admin_route( '/admin/drafts/cleanup', 'POST', $this->drafts->cleanup_expired_drafts_handler(), $mutation_permission );

		// Redacted needs_review_locked diagnostics and one-way booked|unavailable finalization.
		$routes->add_admin_route( '/admin/incidents/needs-review', 'GET', $this->incidents->list_slots_handler(), $read_permission );
		$routes->add_admin_route( '/admin/incidents/needs-review/diagnostics', 'GET', $this->incidents->get_diagnostics_handler(), $read_permission );
		$routes->add_admin_route( '/admin/incidents/needs-review/' . $slot_id_path . '/finalize', 'POST', $this->incidents->finalize_slot_handler(), $mutation_permission );

		if ( null !== $this->maintenance ) {
			$routes->add_admin_route( '/admin/maintenance/diagnostics', 'GET', $this->maintenance->get_diagnostics_handler(), $read_permission );
			$routes->add_admin_route( '/admin/maintenance/run', 'POST', $this->maintenance->trigger_manual_handler(), $mutation_permission );
		}
	}
}
