<?php
/**
 * Unit tests for NormalizedMobile and PersonResolutionService against the full MockDidarAdapter matrix (IMP-029).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Didar\Adapter\CreateDealRequest;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use MahanClinic\Booking\Didar\Person\NormalizedMobile;
use MahanClinic\Booking\Didar\Person\PersonResolutionResult;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies BR-013, BR-026, FR-011, mobile normalization, Iranian-only fallback, duplicate-race fresh lookup, and safe stops.
 */
final class PersonResolutionPolicyTest extends TestCase {

	/**
	 * Verifies E.164 normalization, Persian/Arabic digit shaping, Iranian 09xxxxxxxxx fallback derivation, and invalid rejection.
	 */
	public function test_mobile_normalization_and_iranian_local_fallback_rules(): void {
		// Iranian E.164 with separators -> canonical E.164 + 09xxxxxxxxx fallback.
		$ir_e164 = NormalizedMobile::from_input( ' +98 912-123-4567 ' );
		$this->assertSame( '+989121234567', $ir_e164->e164() );
		$this->assertSame( '09121234567', $ir_e164->iranian_local_format() );
		$this->assertTrue( $ir_e164->has_iranian_local_fallback() );

		// Persian digits local 09... -> canonical E.164 + 09xxxxxxxxx fallback.
		$ir_persian = NormalizedMobile::from_input( '۰۹۱۲ ۱۲۳ ۴۵۶۷' );
		$this->assertSame( '+989121234567', $ir_persian->e164() );
		$this->assertSame( '09121234567', $ir_persian->iranian_local_format() );

		// Arabic-Indic digits with 0098 international prefix.
		$ir_arabic_00 = NormalizedMobile::from_input( '٠٠٩٨٩٣٥٠٠٠١١٢٢' );
		$this->assertSame( '+989350001122', $ir_arabic_00->e164() );
		$this->assertSame( '09350001122', $ir_arabic_00->iranian_local_format() );

		// Non-09 Iranian landline E.164 -> no 09xxxxxxxxx fallback.
		$ir_landline = NormalizedMobile::from_input( '+982188776655' );
		$this->assertSame( '+982188776655', $ir_landline->e164() );
		$this->assertNull( $ir_landline->iranian_local_format() );
		$this->assertFalse( $ir_landline->has_iranian_local_fallback() );

		// Non-Iranian E.164 -> no Iranian local fallback.
		$uk = NormalizedMobile::from_input( '+44 (7911) 123456' );
		$this->assertSame( '+447911123456', $uk->e164() );
		$this->assertNull( $uk->iranian_local_format() );

		$us_00 = NormalizedMobile::from_input( '0014155552671' );
		$this->assertSame( '+14155552671', $us_00->e164() );
		$this->assertNull( $us_00->iranian_local_format() );

		// Invalid inputs throw invalid_request before any CRM lookup.
		$invalid_inputs = [
			'',
			'   ',
			'abc1234567',
			'+09121234567',
			'+9809121234567',
			'+1234567',
			'+1234567890123456',
			'0912123',
			'9121234567',
			"+989121234567\n",
		];

		foreach ( $invalid_inputs as $raw ) {
			try {
				NormalizedMobile::from_input( $raw );
				$this->fail( 'Expected DidarAdapterException for invalid mobile: ' . $raw );
			} catch ( DidarAdapterException $exception ) {
				$this->assertSame( DidarAdapterException::CODE_INVALID_REQUEST, $exception->error_code() );
			}
		}
	}

	/**
	 * Verifies Iranian +98 Person resolution matrix: E.164 hit, local 09... fallback hit, create hit, and Deal continuation.
	 */
	public function test_iranian_person_resolution_happy_paths(): void {
		// 1. E.164 lookup finds exactly one Person -> reuse immediately, no fallback, no create.
		$adapter = new MockDidarAdapter();
		$adapter
			->queue_find_person_result( FindPersonResult::one( 'person-e164-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-1' ) );

		$resolver = new PersonResolutionService( $adapter );
		$res1     = $resolver->resolve( 'سارا', 'احمدی', '۰۹۱۲۱۲۳۴۵۶۷' );

		$this->assertTrue( $res1->is_resolved() );
		$this->assertFalse( $res1->should_release_commit_lease() );
		$this->assertSame( PersonResolutionResult::OUTCOME_REUSED_EXISTING, $res1->outcome() );
		$this->assertSame( 'person-e164-1', $res1->require_person_id() );
		$this->assertSame( 1, $res1->lookup_count() );
		$this->assertFalse( $res1->used_local_fallback() );
		$this->assertFalse( $res1->used_duplicate_race_lookup() );
		$this->assertSame( [ MockDidarAdapter::OP_FIND_PERSON ], $adapter->call_sequence() );
		$this->assertSame( '+989121234567', $adapter->recorded_calls()[0]['request']->mobile_phone() );

		// Deal creation proceeds with the resolved Person ID.
		$deal1 = $adapter->create_deal( new CreateDealRequest( 'Title', $res1->require_person_id(), [] ) );
		$this->assertTrue( $deal1->is_created() );

		// 2. E.164 lookup returns none -> local 09xxxxxxxxx fallback finds exactly one Person -> reuse without create.
		$adapter->reset();
		$adapter
			->queue_find_person_result(
				FindPersonResult::none(),
				FindPersonResult::one( 'person-local-2' )
			)
			->queue_create_deal_result( CreateDealResult::created( 'deal-2' ) );

		$res2 = $resolver->resolve( 'سارا', 'احمدی', '+989121234567' );
		$this->assertTrue( $res2->is_resolved() );
		$this->assertSame( PersonResolutionResult::OUTCOME_REUSED_EXISTING, $res2->outcome() );
		$this->assertSame( 'person-local-2', $res2->require_person_id() );
		$this->assertSame( 2, $res2->lookup_count() );
		$this->assertTrue( $res2->used_local_fallback() );
		$this->assertSame(
			[ MockDidarAdapter::OP_FIND_PERSON, MockDidarAdapter::OP_FIND_PERSON ],
			$adapter->call_sequence()
		);
		$this->assertSame( '+989121234567', $adapter->recorded_calls()[0]['request']->mobile_phone() );
		$this->assertSame( '09121234567', $adapter->recorded_calls()[1]['request']->mobile_phone() );

		$deal2 = $adapter->create_deal( new CreateDealRequest( 'Title', $res2->require_person_id(), [] ) );
		$this->assertTrue( $deal2->is_created() );

		// 3. E.164 none -> local 09... none -> createPerson succeeds with normalized E.164 mobile.
		$adapter->reset();
		$adapter
			->queue_find_person_result(
				FindPersonResult::none(),
				FindPersonResult::none()
			)
			->queue_create_person_result( CreatePersonResult::created( 'person-new-3' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-3' ) );

		$res3 = $resolver->resolve( 'علی', 'رضایی', '09121234567', 'owner-1' );
		$this->assertTrue( $res3->is_resolved() );
		$this->assertSame( PersonResolutionResult::OUTCOME_CREATED_NEW, $res3->outcome() );
		$this->assertSame( 'person-new-3', $res3->require_person_id() );
		$this->assertSame( 2, $res3->lookup_count() );
		$this->assertTrue( $res3->used_local_fallback() );
		$this->assertSame(
			[
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_PERSON,
			],
			$adapter->call_sequence()
		);
		$this->assertSame( '+989121234567', $adapter->recorded_calls()[2]['request']->mobile_phone() );
		$this->assertSame( 'owner-1', $adapter->recorded_calls()[2]['request']->owner_id() );

		$deal3 = $adapter->create_deal( new CreateDealRequest( 'Title', $res3->require_person_id(), [] ) );
		$this->assertTrue( $deal3->is_created() );
	}

	/**
	 * Verifies non-Iranian input skips the 09xxxxxxxxx fallback lookup and proceeds straight to Create Person after E.164 none.
	 */
	public function test_non_iranian_mobile_never_performs_iranian_local_fallback(): void {
		$adapter = new MockDidarAdapter();
		$adapter
			->queue_find_person_result( FindPersonResult::none() )
			->queue_create_person_result( CreatePersonResult::created( 'person-uk-1' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-uk-1' ) );

		$resolver = new PersonResolutionService( $adapter );
		$res      = $resolver->resolve( 'John', 'Doe', '+44 7911 123456' );

		$this->assertTrue( $res->is_resolved() );
		$this->assertSame( 'person-uk-1', $res->require_person_id() );
		$this->assertSame( 1, $res->lookup_count() );
		$this->assertFalse( $res->used_local_fallback() );
		$this->assertSame(
			[ MockDidarAdapter::OP_FIND_PERSON, MockDidarAdapter::OP_CREATE_PERSON ],
			$adapter->call_sequence()
		);
		$this->assertSame( '+447911123456', $adapter->recorded_calls()[0]['request']->mobile_phone() );
		$this->assertSame( '+447911123456', $adapter->recorded_calls()[1]['request']->mobile_phone() );

		$this->assertTrue(
			$adapter->create_deal( new CreateDealRequest( 'Title', $res->require_person_id(), [] ) )->is_created()
		);
	}

	/**
	 * Verifies duplicate_mobile_race performs only the allowed single fresh lookup and resolves only on exact-one result.
	 */
	public function test_duplicate_mobile_race_fresh_lookup_policy(): void {
		// Race followed by exact-one fresh lookup -> resolved.
		$adapter = new MockDidarAdapter();
		$adapter
			->queue_find_person_result(
				FindPersonResult::none(),
				FindPersonResult::none(),
				FindPersonResult::one( 'person-race-winner' )
			)
			->queue_create_person_result( CreatePersonResult::duplicate_mobile_race() )
			->queue_create_deal_result( CreateDealResult::created( 'deal-race-1' ) );

		$resolver = new PersonResolutionService( $adapter );
		$res_ok   = $resolver->resolve( 'مریم', 'کریمی', '+989120001122' );

		$this->assertTrue( $res_ok->is_resolved() );
		$this->assertSame( PersonResolutionResult::OUTCOME_RESOLVED_AFTER_RACE, $res_ok->outcome() );
		$this->assertSame( 'person-race-winner', $res_ok->require_person_id() );
		$this->assertSame( 3, $res_ok->lookup_count() );
		$this->assertTrue( $res_ok->used_local_fallback() );
		$this->assertTrue( $res_ok->used_duplicate_race_lookup() );
		$this->assertSame(
			[
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
				MockDidarAdapter::OP_CREATE_PERSON,
				MockDidarAdapter::OP_FIND_PERSON,
			],
			$adapter->call_sequence()
		);
		$this->assertSame( '+989120001122', $adapter->recorded_calls()[3]['request']->mobile_phone() );
		$this->assertTrue(
			$adapter->create_deal( new CreateDealRequest( 'Title', $res_ok->require_person_id(), [] ) )->is_created()
		);

		// Race followed by none / multiple / failure / unknown / missing_id -> MUST stop safely with no replay.
		foreach ( [
			FindPersonResult::none(),
			FindPersonResult::multiple(),
			FindPersonResult::failure( DidarOutcomeReason::HTTP_ERROR ),
			FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT ),
			FindPersonResult::missing_id(),
		] as $fresh_outcome ) {
			$adapter->reset();
			$adapter
				->queue_find_person_result(
					FindPersonResult::none(),
					FindPersonResult::none(),
					$fresh_outcome
				)
				->queue_create_person_result( CreatePersonResult::duplicate_mobile_race() );

			$res_stop = $resolver->resolve( 'مریم', 'کریمی', '+989120001122' );
			$this->assertFalse( $res_stop->is_resolved() );
			$this->assertTrue( $res_stop->should_release_commit_lease() );
			$this->assertNull( $res_stop->person_id() );
			$this->assertTrue( $res_stop->used_duplicate_race_lookup() );
			$this->assertSame( 3, $res_stop->lookup_count() );
			$this->assertSame( $fresh_outcome->reason(), $res_stop->reason() );
			$this->assertSame( MockDidarAdapter::PHASE_TERMINATED, $adapter->current_phase() );
		}
	}

	/**
	 * Verifies every stop condition (multiple/failure/unknown/missing_id on primary lookup, fallback lookup, or create) prevents Deal creation.
	 */
	public function test_safe_stops_release_via_caller_and_prevent_deal_creation(): void {
		$stop_find_results = [
			FindPersonResult::multiple(),
			FindPersonResult::failure( DidarOutcomeReason::AUTH_FAILED ),
			FindPersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE ),
			FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT ),
			FindPersonResult::missing_id(),
		];

		// 1. Primary E.164 lookup stops immediately (no local fallback, no createPerson).
		foreach ( $stop_find_results as $stop_result ) {
			$adapter = new MockDidarAdapter();
			$adapter
				->queue_find_person_result( $stop_result, FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( CreatePersonResult::created( 'unused' ) );

			$resolver = new PersonResolutionService( $adapter );
			$res      = $resolver->resolve( 'Ali', 'Ahmadi', '+989120001122' );

			$this->assertFalse( $res->is_resolved() );
			$this->assertTrue( $res->should_release_commit_lease() );
			$this->assertNull( $res->person_id() );
			$this->assertSame( $stop_result->reason(), $res->reason() );
			$this->assertSame( 1, $res->lookup_count() );
			$this->assertFalse( $res->used_local_fallback() );
			$this->assertSame( [ MockDidarAdapter::OP_FIND_PERSON ], $adapter->call_sequence() );
			$this->assert_require_person_id_throws( $res );
		}

		// 2. Fallback 09xxxxxxxxx lookup stops before createPerson.
		foreach ( $stop_find_results as $stop_result ) {
			$adapter = new MockDidarAdapter();
			$adapter
				->queue_find_person_result( FindPersonResult::none(), $stop_result )
				->queue_create_person_result( CreatePersonResult::created( 'unused' ) );

			$resolver = new PersonResolutionService( $adapter );
			$res      = $resolver->resolve( 'Ali', 'Ahmadi', '+989120001122' );

			$this->assertFalse( $res->is_resolved() );
			$this->assertTrue( $res->should_release_commit_lease() );
			$this->assertSame( 2, $res->lookup_count() );
			$this->assertTrue( $res->used_local_fallback() );
			$this->assertSame(
				[ MockDidarAdapter::OP_FIND_PERSON, MockDidarAdapter::OP_FIND_PERSON ],
				$adapter->call_sequence()
			);
			$this->assert_require_person_id_throws( $res );
		}

		// 3. CreatePerson failure / unknown / missing_id stops without fresh lookup or Deal call.
		foreach ( [
			CreatePersonResult::failure( DidarOutcomeReason::HTTP_ERROR ),
			CreatePersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS ),
			CreatePersonResult::missing_id(),
		] as $stop_create ) {
			$adapter = new MockDidarAdapter();
			$adapter
				->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none(), FindPersonResult::one( 'unused' ) )
				->queue_create_person_result( $stop_create );

			$resolver = new PersonResolutionService( $adapter );
			$res      = $resolver->resolve( 'Ali', 'Ahmadi', '+989120001122' );

			$this->assertFalse( $res->is_resolved() );
			$this->assertTrue( $res->should_release_commit_lease() );
			$this->assertSame( $stop_create->reason(), $res->reason() );
			$this->assertFalse( $res->used_duplicate_race_lookup() );
			$this->assertSame(
				[
					MockDidarAdapter::OP_FIND_PERSON,
					MockDidarAdapter::OP_FIND_PERSON,
					MockDidarAdapter::OP_CREATE_PERSON,
				],
				$adapter->call_sequence()
			);
			$this->assert_require_person_id_throws( $res );

			// Safe summary never exposes person_id or customer data.
			$safe = $res->to_safe_array();
			$this->assertFalse( $safe['has_person_id'] );
			$this->assertArrayNotHasKey( 'person_id', $safe );
		}
	}

	/**
	 * Asserts require_person_id() throws DidarAdapterException on a stopped result.
	 *
	 * @param PersonResolutionResult $result Stopped resolution result.
	 * @return void
	 */
	private function assert_require_person_id_throws( PersonResolutionResult $result ): void {
		try {
			$result->require_person_id();
			$this->fail( 'Expected DidarAdapterException when requiring Person ID from stopped result.' );
		} catch ( DidarAdapterException $exception ) {
			$this->assertSame( DidarAdapterException::CODE_INVALID_ID, $exception->error_code() );
		}
	}
}
