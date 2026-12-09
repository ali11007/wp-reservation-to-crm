<?php
/**
 * Typed outcome DTO for Didar Person resolution policy (IMP-029).
 *
 * @package MahanClinic\Booking\Didar\Person
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Person;

use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;

/**
 * Represents either a resolved non-empty Person ID (existing, newly created, or post-race lookup) or a safe stop.
 */
final class PersonResolutionResult {

	/**
	 * Person resolved with a validated non-empty ID; Deal creation may proceed once.
	 *
	 * @var string
	 */
	public const STATUS_RESOLVED = 'resolved';

	/**
	 * Person resolution stopped safely; caller must release commit lease and must not create a Deal.
	 *
	 * @var string
	 */
	public const STATUS_STOPPED = 'stopped';

	/**
	 * Resolution path: reused exact one existing Person from lookup.
	 *
	 * @var string
	 */
	public const OUTCOME_REUSED_EXISTING = 'reused_existing';

	/**
	 * Resolution path: created new Person after zero-result lookup(s).
	 *
	 * @var string
	 */
	public const OUTCOME_CREATED_NEW = 'created_new';

	/**
	 * Resolution path: reused exact one Person from the single allowed fresh lookup after duplicate_mobile_race.
	 *
	 * @var string
	 */
	public const OUTCOME_RESOLVED_AFTER_RACE = 'resolved_after_duplicate_race';

	/**
	 * Resolution path: stopped due to multiple matches, failure, unknown outcome, or unresolved duplicate race.
	 *
	 * @var string
	 */
	public const OUTCOME_STOPPED = 'stopped';

	/**
	 * High-level resolution status (STATUS_RESOLVED or STATUS_STOPPED).
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Resolution path constant (OUTCOME_*).
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * Validated non-empty Person ID when resolved; null when stopped.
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
	 * Total Person lookups performed in this resolution run (1-3).
	 *
	 * @var int
	 */
	private int $lookup_count;

	/**
	 * Whether the Iranian 09xxxxxxxxx fallback lookup was executed.
	 *
	 * @var bool
	 */
	private bool $used_local_fallback;

	/**
	 * Whether the single post-duplicate-create fresh lookup was executed.
	 *
	 * @var bool
	 */
	private bool $used_duplicate_race_lookup;

	/**
	 * Constructor.
	 *
	 * @param string      $status                     STATUS_RESOLVED or STATUS_STOPPED.
	 * @param string      $outcome                    OUTCOME_* constant.
	 * @param string|null $person_id                  Non-empty Person ID when resolved, or null.
	 * @param string      $reason                     Allowlisted safe reason token.
	 * @param int         $lookup_count               Count of lookup calls performed.
	 * @param bool        $used_local_fallback        Whether 09xxxxxxxxx fallback lookup ran.
	 * @param bool        $used_duplicate_race_lookup Whether post-create fresh lookup ran.
	 */
	private function __construct(
		string $status,
		string $outcome,
		?string $person_id,
		string $reason,
		int $lookup_count,
		bool $used_local_fallback,
		bool $used_duplicate_race_lookup
	) {
		$this->status                     = $status;
		$this->outcome                    = $outcome;
		$this->person_id                  = $person_id;
		$this->reason                     = $reason;
		$this->lookup_count               = $lookup_count;
		$this->used_local_fallback        = $used_local_fallback;
		$this->used_duplicate_race_lookup = $used_duplicate_race_lookup;
	}

	/**
	 * Creates a resolved result reusing an existing Person ID.
	 *
	 * @param string $person_id           Non-empty Person ID.
	 * @param int    $lookup_count        Number of lookups executed (1 or 2).
	 * @param bool   $used_local_fallback Whether Iranian 09xxxxxxxxx fallback matched.
	 * @return self
	 * @throws DidarAdapterException When Person ID is empty or contains control characters.
	 */
	public static function resolved_existing(
		string $person_id,
		int $lookup_count,
		bool $used_local_fallback
	): self {
		return new self(
			self::STATUS_RESOLVED,
			self::OUTCOME_REUSED_EXISTING,
			self::validate_non_empty_id( $person_id ),
			DidarOutcomeReason::FOUND_ONE,
			$lookup_count,
			$used_local_fallback,
			false
		);
	}

	/**
	 * Creates a resolved result from a newly created Person ID.
	 *
	 * @param string $person_id           Non-empty Person ID.
	 * @param int    $lookup_count        Number of prior lookups (1 or 2).
	 * @param bool   $used_local_fallback Whether Iranian 09xxxxxxxxx fallback ran.
	 * @return self
	 * @throws DidarAdapterException When Person ID is empty or contains control characters.
	 */
	public static function created_new(
		string $person_id,
		int $lookup_count,
		bool $used_local_fallback
	): self {
		return new self(
			self::STATUS_RESOLVED,
			self::OUTCOME_CREATED_NEW,
			self::validate_non_empty_id( $person_id ),
			DidarOutcomeReason::CREATED,
			$lookup_count,
			$used_local_fallback,
			false
		);
	}

	/**
	 * Creates a resolved result from the single fresh lookup after duplicate_mobile_race.
	 *
	 * @param string $person_id           Non-empty Person ID.
	 * @param int    $lookup_count        Total lookups including the post-race lookup (2 or 3).
	 * @param bool   $used_local_fallback Whether Iranian 09xxxxxxxxx fallback ran earlier.
	 * @return self
	 * @throws DidarAdapterException When Person ID is empty or contains control characters.
	 */
	public static function resolved_after_duplicate_race(
		string $person_id,
		int $lookup_count,
		bool $used_local_fallback
	): self {
		return new self(
			self::STATUS_RESOLVED,
			self::OUTCOME_RESOLVED_AFTER_RACE,
			self::validate_non_empty_id( $person_id ),
			DidarOutcomeReason::FOUND_ONE,
			$lookup_count,
			$used_local_fallback,
			true
		);
	}

	/**
	 * Creates a safe-stop result signaling the caller to release the commit lease and skip Deal creation.
	 *
	 * @param string $reason                     Allowlisted failure/stop reason.
	 * @param int    $lookup_count               Lookups executed prior to stopping.
	 * @param bool   $used_local_fallback        Whether Iranian 09xxxxxxxxx fallback ran.
	 * @param bool   $used_duplicate_race_lookup Whether post-create fresh lookup ran.
	 * @return self
	 */
	public static function stopped(
		string $reason,
		int $lookup_count,
		bool $used_local_fallback,
		bool $used_duplicate_race_lookup
	): self {
		return new self(
			self::STATUS_STOPPED,
			self::OUTCOME_STOPPED,
			null,
			DidarOutcomeReason::assert_allowed( $reason ),
			$lookup_count,
			$used_local_fallback,
			$used_duplicate_race_lookup
		);
	}

	/**
	 * Returns high-level resolution status.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Returns specific resolution path outcome.
	 *
	 * @return string
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * Returns validated non-empty Person ID when resolved, or null when stopped.
	 *
	 * @return string|null
	 */
	public function person_id(): ?string {
		return $this->person_id;
	}

	/**
	 * Returns non-empty Person ID or throws so Deal creation cannot proceed without a valid Person ID.
	 *
	 * @return string
	 * @throws DidarAdapterException When resolution did not yield a valid non-empty Person ID.
	 */
	public function require_person_id(): string {
		if ( ! $this->is_resolved() || null === $this->person_id ) {
			throw DidarAdapterException::invalid_id( 'person_id' );
		}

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
	 * Returns number of find_person_by_mobile calls performed.
	 *
	 * @return int
	 */
	public function lookup_count(): int {
		return $this->lookup_count;
	}

	/**
	 * Returns whether the Iranian 09xxxxxxxxx fallback lookup ran.
	 *
	 * @return bool
	 */
	public function used_local_fallback(): bool {
		return $this->used_local_fallback;
	}

	/**
	 * Returns whether the single post-duplicate-create fresh lookup ran.
	 *
	 * @return bool
	 */
	public function used_duplicate_race_lookup(): bool {
		return $this->used_duplicate_race_lookup;
	}

	/**
	 * Returns whether Person resolution produced a valid non-empty Person ID.
	 *
	 * @return bool
	 */
	public function is_resolved(): bool {
		return self::STATUS_RESOLVED === $this->status
			&& null !== $this->person_id
			&& '' !== $this->person_id;
	}

	/**
	 * Returns whether Person resolution stopped and caller must release the commit lease.
	 *
	 * @return bool
	 */
	public function should_release_commit_lease(): bool {
		return ! $this->is_resolved();
	}

	/**
	 * Serializes secret-free diagnostic metadata without person_id or customer data.
	 *
	 * @return array{
	 *     status:string,
	 *     outcome:string,
	 *     reason:string,
	 *     lookup_count:int,
	 *     used_local_fallback:bool,
	 *     used_duplicate_race_lookup:bool,
	 *     has_person_id:bool
	 * }
	 */
	public function to_safe_array(): array {
		return [
			'status'                     => $this->status,
			'outcome'                    => $this->outcome,
			'reason'                     => $this->reason,
			'lookup_count'               => $this->lookup_count,
			'used_local_fallback'        => $this->used_local_fallback,
			'used_duplicate_race_lookup' => $this->used_duplicate_race_lookup,
			'has_person_id'              => $this->is_resolved(),
		];
	}

	/**
	 * Enforces non-empty single-line Person ID invariant.
	 *
	 * @param string $person_id Candidate Person ID.
	 * @return string Trimmed Person ID.
	 * @throws DidarAdapterException When empty or containing control characters.
	 */
	private static function validate_non_empty_id( string $person_id ): string {
		$trimmed = trim( $person_id );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			throw DidarAdapterException::invalid_id( 'person_id' );
		}

		return $trimmed;
	}
}
