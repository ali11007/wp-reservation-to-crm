<?php
/**
 * Scriptable, zero-persistence MockDidarAdapter enforcing the documented Didar call-order contract (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Development/test-only mock adapter validating Person-resolution and Deal-creation sequence without CRM persistence or runtime claims.
 */
final class MockDidarAdapter implements DidarAdapterInterface {

	/**
	 * Operation identifier for Find Person by Mobile.
	 *
	 * @var string
	 */
	public const OP_FIND_PERSON = 'find_person_by_mobile';

	/**
	 * Operation identifier for Create Person.
	 *
	 * @var string
	 */
	public const OP_CREATE_PERSON = 'create_person';

	/**
	 * Operation identifier for Create Deal.
	 *
	 * @var string
	 */
	public const OP_CREATE_DEAL = 'create_deal';

	/**
	 * Initial phase before any operation runs in the current attempt.
	 *
	 * @var string
	 */
	public const PHASE_INITIAL = 'initial';

	/**
	 * Phase after initial find_person_by_mobile returned none (allows one fallback lookup or create_person).
	 *
	 * @var string
	 */
	public const PHASE_AFTER_FIND_NONE = 'after_find_none';

	/**
	 * Phase after create_person returned duplicate_mobile_race (allows exactly one fresh lookup).
	 *
	 * @var string
	 */
	public const PHASE_AFTER_DUPLICATE_RACE = 'after_duplicate_race';

	/**
	 * Phase once exactly one non-empty Person ID is resolved (allows create_deal once with that Person ID).
	 *
	 * @var string
	 */
	public const PHASE_PERSON_RESOLVED = 'person_resolved';

	/**
	 * Terminal phase for the current attempt (blocks further calls/replays unless a new attempt begins).
	 *
	 * @var string
	 */
	public const PHASE_TERMINATED = 'terminated';

	/**
	 * Maximum initial find_person_by_mobile calls before create_person (E.164 lookup + optional local fallback).
	 *
	 * @var int
	 */
	private const MAX_INITIAL_LOOKUPS = 2;

	/**
	 * Scripted FIFO queue of FindPersonResult outcomes.
	 *
	 * @var FindPersonResult[]
	 */
	private array $find_person_queue = [];

	/**
	 * Scripted FIFO queue of CreatePersonResult outcomes.
	 *
	 * @var CreatePersonResult[]
	 */
	private array $create_person_queue = [];

	/**
	 * Scripted FIFO queue of CreateDealResult outcomes.
	 *
	 * @var CreateDealResult[]
	 */
	private array $create_deal_queue = [];

	/**
	 * Whether find_person_by_mobile may automatically start a fresh attempt after a terminated attempt.
	 *
	 * @var bool
	 */
	private bool $allow_sequential_attempts;

	/**
	 * Current call-order phase for the active attempt.
	 *
	 * @var string
	 */
	private string $phase = self::PHASE_INITIAL;

	/**
	 * Current 1-based attempt number.
	 *
	 * @var int
	 */
	private int $attempt_number = 1;

	/**
	 * Count of initial find_person_by_mobile calls in the current attempt.
	 *
	 * @var int
	 */
	private int $initial_lookup_count = 0;

	/**
	 * Resolved non-empty Person ID for the current attempt, or null.
	 *
	 * @var string|null
	 */
	private ?string $resolved_person_id = null;

	/**
	 * Ephemeral in-memory call log (never persisted to database, options, or disk).
	 *
	 * @var array<int, array{attempt:int,operation:string,status:string,reason:string,request:object}>
	 */
	private array $recorded_calls = [];

	/**
	 * Constructor.
	 *
	 * @param bool $allow_sequential_attempts Whether calling find_person_by_mobile after a terminated attempt begins a new attempt.
	 */
	public function __construct( bool $allow_sequential_attempts = false ) {
		$this->allow_sequential_attempts = $allow_sequential_attempts;
	}

	/**
	 * Enqueues one or more FindPersonResult outcomes in FIFO order.
	 *
	 * @param FindPersonResult ...$results Scripted lookup results.
	 * @return self
	 */
	public function queue_find_person_result( FindPersonResult ...$results ): self {
		foreach ( $results as $result ) {
			$this->find_person_queue[] = $result;
		}

		return $this;
	}

	/**
	 * Enqueues one or more CreatePersonResult outcomes in FIFO order.
	 *
	 * @param CreatePersonResult ...$results Scripted Person creation results.
	 * @return self
	 */
	public function queue_create_person_result( CreatePersonResult ...$results ): self {
		foreach ( $results as $result ) {
			$this->create_person_queue[] = $result;
		}

		return $this;
	}

	/**
	 * Enqueues one or more CreateDealResult outcomes in FIFO order.
	 *
	 * @param CreateDealResult ...$results Scripted Deal creation results.
	 * @return self
	 */
	public function queue_create_deal_result( CreateDealResult ...$results ): self {
		foreach ( $results as $result ) {
			$this->create_deal_queue[] = $result;
		}

		return $this;
	}

	/**
	 * Executes mocked Find Person by Mobile while strictly enforcing call-order rules.
	 *
	 * @param FindPersonRequest $request Lookup mobile phone request.
	 * @return FindPersonResult
	 * @throws DidarAdapterException On call-order violation or unconfigured queue.
	 */
	public function find_person_by_mobile( FindPersonRequest $request ): FindPersonResult {
		if ( self::PHASE_TERMINATED === $this->phase ) {
			if ( ! $this->allow_sequential_attempts ) {
				throw DidarAdapterException::call_order_violation(
					'MockDidarAdapter rejected find_person_by_mobile after the booking sequence already terminated.'
				);
			}

			$this->start_next_attempt();
		}

		$is_post_race_lookup = self::PHASE_AFTER_DUPLICATE_RACE === $this->phase;

		if (
			! $is_post_race_lookup
			&& self::PHASE_INITIAL !== $this->phase
			&& self::PHASE_AFTER_FIND_NONE !== $this->phase
		) {
			throw DidarAdapterException::call_order_violation(
				'MockDidarAdapter rejected find_person_by_mobile because a Person ID is already resolved.'
			);
		}

		if ( self::PHASE_AFTER_FIND_NONE === $this->phase && $this->initial_lookup_count >= self::MAX_INITIAL_LOOKUPS ) {
			throw DidarAdapterException::call_order_violation(
				'MockDidarAdapter rejected repeated find_person_by_mobile after initial and fallback lookups returned none.'
			);
		}

		if ( [] === $this->find_person_queue ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed operation constant only.
			throw DidarAdapterException::mock_misconfigured( self::OP_FIND_PERSON );
		}

		$result = array_shift( $this->find_person_queue );

		if ( $is_post_race_lookup ) {
			if ( $result->is_one() ) {
				$this->phase              = self::PHASE_PERSON_RESOLVED;
				$this->resolved_person_id = $result->person_id();
			} else {
				// Contract: duplicate_mobile_race permits one fresh lookup and continues ONLY on exactly one result.
				$this->phase              = self::PHASE_TERMINATED;
				$this->resolved_person_id = null;
			}
		} else {
			++$this->initial_lookup_count;
			if ( $result->is_none() ) {
				$this->phase              = self::PHASE_AFTER_FIND_NONE;
				$this->resolved_person_id = null;
			} elseif ( $result->is_one() ) {
				$this->phase              = self::PHASE_PERSON_RESOLVED;
				$this->resolved_person_id = $result->person_id();
			} else {
				$this->phase              = self::PHASE_TERMINATED;
				$this->resolved_person_id = null;
			}
		}

		$this->record_call( self::OP_FIND_PERSON, $result->status(), $result->reason(), $request );

		return $result;
	}

	/**
	 * Executes mocked Create Person while strictly enforcing call-order and no-replay rules.
	 *
	 * @param CreatePersonRequest $request Validated Create Person request.
	 * @return CreatePersonResult
	 * @throws DidarAdapterException On call-order violation or unconfigured queue.
	 */
	public function create_person( CreatePersonRequest $request ): CreatePersonResult {
		if ( self::PHASE_AFTER_FIND_NONE !== $this->phase ) {
			throw DidarAdapterException::call_order_violation(
				'MockDidarAdapter rejected create_person: it may only run after find_person_by_mobile returns none and never replays.'
			);
		}

		if ( [] === $this->create_person_queue ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed operation constant only.
			throw DidarAdapterException::mock_misconfigured( self::OP_CREATE_PERSON );
		}

		$result = array_shift( $this->create_person_queue );

		if ( $result->is_created() ) {
			$this->phase              = self::PHASE_PERSON_RESOLVED;
			$this->resolved_person_id = $result->person_id();
		} elseif ( $result->is_duplicate_mobile_race() ) {
			$this->phase              = self::PHASE_AFTER_DUPLICATE_RACE;
			$this->resolved_person_id = null;
		} else {
			$this->phase              = self::PHASE_TERMINATED;
			$this->resolved_person_id = null;
		}

		$this->record_call( self::OP_CREATE_PERSON, $result->status(), $result->reason(), $request );

		return $result;
	}

	/**
	 * Executes mocked Create Deal while strictly enforcing prior Person resolution, matching PersonId, and no-replay rules.
	 *
	 * @param CreateDealRequest $request Validated Create Deal request.
	 * @return CreateDealResult
	 * @throws DidarAdapterException On call-order violation, PersonId mismatch, or unconfigured queue.
	 */
	public function create_deal( CreateDealRequest $request ): CreateDealResult {
		if ( self::PHASE_PERSON_RESOLVED !== $this->phase || null === $this->resolved_person_id ) {
			throw DidarAdapterException::call_order_violation(
				'MockDidarAdapter rejected create_deal: a valid resolved or created Person ID is required first and Deal creation never replays.'
			);
		}

		if ( $request->person_id() !== $this->resolved_person_id ) {
			throw DidarAdapterException::call_order_violation(
				'MockDidarAdapter rejected create_deal: CreateDealRequest person_id does not match the resolved Person ID.'
			);
		}

		if ( [] === $this->create_deal_queue ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed operation constant only.
			throw DidarAdapterException::mock_misconfigured( self::OP_CREATE_DEAL );
		}

		$result                   = array_shift( $this->create_deal_queue );
		$this->phase              = self::PHASE_TERMINATED;
		$this->resolved_person_id = null;

		$this->record_call( self::OP_CREATE_DEAL, $result->status(), $result->reason(), $request );

		return $result;
	}

	/**
	 * Begins a new booking-attempt sequence in memory while preserving queued results and recorded call history.
	 *
	 * @return void
	 */
	public function start_next_attempt(): void {
		++$this->attempt_number;
		$this->phase                = self::PHASE_INITIAL;
		$this->initial_lookup_count = 0;
		$this->resolved_person_id   = null;
	}

	/**
	 * Clears all queued responses, recorded calls, and state in memory.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->find_person_queue    = [];
		$this->create_person_queue  = [];
		$this->create_deal_queue    = [];
		$this->recorded_calls       = [];
		$this->phase                = self::PHASE_INITIAL;
		$this->attempt_number       = 1;
		$this->initial_lookup_count = 0;
		$this->resolved_person_id   = null;
	}

	/**
	 * Returns ordered operation names recorded in memory.
	 *
	 * @return string[]
	 */
	public function call_sequence(): array {
		return array_map(
			static fn ( array $entry ): string => $entry['operation'],
			$this->recorded_calls
		);
	}

	/**
	 * Returns total number of accepted adapter calls recorded in memory.
	 *
	 * @return int
	 */
	public function call_count(): int {
		return count( $this->recorded_calls );
	}

	/**
	 * Returns ephemeral in-memory call records (never persisted).
	 *
	 * @return array<int, array{attempt:int,operation:string,status:string,reason:string,request:object}>
	 */
	public function recorded_calls(): array {
		return $this->recorded_calls;
	}

	/**
	 * Returns current call-order phase constant.
	 *
	 * @return string
	 */
	public function current_phase(): string {
		return $this->phase;
	}

	/**
	 * Returns currently resolved Person ID for the active attempt, or null.
	 *
	 * @return string|null
	 */
	public function resolved_person_id(): ?string {
		return $this->resolved_person_id;
	}

	/**
	 * Always returns false: MockDidarAdapter never persists CRM or customer data.
	 *
	 * @return bool
	 */
	public function has_persisted_state(): bool {
		return false;
	}

	/**
	 * Appends one in-memory call entry.
	 *
	 * @param string $operation Operation constant.
	 * @param string $status    Result status constant.
	 * @param string $reason    Allowlisted result reason constant.
	 * @param object $request   Request DTO instance.
	 * @return void
	 */
	private function record_call( string $operation, string $status, string $reason, object $request ): void {
		$this->recorded_calls[] = [
			'attempt'   => $this->attempt_number,
			'operation' => $operation,
			'status'    => $status,
			'reason'    => $reason,
			'request'   => $request,
		];
	}
}
