<?php
/**
 * Strict administrator request DTO for syncing/previewing service-doctor assignments (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use InvalidArgumentException;
use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Support\Uuid;

/**
 * Validates `doctor_ids` UUID list and optional `confirm_impact` boolean cleanly.
 */
final class ServiceDoctorsSyncRequest {

	/**
	 * Canonical doctor UUID strings.
	 *
	 * @var string[]
	 */
	private array $doctor_ids;

	/**
	 * Explicit impact confirmation flag for assignment removals.
	 *
	 * @var bool
	 */
	private bool $confirm_impact;

	/**
	 * Constructor.
	 *
	 * @param string[] $doctor_ids     Canonical doctor UUID list.
	 * @param bool     $confirm_impact Confirmation flag.
	 */
	public function __construct( array $doctor_ids, bool $confirm_impact ) {
		$this->doctor_ids     = $doctor_ids;
		$this->confirm_impact = $confirm_impact;
	}

	/**
	 * Parses and validates sync or sync-preview payload strictly.
	 *
	 * @param AdminRequestInput $input        Request input reader.
	 * @param bool              $preview_only Whether payload is preview-only (disallows confirm_impact).
	 * @return self
	 * @throws AdminInputValidationException When doctor_ids is missing, non-list, duplicate, or invalid UUID.
	 */
	public static function from_input( AdminRequestInput $input, bool $preview_only = false ): self {
		$allowed = $preview_only ? [ 'doctor_ids' ] : [ 'doctor_ids', 'confirm_impact' ];
		$input->assert_allowed_body_keys( $allowed );

		$raw_ids = $input->require_array( 'doctor_ids' );
		if ( [] !== $raw_ids && array_keys( $raw_ids ) !== range( 0, count( $raw_ids ) - 1 ) ) {
			throw new AdminInputValidationException( 'Parameter "doctor_ids" must be a sequential list of UUIDs.', 'mc_admin_invalid_input', 400, 'doctor_ids' );
		}

		$canonical = [];
		$seen      = [];
		foreach ( $raw_ids as $raw_id ) {
			if ( ! is_string( $raw_id ) || '' === trim( $raw_id ) ) {
				throw new AdminInputValidationException( 'Each entry in "doctor_ids" must be a canonical UUID string.', 'mc_admin_invalid_uuid', 400, 'doctor_ids' );
			}

			try {
				$uuid = Uuid::from_binary( Uuid::to_binary( trim( $raw_id ) ) );
			} catch ( InvalidArgumentException $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static validation message and internal exception chain.
				throw new AdminInputValidationException( 'Invalid doctor UUID in "doctor_ids".', 'mc_admin_invalid_uuid', 400, 'doctor_ids', $exception );
			}

			if ( isset( $seen[ $uuid ] ) ) {
				throw new AdminInputValidationException( 'Duplicate doctor UUID supplied in "doctor_ids".', 'mc_admin_invalid_input', 400, 'doctor_ids' );
			}

			$seen[ $uuid ] = true;
			$canonical[]   = $uuid;
		}

		$confirm_impact = $preview_only ? false : $input->optional_bool( 'confirm_impact', false );

		return new self( $canonical, $confirm_impact );
	}

	/**
	 * Returns validated canonical doctor UUID strings.
	 *
	 * @return string[]
	 */
	public function doctor_ids(): array {
		return $this->doctor_ids;
	}

	/**
	 * Returns confirmation flag.
	 *
	 * @return bool
	 */
	public function confirm_impact(): bool {
		return $this->confirm_impact;
	}
}
