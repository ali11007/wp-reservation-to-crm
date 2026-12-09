<?php
/**
 * Typed/safe result DTO for Didar Find Person by Mobile operation (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Represents none, one (with validated non-empty Person ID), multiple, failure, or unknown outcomes without raw CRM data.
 */
final class FindPersonResult {

	/**
	 * Zero persons matched the lookup mobile.
	 *
	 * @var string
	 */
	public const STATUS_NONE = 'none';

	/**
	 * Exactly one person matched with a valid non-empty ID.
	 *
	 * @var string
	 */
	public const STATUS_ONE = 'one';

	/**
	 * Multiple persons matched the lookup mobile.
	 *
	 * @var string
	 */
	public const STATUS_MULTIPLE = 'multiple';

	/**
	 * Definite request, response-shape, auth, or missing-ID failure.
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
	 * Validated non-empty Person ID when status is STATUS_ONE; null otherwise.
	 *
	 * @var string|null
	 */
	private ?string $person_id;

	/**
	 * Allowlisted safe reason token.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param string      $status    Result status constant.
	 * @param string|null $person_id Non-empty Person ID (for STATUS_ONE only).
	 * @param string      $reason    Allowlisted safe reason token.
	 */
	private function __construct( string $status, ?string $person_id, string $reason ) {
		$this->status    = $status;
		$this->person_id = $person_id;
		$this->reason    = $reason;
	}

	/**
	 * Creates a zero-match result.
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self( self::STATUS_NONE, null, DidarOutcomeReason::NONE );
	}

	/**
	 * Creates an exact-one match result after enforcing non-empty ID checks.
	 *
	 * @param string $person_id Non-empty Didar Person ID.
	 * @return self
	 * @throws DidarAdapterException When the Person ID is empty or contains control characters.
	 */
	public static function one( string $person_id ): self {
		$trimmed = trim( $person_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			throw DidarAdapterException::invalid_id( 'person_id' );
		}

		return new self( self::STATUS_ONE, $trimmed, DidarOutcomeReason::FOUND_ONE );
	}

	/**
	 * Safely normalizes a single-item Person ID into STATUS_ONE or STATUS_FAILURE (missing_id).
	 *
	 * @param string|null $person_id Candidate Person ID extracted from a single-element Response array.
	 * @return self
	 */
	public static function from_single_id( ?string $person_id ): self {
		if ( null === $person_id ) {
			return self::missing_id();
		}

		$trimmed = trim( $person_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return self::missing_id();
		}

		return new self( self::STATUS_ONE, $trimmed, DidarOutcomeReason::FOUND_ONE );
	}

	/**
	 * Creates a multiple-match result.
	 *
	 * @return self
	 */
	public static function multiple(): self {
		return new self( self::STATUS_MULTIPLE, null, DidarOutcomeReason::MULTIPLE_MATCHES );
	}

	/**
	 * Creates a definite failure result for missing or empty Response[].Id.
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
	 * Returns validated non-empty Person ID when status is STATUS_ONE, or null otherwise.
	 *
	 * @return string|null
	 */
	public function person_id(): ?string {
		return $this->person_id;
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
	 * Returns whether zero persons matched.
	 *
	 * @return bool
	 */
	public function is_none(): bool {
		return self::STATUS_NONE === $this->status;
	}

	/**
	 * Returns whether exactly one person matched with a valid non-empty ID.
	 *
	 * @return bool
	 */
	public function is_one(): bool {
		return self::STATUS_ONE === $this->status
			&& null !== $this->person_id
			&& '' !== $this->person_id;
	}

	/**
	 * Returns whether multiple persons matched.
	 *
	 * @return bool
	 */
	public function is_multiple(): bool {
		return self::STATUS_MULTIPLE === $this->status;
	}

	/**
	 * Returns whether lookup failed definitely.
	 *
	 * @return bool
	 */
	public function is_failure(): bool {
		return self::STATUS_FAILURE === $this->status;
	}

	/**
	 * Returns whether lookup ended in an unknown/ambiguous outcome.
	 *
	 * @return bool
	 */
	public function is_unknown(): bool {
		return self::STATUS_UNKNOWN === $this->status;
	}

	/**
	 * Returns whether the caller must stop the Didar sequence and release the commit lease.
	 *
	 * @return bool
	 */
	public function should_stop_and_release(): bool {
		return $this->is_multiple() || $this->is_failure() || $this->is_unknown();
	}

	/**
	 * Serializes a secret-free diagnostic summary without person_id or raw CRM data.
	 *
	 * @return array{status:string,reason:string,has_person_id:bool}
	 */
	public function to_safe_array(): array {
		return [
			'status'        => $this->status,
			'reason'        => $this->reason,
			'has_person_id' => $this->is_one(),
		];
	}
}
