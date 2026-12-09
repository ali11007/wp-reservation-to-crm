<?php
/**
 * Typed/safe result DTO for Didar Create Deal operation (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Represents created (with non-empty ID), rejected, failure, or unknown Deal outcomes without raw CRM data.
 */
final class CreateDealResult {

	/**
	 * Deal created with a validated non-empty Response.Id.
	 *
	 * @var string
	 */
	public const STATUS_CREATED = 'created';

	/**
	 * Deal creation explicitly rejected by Didar without confirmation.
	 *
	 * @var string
	 */
	public const STATUS_REJECTED = 'rejected';

	/**
	 * Definite request, auth, HTTP, malformed-response, or missing-ID failure.
	 *
	 * @var string
	 */
	public const STATUS_FAILURE = 'failure';

	/**
	 * Ambiguous or timed-out external outcome.
	 *
	 * @var string
	 */
	public const STATUS_UNKNOWN = 'unknown';

	/**
	 * Result status constant.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Validated non-empty Deal ID when status is STATUS_CREATED; null otherwise.
	 *
	 * @var string|null
	 */
	private ?string $deal_id;

	/**
	 * Allowlisted safe reason token.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param string      $status  Result status constant.
	 * @param string|null $deal_id Non-empty Deal ID (for STATUS_CREATED only).
	 * @param string      $reason  Allowlisted safe reason token.
	 */
	private function __construct( string $status, ?string $deal_id, string $reason ) {
		$this->status  = $status;
		$this->deal_id = $deal_id;
		$this->reason  = $reason;
	}

	/**
	 * Creates a confirmed Deal creation result after enforcing non-empty ID checks.
	 *
	 * @param string $deal_id Non-empty Didar Deal ID.
	 * @return self
	 * @throws DidarAdapterException When the Deal ID is empty or contains control characters.
	 */
	public static function created( string $deal_id ): self {
		$trimmed = trim( $deal_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			throw DidarAdapterException::invalid_id( 'deal_id' );
		}

		return new self( self::STATUS_CREATED, $trimmed, DidarOutcomeReason::CREATED );
	}

	/**
	 * Safely normalizes a Create Deal Response.Id into STATUS_CREATED or STATUS_FAILURE (missing_id).
	 *
	 * @param string|null $deal_id Candidate Response.Id string.
	 * @return self
	 */
	public static function from_response_id( ?string $deal_id ): self {
		if ( null === $deal_id ) {
			return self::missing_id();
		}

		$trimmed = trim( $deal_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return self::missing_id();
		}

		return new self( self::STATUS_CREATED, $trimmed, DidarOutcomeReason::CREATED );
	}

	/**
	 * Creates an explicit rejection result.
	 *
	 * @return self
	 */
	public static function rejected(): self {
		return new self( self::STATUS_REJECTED, null, DidarOutcomeReason::REJECTED );
	}

	/**
	 * Creates a definite failure result for missing or empty Response.Id.
	 *
	 * @return self
	 */
	public static function missing_id(): self {
		return self::failure( DidarOutcomeReason::MISSING_ID );
	}

	/**
	 * Creates a definite failure result with an allowlisted failure reason.
	 *
	 * @param string $reason One of DidarOutcomeReason failure constants.
	 * @return self
	 * @throws DidarAdapterException When reason is not an approved failure constant.
	 */
	public static function failure( string $reason = DidarOutcomeReason::REQUEST_FAILED ): self {
		return new self(
			self::STATUS_FAILURE,
			null,
			DidarOutcomeReason::assert_failure_reason( $reason )
		);
	}

	/**
	 * Creates an ambiguous/timed-out unknown result with an allowlisted unknown reason.
	 *
	 * @param string $reason One of DidarOutcomeReason unknown constants.
	 * @return self
	 * @throws DidarAdapterException When reason is not an approved unknown constant.
	 */
	public static function unknown( string $reason = DidarOutcomeReason::TRANSPORT_AMBIGUOUS ): self {
		return new self(
			self::STATUS_UNKNOWN,
			null,
			DidarOutcomeReason::assert_unknown_reason( $reason )
		);
	}

	/**
	 * Returns result status constant.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Returns validated non-empty Deal ID when created, or null otherwise.
	 *
	 * @return string|null
	 */
	public function deal_id(): ?string {
		return $this->deal_id;
	}

	/**
	 * Returns allowlisted safe reason token.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Returns whether Deal creation succeeded with a valid non-empty Deal ID.
	 *
	 * @return bool
	 */
	public function is_created(): bool {
		return self::STATUS_CREATED === $this->status
			&& null !== $this->deal_id
			&& '' !== $this->deal_id;
	}

	/**
	 * Returns whether Deal creation was rejected.
	 *
	 * @return bool
	 */
	public function is_rejected(): bool {
		return self::STATUS_REJECTED === $this->status;
	}

	/**
	 * Returns whether Deal creation failed definitely.
	 *
	 * @return bool
	 */
	public function is_failure(): bool {
		return self::STATUS_FAILURE === $this->status;
	}

	/**
	 * Returns whether Deal creation ended in an unknown/ambiguous outcome.
	 *
	 * @return bool
	 */
	public function is_unknown(): bool {
		return self::STATUS_UNKNOWN === $this->status;
	}

	/**
	 * Returns whether the running worker must release the matching commit lease without automatic replay.
	 *
	 * @return bool
	 */
	public function should_release_commit_lease(): bool {
		return ! $this->is_created();
	}

	/**
	 * Serializes a secret-free diagnostic summary without deal_id or raw CRM data.
	 *
	 * @return array{status:string,reason:string,has_deal_id:bool}
	 */
	public function to_safe_array(): array {
		return [
			'status'      => $this->status,
			'reason'      => $this->reason,
			'has_deal_id' => $this->is_created(),
		];
	}
}
