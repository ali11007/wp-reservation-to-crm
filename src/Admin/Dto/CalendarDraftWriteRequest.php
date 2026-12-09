<?php
/**
 * Strict administrator request DTO for updating or rebasing a private calendar draft with If-Match CAS (IMP-048 / D1-D5).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;

/**
 * Validates draft selection array, mandatory If-Match draft_revision, and optional/required rebased calendar versions.
 */
final class CalendarDraftWriteRequest {

	/**
	 * Draft ownership credentials (draft_id + raw_tab_nonce).
	 *
	 * @var DraftTabSecretRequest
	 */
	private DraftTabSecretRequest $auth;

	/**
	 * Normalized selection payload forwarded to CalendarDraftSelection validation.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $selection;

	/**
	 * Parsed positive integer draft_revision from If-Match header or body fallback.
	 *
	 * @var int
	 */
	private int $if_match_revision;

	/**
	 * Optional/required base doctor calendar revision.
	 *
	 * @var int|null
	 */
	private ?int $base_revision;

	/**
	 * Optional/required base global scheduling revision.
	 *
	 * @var int|null
	 */
	private ?int $base_scheduling_revision;

	/**
	 * Constructor.
	 *
	 * @param DraftTabSecretRequest            $auth                     Draft authentication credentials.
	 * @param array<int, array<string, mixed>> $selection                Selection entries list.
	 * @param int                              $if_match_revision        Expected draft_revision CAS value.
	 * @param int|null                         $base_revision            Optional/rebased calendar revision.
	 * @param int|null                         $base_scheduling_revision Optional/rebased scheduling revision.
	 */
	public function __construct(
		DraftTabSecretRequest $auth,
		array $selection,
		int $if_match_revision,
		?int $base_revision = null,
		?int $base_scheduling_revision = null
	) {
		$this->auth                     = $auth;
		$this->selection                = $selection;
		$this->if_match_revision        = $if_match_revision;
		$this->base_revision            = $base_revision;
		$this->base_scheduling_revision = $base_scheduling_revision;
	}

	/**
	 * Parses and validates draft update or rebase payload strictly.
	 *
	 * @param AdminRequestInput $input         Request input reader.
	 * @param bool              $is_rebase     Whether base_revision and base_scheduling_revision are mandatory.
	 * @return self
	 * @throws AdminInputValidationException When schema or selection shape is invalid.
	 */
	public static function from_input( AdminRequestInput $input, bool $is_rebase = false ): self {
		$auth = DraftTabSecretRequest::from_input(
			$input,
			[
				'selection',
				'if_match',
				'base_revision',
				'base_scheduling_revision',
			]
		);

		$raw_if_match = $input->header( 'If-Match' );
		if ( null === $raw_if_match && $input->has( 'if_match' ) ) {
			$raw_if_match = $input->get( 'if_match' );
		}

		$if_match_revision = CalendarDraftService::parse_if_match_revision( $raw_if_match );

		$raw_selection = $input->require_array( 'selection' );
		if ( [] !== $raw_selection && array_keys( $raw_selection ) !== range( 0, count( $raw_selection ) - 1 ) ) {
			throw new AdminInputValidationException( 'Parameter "selection" must be a sequential list of draft entries.', 'mc_admin_invalid_input', 400, 'selection' );
		}

		$selection = [];
		foreach ( $raw_selection as $item ) {
			if ( ! is_array( $item ) ) {
				throw new AdminInputValidationException( 'Each draft selection entry must be an object.', 'mc_admin_invalid_input', 400, 'selection' );
			}
			$selection[] = $item;
		}

		if ( $is_rebase ) {
			$base_revision            = $input->require_int( 'base_revision' );
			$base_scheduling_revision = $input->require_int( 'base_scheduling_revision' );
		} else {
			$base_revision            = $input->optional_nullable_int( 'base_revision' );
			$base_scheduling_revision = $input->optional_nullable_int( 'base_scheduling_revision' );
		}

		return new self(
			$auth,
			$selection,
			$if_match_revision,
			$base_revision,
			$base_scheduling_revision
		);
	}

	/**
	 * Returns draft credentials.
	 *
	 * @return DraftTabSecretRequest
	 */
	public function auth(): DraftTabSecretRequest {
		return $this->auth;
	}

	/**
	 * Returns selection list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function selection(): array {
		return $this->selection;
	}

	/**
	 * Returns parsed positive If-Match draft_revision.
	 *
	 * @return int
	 */
	public function if_match_revision(): int {
		return $this->if_match_revision;
	}

	/**
	 * Returns optional or rebased calendar base revision.
	 *
	 * @return int|null
	 */
	public function base_revision(): ?int {
		return $this->base_revision;
	}

	/**
	 * Returns optional or rebased scheduling base revision.
	 *
	 * @return int|null
	 */
	public function base_scheduling_revision(): ?int {
		return $this->base_scheduling_revision;
	}
}
