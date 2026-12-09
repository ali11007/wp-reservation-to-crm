<?php
/**
 * Typed/safe result DTO for Didar Create Person operation (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Represents created (with non-empty ID), duplicate_mobile_race, failure, or unknown outcomes without raw CRM data.
 */
final class CreatePersonResult {

	/**
	 * Person created with a validated non-empty Response.Id.
	 *
	 * @var string
	 */
	public const STATUS_CREATED = 'created';

	/**
	 * Concurrent/legacy duplicate-mobile race reported during Person creation.
	 *
	 * @var string
	 */
	public const STATUS_DUPLICATE_MOBILE_RACE = 'duplicate_mobile_race';

	/**
	 * Definite failure including auth/HTTP/malformed/missing-ID errors.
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
	 * Validated non-empty Person ID when status is STATUS_CREATED; null otherwise.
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
	 * @param string|null $person_id Non-empty Person ID (for STATUS_CREATED only).
	 * @param string      $reason    Allowlisted safe reason token.
	 */
	private function __construct( string $status, ?string $person_id, string $reason ) {
		$this->status    = $status;
		$this->person_id = $person_id;
		$this->reason    = $reason;
	}

	/**
	 * Creates a successful Person creation result after enforcing non-empty ID checks.
	 *
	 * @param string $person_id Non-empty Didar Person ID.
	 * @return self
	 * @throws DidarAdapterException When the Person ID is empty or contains control characters.
	 */
	public static function created( string $person_id ): self {
		$trimmed = trim( $person_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			throw DidarAdapterException::invalid_id( 'person_id' );
		}

		return new self( self::STATUS_CREATED, $trimmed, DidarOutcomeReason::CREATED );
	}

	/**
	 * Safely normalizes a Create Person Response.Id into STATUS_CREATED or STATUS_FAILURE (missing_id).
	 *
	 * @param string|null $person_id Candidate Response.Id string.
	 * @return self
	 */
	public static function from_response_id( ?string $person_id ): self {
		if ( null === $person_id ) {
			return self::missing_id();
		}

		$trimmed = trim( $person_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return self::missing_id();
		}

		return new self( self::STATUS_CREATED, $trimmed, DidarOutcomeReason::CREATED );
	}

	/**
	 * Creates a duplicate-mobile race result permitting one fresh lookup.
	 *
	 * @return self
	 */
	public static function duplicate_mobile_race(): self {
		return new self(
			self::STATUS_DUPLICATE_MOBILE_RACE,
			null,
			DidarOutcomeReason::DUPLICATE_MOBILE_RACE
		);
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
	 * Returns validated non-empty Person ID when created, or null otherwise.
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
	 * Returns whether Person was created with a valid non-empty ID.
	 *
	 * @return bool
	 */
	public function is_created(): bool {
		return self::STATUS_CREATED === $this->status
			&& null !== $this->person_id
			&& '' !== $this->person_id;
	}

	/**
	 * Returns whether creation reported a duplicate-mobile race.
	 *
	 * @return bool
	 */
	public function is_duplicate_mobile_race(): bool {
		return self::STATUS_DUPLICATE_MOBILE_RACE === $this->status;
	}

	/**
	 * Returns whether creation failed definitely.
	 *
	 * @return bool
	 */
	public function is_failure(): bool {
		return self::STATUS_FAILURE === $this->status;
	}

	/**
	 * Returns whether creation ended in an unknown/ambiguous outcome.
	 *
	 * @return bool
	 */
	public function is_unknown(): bool {
		return self::STATUS_UNKNOWN === $this->status;
	}

	/**
	 * Returns whether the caller must stop immediately without Deal creation or replay and release the commit lease.
	 *
	 * @return bool
	 */
	public function should_stop_and_release(): bool {
		return $this->is_failure() || $this->is_unknown();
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
			'has_person_id' => $this->is_created(),
		];
	}
}
