<?php
/**
 * Strict administrator request DTO for previewing a global scheduling grid change (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;

/**
 * Validates candidate global slot grid parameters (`slot_duration_minutes`, `day_start_hm`, `day_end_hm`).
 */
final class GlobalGridPreviewRequest {

	/**
	 * Validated candidate GridConfiguration.
	 *
	 * @var GridConfiguration
	 */
	private GridConfiguration $grid;

	/**
	 * Constructor.
	 *
	 * @param GridConfiguration $grid Candidate global grid configuration.
	 */
	public function __construct( GridConfiguration $grid ) {
		$this->grid = $grid;
	}

	/**
	 * Parses and validates global grid preview parameters strictly.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys(
			[
				'slot_duration_minutes',
				'day_start_hm',
				'day_end_hm',
			]
		);

		$grid = new GridConfiguration(
			$input->require_int( 'slot_duration_minutes' ),
			$input->require_non_empty_string( 'day_start_hm' ),
			$input->require_non_empty_string( 'day_end_hm' )
		);

		return new self( $grid );
	}

	/**
	 * Returns validated candidate GridConfiguration.
	 *
	 * @return GridConfiguration
	 */
	public function grid(): GridConfiguration {
		return $this->grid;
	}
}
