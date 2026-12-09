<?php
/**
 * Strict administrator query DTO for listing needs_review_locked slots and redacted diagnostics (IMP-048).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Validates optional doctor_id UUID filter, include_past boolean query flag, and bounded diagnostic event limit.
 */
final class NeedsReviewFilterRequest {

	/**
	 * Optional canonical doctor UUID filter.
	 *
	 * @var string|null
	 */
	private ?string $doctor_id;

	/**
	 * Whether to include past unresolved needs_review_locked rows pending cleanup.
	 *
	 * @var bool
	 */
	private bool $include_past;

	/**
	 * Bounded diagnostic incident event limit (1..100).
	 *
	 * @var int
	 */
	private int $recent_incident_limit;

	/**
	 * Constructor.
	 *
	 * @param string|null $doctor_id             Optional doctor UUID filter.
	 * @param bool        $include_past          Include past unresolved rows flag.
	 * @param int         $recent_incident_limit Recent audit event limit.
	 */
	public function __construct( ?string $doctor_id, bool $include_past, int $recent_incident_limit ) {
		$this->doctor_id             = $doctor_id;
		$this->include_past          = $include_past;
		$this->recent_incident_limit = $recent_incident_limit;
	}

	/**
	 * Parses and validates optional query parameters for needs-review endpoints.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws AdminInputValidationException When UUID, boolean flag, or limit bounds are invalid.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$doctor_id    = $input->optional_uuid( 'doctor_id' );
		$include_past = $input->optional_query_bool( 'include_past', true );
		$limit        = $input->optional_nullable_int( 'recent_incident_limit' ) ?? 20;

		if ( $limit < 1 || $limit > 100 ) {
			throw new AdminInputValidationException( 'Parameter "recent_incident_limit" must be between 1 and 100.', 'mc_admin_invalid_input', 400, 'recent_incident_limit' );
		}

		return new self( $doctor_id, $include_past, $limit );
	}

	/**
	 * Returns optional canonical doctor UUID filter.
	 *
	 * @return string|null
	 */
	public function doctor_id(): ?string {
		return $this->doctor_id;
	}

	/**
	 * Returns whether past unresolved slots should be included.
	 *
	 * @return bool
	 */
	public function include_past(): bool {
		return $this->include_past;
	}

	/**
	 * Returns bounded recent audit limit.
	 *
	 * @return int
	 */
	public function recent_incident_limit(): int {
		return $this->recent_incident_limit;
	}
}
