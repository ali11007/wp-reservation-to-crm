<?php
/**
 * Shared strict confirmation-gate request DTO for doctor, service, and assignment impact actions (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Parses `confirm_impact` as a strict boolean flag (false by default).
 */
final class ImpactConfirmationRequest {

	/**
	 * Explicit administrator confirmation flag.
	 *
	 * @var bool
	 */
	private bool $confirm_impact;

	/**
	 * Constructor.
	 *
	 * @param bool $confirm_impact Explicit boolean confirmation flag.
	 */
	public function __construct( bool $confirm_impact ) {
		$this->confirm_impact = $confirm_impact;
	}

	/**
	 * Parses and validates optional `confirm_impact` boolean strictly.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys( [ 'confirm_impact' ] );

		return new self( $input->optional_bool( 'confirm_impact', false ) );
	}

	/**
	 * Returns whether explicit confirmation was supplied.
	 *
	 * @return bool
	 */
	public function confirm_impact(): bool {
		return $this->confirm_impact;
	}
}
