<?php
/**
 * Strict administrator request DTO for saving global scheduling grid settings with CAS and impact confirmation (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;

/**
 * Validates candidate grid parameters, optional CAS revision, and strict `confirm_impact` boolean flag.
 */
final class SaveGlobalSchedulingRequest {

	/**
	 * Validated candidate GridConfiguration.
	 *
	 * @var GridConfiguration
	 */
	private GridConfiguration $grid;

	/**
	 * Optional optimistic-lock CAS revision check.
	 *
	 * @var int|null
	 */
	private ?int $expected_revision;

	/**
	 * Strict confirmation boolean for impactful global grid updates.
	 *
	 * @var bool
	 */
	private bool $confirm_impact;

	/**
	 * Constructor.
	 *
	 * @param GridConfiguration $grid              Candidate grid configuration.
	 * @param int|null          $expected_revision Optional CAS revision.
	 * @param bool              $confirm_impact    Strict boolean confirmation flag.
	 */
	public function __construct( GridConfiguration $grid, ?int $expected_revision, bool $confirm_impact ) {
		$this->grid              = $grid;
		$this->expected_revision = $expected_revision;
		$this->confirm_impact    = $confirm_impact;
	}

	/**
	 * Parses and validates global grid save request strictly.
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
				'expected_revision',
				'confirm_impact',
			]
		);

		$grid = new GridConfiguration(
			$input->require_int( 'slot_duration_minutes' ),
			$input->require_non_empty_string( 'day_start_hm' ),
			$input->require_non_empty_string( 'day_end_hm' )
		);

		$expected_revision = $input->optional_nullable_int( 'expected_revision' );
		$confirm_impact    = $input->optional_bool( 'confirm_impact', false );

		return new self( $grid, $expected_revision, $confirm_impact );
	}

	/**
	 * Returns validated candidate GridConfiguration.
	 *
	 * @return GridConfiguration
	 */
	public function grid(): GridConfiguration {
		return $this->grid;
	}

	/**
	 * Returns optional CAS expected revision.
	 *
	 * @return int|null
	 */
	public function expected_revision(): ?int {
		return $this->expected_revision;
	}

	/**
	 * Returns explicit impact confirmation boolean.
	 *
	 * @return bool
	 */
	public function confirm_impact(): bool {
		return $this->confirm_impact;
	}
}
