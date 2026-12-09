<?php
/**
 * Administrator HTTP boundary controller for loading and saving doctor revisioned availability calendars (IMP-048 / C1-C7).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\SaveDoctorCalendarRequest;
use MahanClinic\Booking\Admin\Http\AdminErrorMapper;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options calendar load and complete-grid save boundaries without leaking drafts or hold owners.
 */
final class AdminCalendarController extends AbstractAdminController {

	/**
	 * Doctor calendar domain service.
	 *
	 * @var DoctorCalendarService
	 */
	private DoctorCalendarService $calendar;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security HTTP request security middleware.
	 * @param DoctorCalendarService     $calendar Doctor calendar domain service.
	 */
	public function __construct( RequestSecurityMiddleware $security, DoctorCalendarService $calendar ) {
		parent::__construct( $security );
		$this->calendar = $calendar;
	}

	/**
	 * Returns handler for loading a doctor's 30-day saved calendar with revision/scheduling_revision and hold states only.
	 *
	 * @return callable
	 */
	public function load_calendar_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$view      = $this->calendar->load_calendar( $doctor_id );

				return AdminRestResponse::ok(
					[
						'calendar' => $view->to_array(),
					],
					[
						'ETag'                     => '"' . $view->revision() . ':' . $view->scheduling_revision() . '"',
						'X-MC-Calendar-Revision'   => (string) $view->revision(),
						'X-MC-Scheduling-Revision' => (string) $view->scheduling_revision(),
						'Cache-Control'            => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for atomic complete-grid calendar save preserving CAS revisions and 409 calendar_conflict semantics.
	 *
	 * @return callable
	 */
	public function save_calendar_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ) {
				$doctor_id = $input->require_uuid( 'doctor_id' );
				$dto       = SaveDoctorCalendarRequest::from_input( $input );

				try {
					$result = $this->calendar->save_calendar(
						$doctor_id,
						$dto->selections(),
						$dto->base_revision(),
						$dto->base_scheduling_revision(),
						$dto->draft_id(),
						$dto->tab_nonce()
					);
				} catch ( DoctorCalendarException $exception ) {
					if ( DoctorCalendarException::CODE_CONFLICT === $exception->error_code() ) {
						return AdminErrorMapper::calendar_conflict_envelope( $exception, $doctor_id );
					}

					throw $exception;
				}

				return AdminRestResponse::ok(
					AdminCatalogSerializer::doctor_calendar_save_result( $result ),
					[
						'ETag'                     => '"' . $result->current_revision() . ':' . $result->scheduling_revision() . '"',
						'X-MC-Calendar-Revision'   => (string) $result->current_revision(),
						'X-MC-Scheduling-Revision' => (string) $result->scheduling_revision(),
						'Cache-Control'            => 'no-store',
					]
				);
			}
		);
	}
}
