<?php
/**
 * Unit tests for DidarAdapterInterface typed results, request DTOs, and MockDidarAdapter contract matrix (IMP-027).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Didar\Adapter\CreateDealRequest;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonRequest;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterInterface;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonRequest;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-027 result invariants, non-empty ID checks, call-order enforcement, and zero CRM persistence.
 */
final class MockDidarAdapterContractTest extends TestCase {

	/**
	 * Verifies FindPersonResult categories, non-empty ID checks, allowlisted reasons, and safe summary serialization.
	 */
	public function test_find_person_result_categories_and_non_empty_id_checks(): void {
		$none = FindPersonResult::none();
		$this->assertSame( FindPersonResult::STATUS_NONE, $none->status() );
		$this->assertTrue( $none->is_none() );
		$this->assertFalse( $none->is_one() );
		$this->assertFalse( $none->should_stop_and_release() );
		$this->assertNull( $none->person_id() );

		$one = FindPersonResult::one( '  person-123  ' );
		$this->assertSame( FindPersonResult::STATUS_ONE, $one->status() );
		$this->assertTrue( $one->is_one() );
		$this->assertSame( 'person-123', $one->person_id() );
		$this->assertFalse( $one->should_stop_and_release() );
		$safe_one = $one->to_safe_array();
		$this->assertSame(
			[
				'status'        => FindPersonResult::STATUS_ONE,
				'reason'        => DidarOutcomeReason::FOUND_ONE,
				'has_person_id' => true,
			],
			$safe_one
		);
		$this->assertArrayNotHasKey( 'person_id', $safe_one );

		$multiple = FindPersonResult::multiple();
		$this->assertTrue( $multiple->is_multiple() );
		$this->assertTrue( $multiple->should_stop_and_release() );
		$this->assertNull( $multiple->person_id() );

		$failure = FindPersonResult::failure( DidarOutcomeReason::AUTH_FAILED );
		$this->assertTrue( $failure->is_failure() );
		$this->assertSame( DidarOutcomeReason::AUTH_FAILED, $failure->reason() );
		$this->assertTrue( $failure->should_stop_and_release() );

		$unknown = FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT );
		$this->assertTrue( $unknown->is_unknown() );
		$this->assertSame( DidarOutcomeReason::TIMEOUT, $unknown->reason() );
		$this->assertTrue( $unknown->should_stop_and_release() );

		// Normalization helper maps null/empty/control-char IDs safely to failure(missing_id).
		foreach ( [ null, '', '   ', "id\nwithnewline" ] as $invalid_id ) {
			$normalized = FindPersonResult::from_single_id( $invalid_id );
			$this->assertTrue( $normalized->is_failure() );
			$this->assertSame( DidarOutcomeReason::MISSING_ID, $normalized->reason() );
			$this->assertNull( $normalized->person_id() );
		}
		$valid_normalized = FindPersonResult::from_single_id( ' p-99 ' );
		$this->assertTrue( $valid_normalized->is_one() );
		$this->assertSame( 'p-99', $valid_normalized->person_id() );

		// Explicit one() rejects empty IDs.
		try {
			FindPersonResult::one( '   ' );
			$this->fail( 'Expected DidarAdapterException for empty person_id.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_ID, $exception->error_code() );
		}

		// Non-allowlisted raw error text is rejected as an unsafe reason.
		$this->expectException( DidarAdapterException::class );
		FindPersonResult::failure( 'https://app.didar.me?apikey=secret' );
	}

	/**
	 * Verifies CreatePersonResult and CreateDealResult categories, non-empty ID checks, and safe serialization.
	 */
	public function test_create_person_and_create_deal_results_enforce_non_empty_ids_and_safe_reasons(): void {
		$person_created = CreatePersonResult::created( ' person-abc ' );
		$this->assertTrue( $person_created->is_created() );
		$this->assertSame( 'person-abc', $person_created->person_id() );
		$this->assertFalse( $person_created->should_stop_and_release() );

		$race = CreatePersonResult::duplicate_mobile_race();
		$this->assertTrue( $race->is_duplicate_mobile_race() );
		$this->assertFalse( $race->should_stop_and_release() );
		$this->assertNull( $race->person_id() );

		$person_missing_id = CreatePersonResult::missing_id();
		$this->assertTrue( $person_missing_id->is_failure() );
		$this->assertTrue( $person_missing_id->should_stop_and_release() );
		$this->assertSame( DidarOutcomeReason::MISSING_ID, $person_missing_id->reason() );

		$person_norm_empty = CreatePersonResult::from_response_id( '' );
		$this->assertTrue( $person_norm_empty->is_failure() );
		$this->assertSame( DidarOutcomeReason::MISSING_ID, $person_norm_empty->reason() );

		$deal_created = CreateDealResult::created( ' deal-xyz ' );
		$this->assertTrue( $deal_created->is_created() );
		$this->assertSame( 'deal-xyz', $deal_created->deal_id() );
		$this->assertFalse( $deal_created->should_release_commit_lease() );
		$this->assertArrayNotHasKey( 'deal_id', $deal_created->to_safe_array() );

		$deal_rejected = CreateDealResult::rejected();
		$this->assertTrue( $deal_rejected->is_rejected() );
		$this->assertTrue( $deal_rejected->should_release_commit_lease() );

		$deal_failure = CreateDealResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		$this->assertTrue( $deal_failure->is_failure() );
		$this->assertTrue( $deal_failure->should_release_commit_lease() );

		$deal_unknown = CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT );
		$this->assertTrue( $deal_unknown->is_unknown() );
		$this->assertTrue( $deal_unknown->should_release_commit_lease() );

		$deal_missing_id = CreateDealResult::from_response_id( "  \t " );
		$this->assertTrue( $deal_missing_id->is_failure() );
		$this->assertSame( DidarOutcomeReason::MISSING_ID, $deal_missing_id->reason() );
		$this->assertTrue( $deal_missing_id->should_release_commit_lease() );

		try {
			CreateDealResult::created( '' );
			$this->fail( 'Expected DidarAdapterException for empty deal_id.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_ID, $exception->error_code() );
		}
	}

	/**
	 * Verifies Request DTO payload contracts and prohibited-key omissions.
	 */
	public function test_request_dtos_enforce_contract_shape_and_omit_prohibited_fields(): void {
		$find_req = FindPersonRequest::from_mobile( ' +989120000001 ' );
		$this->assertSame( [ 'MobilePhone' => '+989120000001' ], $find_req->to_didar_payload() );

		$person_req = new CreatePersonRequest( 'سارا', 'محمدی', '+989120000001' );
		$this->assertSame(
			[
				'Contact' => [
					'Type'        => 'Person',
					'FirstName'   => 'سارا',
					'LastName'    => 'محمدی',
					'MobilePhone' => '+989120000001',
					'OwnerId'     => 'owner-1',
				],
			],
			$person_req->to_didar_payload( 'owner-1' )
		);

		$deal_req = new CreateDealRequest(
			'رزرو نوبت — سارا محمدی — ویزیت — ۱۴۰۵/۰۹/۱۲ ۱۰:۰۰',
			'person-1',
			[
				'Field_8783_0_23' => 'سارا',
				'Field_8783_0_24' => 'محمدی',
			]
		);
		$payload  = $deal_req->to_didar_payload( 'owner-1', 'pipeline-1', 'stage-1' );
		$this->assertArrayHasKey( 'Deal', $payload );
		$this->assertArrayNotHasKey( 'SourceId', $payload['Deal'] );
		$this->assertArrayNotHasKey( 'Description', $payload['Deal'] );
		$this->assertArrayNotHasKey( 'DealItems', $payload['Deal'] );
		$this->assertSame( 'person-1', $payload['Deal']['PersonId'] );

		// CreateDealRequest refuses empty PersonId.
		try {
			new CreateDealRequest( 'Title', '   ', [] );
			$this->fail( 'Expected DidarAdapterException for empty person_id in CreateDealRequest.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_REQUEST, $exception->error_code() );
		}

		// CreateDealRequest refuses prohibited keys inside Fields.
		try {
			new CreateDealRequest(
				'Title',
				'person-1',
				[ 'SourceId' => 'forbidden' ]
			);
			$this->fail( 'Expected DidarAdapterException for prohibited SourceId field.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_REQUEST, $exception->error_code() );
		}
	}

	/**
	 * Verifies every happy-path and fallback sequence in the MockDidarAdapter contract matrix.
	 */
	public function test_mock_adapter_contract_matrix_valid_sequences(): void {
		// Case 1: findPerson.one(id) -> reuse ID -> createDeal.created(id).
		$adapter = new MockDidarAdapter();
		$this->assertInstanceOf( DidarAdapterInterface::class, $adapter );
		$this->assertFalse( $adapter->has_persisted_state() );

		$adapter
			->queue_find_person_result( FindPersonResult::one( 'person-existing-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-1' ) );

		$find_res = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$this->assertTrue( $find_res->is_one() );
		$deal_res = $adapter->create_deal( new CreateDealRequest( 'Title', 'person-existing-1', [] ) );
		$this->assertTrue( $deal_res->is_created() );
		$this->assertSame( [ MockDidarAdapter::OP_FIND_PERSON, MockDidarAdapter::OP_CREATE_DEAL ], $adapter->call_sequence() );
		$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
		$this->assertFalse( $adapter->has_persisted_state() );

		// Case 2: findPerson.none -> createPerson.created(id) -> createDeal.created(id).
		$adapter->reset();
		$adapter
			->queue_find_person_result( FindPersonResult::none() )
			->queue_create_person_result( CreatePersonResult::created( 'person-new-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-2' ) );

		$this->assertTrue( $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+447911123456' ) )->is_none() );
		$this->assertTrue( $adapter->create_person( new CreatePersonRequest( 'Ali', 'Rezaei', '+447911123456' ) )->is_created() );
		$this->assertTrue( $adapter->create_deal( new CreateDealRequest( 'Title', 'person-new-1', [] ) )->is_created() );
		$this->assertSame(
			[
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_PERSON,
				MockDidarAdapter::OP_CREATE_DEAL,
			],
			$adapter->call_sequence()
		);

		// Case 3: E.164 findPerson.none -> local 09... fallback findPerson.none -> createPerson.duplicate_mobile_race -> fresh findPerson.one(id) -> createDeal.created(id).
		$adapter->reset();
		$adapter
			->queue_find_person_result(
				FindPersonResult::none(),
				FindPersonResult::none(),
				FindPersonResult::one( 'person-race-1' )
			)
			->queue_create_person_result( CreatePersonResult::duplicate_mobile_race() )
			->queue_create_deal_result( CreateDealResult::created( 'deal-3' ) );

		$this->assertTrue( $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000002' ) )->is_none() );
		$this->assertTrue( $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '09120000002' ) )->is_none() );
		$this->assertTrue( $adapter->create_person( new CreatePersonRequest( 'Sara', 'Karimi', '+989120000002' ) )->is_duplicate_mobile_race() );
		$fresh_res = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000002' ) );
		$this->assertTrue( $fresh_res->is_one() );
		$this->assertSame( 'person-race-1', $fresh_res->person_id() );
		$this->assertTrue( $adapter->create_deal( new CreateDealRequest( 'Title', 'person-race-1', [] ) )->is_created() );
		$this->assertSame(
			[
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_DEAL,
			],
			$adapter->call_sequence()
		);
	}

	/**
	 * Verifies stop/termination behavior for every failure, multiple, unknown, rejection, and missing-ID outcome.
	 */
	public function test_mock_adapter_contract_matrix_stop_and_no_replay_outcomes(): void {
		// findPerson multiple / failure / unknown -> stop, no createPerson or createDeal or replay.
		foreach ( [
			FindPersonResult::multiple(),
			FindPersonResult::failure( DidarOutcomeReason::HTTP_ERROR ),
			FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT ),
			FindPersonResult::missing_id(),
		] as $stop_find ) {
			$adapter = new MockDidarAdapter();
			$adapter->queue_find_person_result( $stop_find, FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( CreatePersonResult::created( 'unused' ) )
				->queue_create_deal_result( CreateDealResult::created( 'unused' ) );

			$res = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$this->assertTrue( $res->should_stop_and_release() );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
			$this->assert_subsequent_calls_rejected( $adapter );
		}

		// createPerson failure / unknown / missing_id -> stop, no Deal call or replay.
		foreach ( [
			CreatePersonResult::failure( DidarOutcomeReason::REQUEST_FAILED ),
			CreatePersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS ),
			CreatePersonResult::missing_id(),
		] as $stop_create_person ) {
			$adapter = new MockDidarAdapter();
			$adapter->queue_find_person_result( FindPersonResult::none(), FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( $stop_create_person, CreatePersonResult::created( 'unused' ) )
				->queue_create_deal_result( CreateDealResult::created( 'unused' ) );

			$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$res = $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) );
			$this->assertTrue( $res->should_stop_and_release() );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
			$this->assert_subsequent_calls_rejected( $adapter );
		}

		// createPerson.duplicate_mobile_race -> fresh lookup returning none/multiple/failure/unknown -> stop!
		foreach ( [
			FindPersonResult::none(),
			FindPersonResult::multiple(),
			FindPersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE ),
			FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT ),
		] as $post_race_stop ) {
			$adapter = new MockDidarAdapter();
			$adapter->queue_find_person_result( FindPersonResult::none(), $post_race_stop, FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( CreatePersonResult::duplicate_mobile_race(), CreatePersonResult::created( 'unused' ) )
				->queue_create_deal_result( CreateDealResult::created( 'unused' ) );

			$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) );
			$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
			$this->assert_subsequent_calls_rejected( $adapter );
		}

		// createDeal created / rejected / failure / unknown / missing_id -> stop, no replay.
		foreach ( [
			CreateDealResult::created( 'deal-done' ),
			CreateDealResult::rejected(),
			CreateDealResult::failure( DidarOutcomeReason::HTTP_ERROR ),
			CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT ),
			CreateDealResult::missing_id(),
		] as $deal_outcome ) {
			$adapter = new MockDidarAdapter();
			$adapter->queue_find_person_result( FindPersonResult::one( 'person-1' ), FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( CreatePersonResult::created( 'unused' ) )
				->queue_create_deal_result( $deal_outcome, CreateDealResult::created( 'unused' ) );

			$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$res = $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) );
			$this->assertSame( $deal_outcome->status(), $res->status() );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
			$this->assert_subsequent_calls_rejected( $adapter );
		}
	}

	/**
	 * Verifies MockDidarAdapter rejects out-of-order calls, PersonId mismatches, third lookups, and empty queues.
	 */
	public function test_mock_adapter_enforces_strict_call_order_and_person_id_matching(): void {
		// Calling create_person first is rejected before queue inspection.
		$adapter = new MockDidarAdapter();
		$this->assert_call_order_violation(
			static fn () => $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) )
		);

		// Calling create_deal first is rejected before queue inspection.
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) )
		);

		// Calling create_deal after findPerson.none is rejected.
		$adapter->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none(), FindPersonResult::none() );
		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) )
		);

		// Third consecutive find_person after two none results is rejected.
		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '09120000001' ) );
		$this->assert_call_order_violation(
			static fn () => $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) )
		);

		// Calling create_person after findPerson.one is rejected.
		$adapter->reset();
		$adapter->queue_find_person_result( FindPersonResult::one( 'person-expected' ) )
			->queue_create_person_result( CreatePersonResult::created( 'unused' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-1' ) );
		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$this->assert_call_order_violation(
			static fn () => $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) )
		);

		// Calling create_deal with a mismatched person_id is rejected and does not consume queue.
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title', 'person-wrong', [] ) )
		);
		$deal_ok = $adapter->create_deal( new CreateDealRequest( 'Title', 'person-expected', [] ) );
		$this->assertTrue( $deal_ok->is_created() );

		// Calling create_deal directly after duplicate_mobile_race (skipping fresh lookup) is rejected.
		$adapter->reset();
		$adapter->queue_find_person_result( FindPersonResult::none() )
			->queue_create_person_result( CreatePersonResult::duplicate_mobile_race() )
			->queue_create_deal_result( CreateDealResult::created( 'deal-1' ) );
		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) );
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) )
		);
		$this->assert_call_order_violation(
			static fn () => $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) )
		);

		// Empty queue on a valid call-order step throws mock_misconfigured.
		$empty_adapter = new MockDidarAdapter();
		try {
			$empty_adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
			$this->fail( 'Expected DidarAdapterException::mock_misconfigured.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_MOCK_MISCONFIGURED, $exception->error_code() );
		}
	}

	/**
	 * Verifies sequential multi-attempt retry mode starts only at find_person_by_mobile and never persists state.
	 */
	public function test_sequential_attempts_require_starting_at_find_person_and_preserve_zero_persistence(): void {
		$adapter = new MockDidarAdapter( true );
		$adapter
			->queue_find_person_result(
				FindPersonResult::one( 'person-1' ),
				FindPersonResult::one( 'person-1' )
			)
			->queue_create_deal_result(
				CreateDealResult::failure( DidarOutcomeReason::HTTP_ERROR ),
				CreateDealResult::created( 'deal-retry-ok' )
			);

		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$first_deal = $adapter->create_deal( new CreateDealRequest( 'Title 1', 'person-1', [] ) );
		$this->assertTrue( $first_deal->should_release_commit_lease() );

		// Even in sequential mode, a new attempt cannot jump straight to create_person or create_deal.
		$this->assert_call_order_violation(
			static fn () => $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) )
		);
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title 2', 'person-1', [] ) )
		);

		// Starting at find_person_by_mobile begins attempt 2 cleanly.
		$adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) );
		$second_deal = $adapter->create_deal( new CreateDealRequest( 'Title 2', 'person-1', [] ) );
		$this->assertTrue( $second_deal->is_created() );
		$this->assertSame( 4, $adapter->call_count() );
		$recorded = $adapter->recorded_calls();
		$this->assertSame( 1, $recorded[0]['attempt'] );
		$this->assertSame( 2, $recorded[2]['attempt'] );
		$this->assertFalse( $adapter->has_persisted_state() );
	}

	/**
	 * Asserts all three operations throw call_order_violation after sequence termination.
	 *
	 * @param MockDidarAdapter $adapter Terminated mock adapter.
	 * @return void
	 */
	private function assert_subsequent_calls_rejected( MockDidarAdapter $adapter ): void {
		$this->assert_call_order_violation(
			static fn () => $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120000001' ) )
		);
		$this->assert_call_order_violation(
			static fn () => $adapter->create_person( new CreatePersonRequest( 'Ali', 'Ahmadi', '+989120000001' ) )
		);
		$this->assert_call_order_violation(
			static fn () => $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) )
		);
	}

	/**
	 * Asserts the callable raises DidarAdapterException with CODE_CALL_ORDER_VIOLATION.
	 *
	 * @param callable $call Operation under test.
	 * @return void
	 */
	private function assert_call_order_violation( callable $call ): void {
		try {
			$call();
			$this->fail( 'Expected DidarAdapterException::call_order_violation.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_CALL_ORDER_VIOLATION, $exception->error_code() );
		}
	}
}
