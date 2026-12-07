<?php
/**
 * Exception raised on private calendar draft authorization, missing/expired lookup, validation, or If-Match CAS conflicts (IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use RuntimeException;

/**
 * Carries explicit draft error codes including 409 draft_conflict without exposing other-admin draft details or secrets.
 */
final class CalendarDraftException extends RuntimeException {

	/**
	 * Machine error codes matching admin calendar draft contract.
	 */
	public const CODE_FORBIDDEN        = 'forbidden';
	public const CODE_NOT_FOUND        = 'draft_not_found';
	public const CODE_DRAFT_CONFLICT   = 'draft_conflict';
	public const CODE_INVALID_INPUT    = 'invalid_draft_request';
	public const CODE_INVALID_IF_MATCH = 'invalid_if_match';
	public const CODE_UNINITIALIZED    = 'scheduling_uninitialized';
	public const CODE_MAINTENANCE      = 'scheduling_maintenance_mode';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Current persisted draft_revision when 409 draft_conflict occurs.
	 *
	 * @var int|null
	 */
	private ?int $current_draft_revision;

	/**
	 * Constructor.
	 *
	 * @param string   $message                Safe diagnostic message.
	 * @param int      $status_code            HTTP status code.
	 * @param string   $error_code             Machine error code.
	 * @param int|null $current_draft_revision Current draft_revision on conflict.
	 */
	public function __construct(
		string $message,
		int $status_code = 400,
		string $error_code = self::CODE_INVALID_INPUT,
		?int $current_draft_revision = null
	) {
		parent::__construct( $message, $status_code );
		$this->error_code             = $error_code;
		$this->current_draft_revision = $current_draft_revision;
	}

	/**
	 * Builds a 403 manage_options authorization failure.
	 *
	 * @return self
	 */
	public static function forbidden(): self {
		return new self(
			'Administrator capability manage_options is required.',
			403,
			self::CODE_FORBIDDEN
		);
	}

	/**
	 * Builds a 404 not-found failure (used consistently for missing, expired, wrong-owner, or wrong-tab drafts).
	 *
	 * @param string $message Safe diagnostic message.
	 * @return self
	 */
	public static function not_found( string $message = 'Calendar draft was not found.' ): self {
		return new self( $message, 404, self::CODE_NOT_FOUND );
	}

	/**
	 * Builds a 409 draft_conflict failure for stale If-Match draft writes.
	 *
	 * @param int $current_draft_revision Current persisted draft_revision.
	 * @return self
	 */
	public static function draft_conflict( int $current_draft_revision ): self {
		return new self(
			'Calendar draft was updated concurrently. Reload the draft before writing again.',
			409,
			self::CODE_DRAFT_CONFLICT,
			$current_draft_revision
		);
	}

	/**
	 * Builds a 400 validation failure.
	 *
	 * @param string $message Diagnostic validation error.
	 * @return self
	 */
	public static function invalid_input( string $message ): self {
		return new self( $message, 400, self::CODE_INVALID_INPUT );
	}

	/**
	 * Builds a 400 missing or malformed If-Match failure.
	 *
	 * @param string $message Diagnostic validation error.
	 * @return self
	 */
	public static function invalid_if_match( string $message = 'A valid positive integer If-Match draft revision is required.' ): self {
		return new self( $message, 400, self::CODE_INVALID_IF_MATCH );
	}

	/**
	 * Builds a 409 uninitialized global scheduling failure.
	 *
	 * @return self
	 */
	public static function scheduling_uninitialized(): self {
		return new self(
			'Global scheduling settings must be configured before accessing calendar drafts.',
			409,
			self::CODE_UNINITIALIZED
		);
	}

	/**
	 * Builds a 503 maintenance-mode failure when timezone migration is in progress.
	 *
	 * @return self
	 */
	public static function maintenance_mode(): self {
		return new self(
			'Scheduling is temporarily in maintenance mode during timezone migration.',
			503,
			self::CODE_MAINTENANCE
		);
	}

	/**
	 * Returns machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function status_code(): int {
		return $this->getCode() > 0 ? $this->getCode() : 400;
	}

	/**
	 * Returns current draft_revision on 409 draft_conflict, or null.
	 *
	 * @return int|null
	 */
	public function current_draft_revision(): ?int {
		return $this->current_draft_revision;
	}

	/**
	 * Serializes a safe conflict payload without any raw secrets or other-admin draft data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_conflict_array(): array {
		return [
			'code'                   => $this->error_code,
			'message'                => $this->getMessage(),
			'current_draft_revision' => $this->current_draft_revision,
		];
	}
}
