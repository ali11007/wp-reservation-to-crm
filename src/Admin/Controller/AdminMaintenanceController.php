<?php
/**
 * Capability-guarded administrator REST controller for safe manual maintenance triggers, diagnostics, and failure alerts (IMP-039).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Support\Maintenance\MaintenanceOperationsService;

/**
 * Exposes manage_options maintenance diagnostics and bounded manual cleanup/recovery triggers with zero PII/CRM leakage.
 */
final class AdminMaintenanceController extends AbstractAdminController {

	/**
	 * Operational maintenance coordinator service.
	 *
	 * @var MaintenanceOperationsService
	 */
	private MaintenanceOperationsService $operations;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware    $security   HTTP request security middleware.
	 * @param MaintenanceOperationsService $operations Operational maintenance service.
	 */
	public function __construct( RequestSecurityMiddleware $security, MaintenanceOperationsService $operations ) {
		parent::__construct( $security );
		$this->operations = $operations;
	}

	/**
	 * Returns handler for reading safe maintenance job schedules, last-run metrics, and redacted failure alerts.
	 *
	 * @return callable
	 */
	public function get_diagnostics_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$alert_limit = $input->optional_nullable_int( 'alert_limit' ) ?? 20;
				$diagnostics = $this->operations->get_diagnostics( max( 1, min( 100, $alert_limit ) ) );

				return AdminRestResponse::ok(
					$diagnostics,
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for triggering bounded manual maintenance execution reporting safe counts/status.
	 *
	 * @return callable
	 */
	public function trigger_manual_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [ 'job_hook', 'batch_limit' ] );

				$raw_hook    = $input->optional_string( 'job_hook' );
				$trimmed     = null !== $raw_hook ? trim( $raw_hook ) : '';
				$job_hook    = '' !== $trimmed ? $trimmed : null;
				$batch_limit = $input->optional_nullable_int( 'batch_limit' );

				$runs = $this->operations->trigger_manual( $job_hook, $batch_limit );

				return AdminRestResponse::ok(
					[
						'runs' => $runs,
					],
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}
}
