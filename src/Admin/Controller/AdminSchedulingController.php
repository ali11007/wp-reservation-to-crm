<?php
/**
 * Administrator HTTP boundary controller for global scheduling grid preview/save and confirmed timezone migration (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\ConfirmTimezoneMigrationRequest;
use MahanClinic\Booking\Admin\Dto\GlobalGridPreviewRequest;
use MahanClinic\Booking\Admin\Dto\SaveGlobalSchedulingRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationException;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Enforces manage_options access, prominent warning preview, and confirmation gates on global scheduling & timezone mutations.
 */
final class AdminSchedulingController extends AbstractAdminController {

	/**
	 * Global scheduling settings service.
	 *
	 * @var SchedulingSettingsService
	 */
	private SchedulingSettingsService $scheduling;

	/**
	 * Controlled timezone migration service.
	 *
	 * @var TimezoneMigrationService
	 */
	private TimezoneMigrationService $timezone_migration;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security           HTTP request security middleware.
	 * @param SchedulingSettingsService $scheduling         Scheduling settings service.
	 * @param TimezoneMigrationService  $timezone_migration Timezone migration service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		SchedulingSettingsService $scheduling,
		TimezoneMigrationService $timezone_migration
	) {
		parent::__construct( $security );
		$this->scheduling         = $scheduling;
		$this->timezone_migration = $timezone_migration;
	}

	/**
	 * Returns handler for reading current global scheduling settings and timezone/maintenance gate state.
	 *
	 * @return callable
	 */
	public function get_scheduling_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );
				$settings = $this->scheduling->get_for_admin();
				$gate     = $this->timezone_migration->evaluate_scheduling_gate();

				return AdminRestResponse::ok(
					[
						'configured'       => null !== $settings,
						'settings'         => AdminCatalogSerializer::scheduling_settings( $settings ),
						'gate'             => $gate->to_array(),
						'maintenance_mode' => $gate->is_maintenance_mode(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for previewing non-sensitive future slot/hold impact before global grid save.
	 *
	 * @return callable
	 */
	public function preview_global_grid_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$grid    = GlobalGridPreviewRequest::from_input( $input )->grid();
				$warning = $this->scheduling->preview_global_grid_change(
					$grid->duration_minutes(),
					$grid->day_start_hm(),
					$grid->day_end_hm()
				);

				return AdminRestResponse::ok(
					[
						'warning' => $warning->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for confirmation-gated and CAS-protected global grid save.
	 *
	 * @return callable
	 */
	public function save_global_grid_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto    = SaveGlobalSchedulingRequest::from_input( $input );
				$grid   = $dto->grid();
				$result = $this->scheduling->save_global_grid(
					$grid->duration_minutes(),
					$grid->day_start_hm(),
					$grid->day_end_hm(),
					$dto->confirm_impact(),
					$dto->expected_revision()
				);

				return AdminRestResponse::ok(
					AdminCatalogSerializer::global_scheduling_save_result( $result )
				);
			}
		);
	}

	/**
	 * Returns handler for inspecting the scheduling timezone and maintenance gate.
	 *
	 * @return callable
	 */
	public function get_timezone_gate_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );
				$gate = $this->timezone_migration->evaluate_scheduling_gate();

				return AdminRestResponse::ok(
					[
						'gate' => $gate->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for generating non-sensitive timezone migration preview counts.
	 *
	 * @return callable
	 */
	public function preview_timezone_migration_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [] );
				$preview = $this->timezone_migration->preview_migration();

				return AdminRestResponse::ok(
					[
						'preview' => $preview->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for executing UTC-preserving timezone migration only after explicit preview confirmation.
	 *
	 * @return callable
	 */
	public function migrate_timezone_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto = ConfirmTimezoneMigrationRequest::from_input( $input );

				if ( ! $dto->confirm_migration() ) {
					$this->timezone_migration->migrate_timezone( false, $dto->expected_scheduling_revision() );
				}

				if ( null !== $dto->target_wp_timezone() ) {
					$preview = $this->timezone_migration->preview_migration();
					if ( $preview->target_wp_timezone() !== $dto->target_wp_timezone() ) {
						throw TimezoneMigrationException::conflict();
					}
				}

				$result = $this->timezone_migration->migrate_timezone(
					true,
					$dto->expected_scheduling_revision()
				);

				return AdminRestResponse::ok(
					[
						'migration' => $result->to_array(),
					]
				);
			}
		);
	}
}
