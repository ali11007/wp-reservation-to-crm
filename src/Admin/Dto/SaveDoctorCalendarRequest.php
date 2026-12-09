<?php
/**
 * Strict administrator request DTO for complete-grid saved calendar mutation (IMP-048 / C1-C7).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Validates complete doctor calendar selection array, CAS base revisions, and optional paired draft token.
 */
final class SaveDoctorCalendarRequest {

	/**
	 * Complete desired grid entries ({local_date, local_time, [enabled]}).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $selections;

	/**
	 * Loaded doctor calendar revision for optimistic locking.
	 *
	 * @var int
	 */
	private int $base_revision;

	/**
	 * Loaded global scheduling revision for optimistic locking.
	 *
	 * @var int
	 */
	private int $base_scheduling_revision;

	/**
	 * Optional draft UUID to atomically delete upon save success.
	 *
	 * @var string|null
	 */
	private ?string $draft_id;

	/**
	 * Optional raw per-tab secret paired with draft_id.
	 *
	 * @var string|null
	 */
	private ?string $tab_nonce;

	/**
	 * Constructor.
	 *
	 * @param array<int, array<string, mixed>> $selections               Complete desired grid selections.
	 * @param int                              $base_revision            Doctor calendar base revision.
	 * @param int                              $base_scheduling_revision Global scheduling base revision.
	 * @param string|null                      $draft_id                 Optional paired draft UUID.
	 * @param string|null                      $tab_nonce                Optional paired tab secret.
	 */
	public function __construct(
		array $selections,
		int $base_revision,
		int $base_scheduling_revision,
		?string $draft_id = null,
		?string $tab_nonce = null
	) {
		$this->selections               = $selections;
		$this->base_revision            = $base_revision;
		$this->base_scheduling_revision = $base_scheduling_revision;
		$this->draft_id                 = $draft_id;
		$this->tab_nonce                = $tab_nonce;
	}

	/**
	 * Parses and validates complete-grid save payload strictly.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws AdminInputValidationException When selections list, revisions, or draft pairing fail schema validation.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys(
			[
				'selections',
				'base_revision',
				'base_scheduling_revision',
				'draft_id',
				'tab_nonce',
			]
		);

		$raw_selections = $input->require_array( 'selections' );
		if ( [] !== $raw_selections && array_keys( $raw_selections ) !== range( 0, count( $raw_selections ) - 1 ) ) {
			throw new AdminInputValidationException( 'Parameter "selections" must be a sequential list of grid entries.', 'mc_admin_invalid_input', 400, 'selections' );
		}

		$selections = [];
		foreach ( $raw_selections as $item ) {
			if ( ! is_array( $item ) ) {
				throw new AdminInputValidationException( 'Each calendar grid selection entry must be an object.', 'mc_admin_invalid_input', 400, 'selections' );
			}
			$selections[] = $item;
		}

		$base_revision            = $input->require_int( 'base_revision' );
		$base_scheduling_revision = $input->require_int( 'base_scheduling_revision' );
		$draft_id                 = $input->optional_uuid( 'draft_id' );
		$tab_nonce                = null !== $draft_id
			? DraftTabSecretRequest::extract_optional_secret( $input, $draft_id )
			: null;

		return new self(
			$selections,
			$base_revision,
			$base_scheduling_revision,
			$draft_id,
			$tab_nonce
		);
	}

	/**
	 * Returns desired selection entries.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function selections(): array {
		return $this->selections;
	}

	/**
	 * Returns loaded base doctor revision.
	 *
	 * @return int
	 */
	public function base_revision(): int {
		return $this->base_revision;
	}

	/**
	 * Returns loaded base scheduling revision.
	 *
	 * @return int
	 */
	public function base_scheduling_revision(): int {
		return $this->base_scheduling_revision;
	}

	/**
	 * Returns optional paired draft UUID.
	 *
	 * @return string|null
	 */
	public function draft_id(): ?string {
		return $this->draft_id;
	}

	/**
	 * Returns optional paired raw tab secret.
	 *
	 * @return string|null
	 */
	public function tab_nonce(): ?string {
		return $this->tab_nonce;
	}
}
