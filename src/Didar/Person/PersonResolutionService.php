<?php
/**
 * Didar Person resolution policy orchestrating E.164 lookup, Iranian local fallback, create, race lookup, and safe stops (IMP-029).
 *
 * @package MahanClinic\Booking\Didar\Person
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Person;

use MahanClinic\Booking\Didar\Adapter\CreatePersonRequest;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterInterface;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonRequest;

/**
 * Enforces BR-013, BR-026, and FR-011 so Deal creation cannot run without a validated Person ID.
 */
final class PersonResolutionService {

	/**
	 * Didar CRM adapter boundary (MockDidarAdapter in tests, HttpDidarAdapter in production).
	 *
	 * @var DidarAdapterInterface
	 */
	private DidarAdapterInterface $adapter;

	/**
	 * Constructor.
	 *
	 * @param DidarAdapterInterface $adapter Didar adapter instance.
	 */
	public function __construct( DidarAdapterInterface $adapter ) {
		$this->adapter = $adapter;
	}

	/**
	 * Resolves a Didar Person ID following the exact documented lookup/create/duplicate-race sequence.
	 *
	 * Sequence:
	 * 1. Lookup normalized E.164 mobile; reuse exact-one ID, or stop on multiple/failure/unknown.
	 * 2. On zero result for Iranian +989xxxxxxxxx only, lookup local 09xxxxxxxxx; reuse exact-one ID, or stop on multiple/failure/unknown.
	 * 3. On zero result, create Person with normalized E.164 mobile; continue on created ID, or stop on failure/unknown/no ID.
	 * 4. On duplicate_mobile_race after create, perform exactly one fresh E.164 lookup and continue ONLY on exact-one ID.
	 *
	 * @param string      $first_name   Customer first name.
	 * @param string      $last_name    Customer last name.
	 * @param string      $mobile_input Raw or normalized mobile number.
	 * @param string|null $owner_id     Optional Didar owner runtime ID override.
	 * @return PersonResolutionResult
	 */
	public function resolve(
		string $first_name,
		string $last_name,
		string $mobile_input,
		?string $owner_id = null
	): PersonResolutionResult {
		$normalized_mobile = NormalizedMobile::from_input( $mobile_input );
		$create_request    = new CreatePersonRequest(
			$first_name,
			$last_name,
			$normalized_mobile->e164(),
			$owner_id
		);

		// Step 1: Primary E.164 lookup.
		$lookup_count = 1;
		$e164_result  = $this->adapter->find_person_by_mobile(
			FindPersonRequest::from_mobile( $normalized_mobile->e164() )
		);

		if ( $e164_result->is_one() ) {
			$person_id = $e164_result->person_id();
			if ( null === $person_id || '' === trim( $person_id ) ) {
				return PersonResolutionResult::stopped( DidarOutcomeReason::MISSING_ID, $lookup_count, false, false );
			}

			return PersonResolutionResult::resolved_existing( $person_id, $lookup_count, false );
		}

		if ( ! $e164_result->is_none() ) {
			return PersonResolutionResult::stopped( $e164_result->reason(), $lookup_count, false, false );
		}

		// Step 2: Iranian 09xxxxxxxxx fallback lookup ONLY after E.164 zero result.
		$used_local_fallback = false;
		$local_format        = $normalized_mobile->iranian_local_format();
		if ( null !== $local_format ) {
			$used_local_fallback = true;
			++$lookup_count;
			$local_result = $this->adapter->find_person_by_mobile(
				FindPersonRequest::from_mobile( $local_format )
			);

			if ( $local_result->is_one() ) {
				$person_id = $local_result->person_id();
				if ( null === $person_id || '' === trim( $person_id ) ) {
					return PersonResolutionResult::stopped( DidarOutcomeReason::MISSING_ID, $lookup_count, true, false );
				}

				return PersonResolutionResult::resolved_existing( $person_id, $lookup_count, true );
			}

			if ( ! $local_result->is_none() ) {
				return PersonResolutionResult::stopped( $local_result->reason(), $lookup_count, true, false );
			}
		}

		// Step 3: Create Person with normalized E.164 mobile.
		$create_result = $this->adapter->create_person( $create_request );
		if ( $create_result->is_created() ) {
			$person_id = $create_result->person_id();
			if ( null === $person_id || '' === trim( $person_id ) ) {
				return PersonResolutionResult::stopped( DidarOutcomeReason::MISSING_ID, $lookup_count, $used_local_fallback, false );
			}

			return PersonResolutionResult::created_new( $person_id, $lookup_count, $used_local_fallback );
		}

		if ( ! $create_result->is_duplicate_mobile_race() ) {
			return PersonResolutionResult::stopped( $create_result->reason(), $lookup_count, $used_local_fallback, false );
		}

		// Step 4: Exactly one fresh E.164 lookup after duplicate_mobile_race; continue only on exact-one result.
		++$lookup_count;
		$race_lookup = $this->adapter->find_person_by_mobile(
			FindPersonRequest::from_mobile( $normalized_mobile->e164() )
		);

		if ( $race_lookup->is_one() ) {
			$person_id = $race_lookup->person_id();
			if ( null === $person_id || '' === trim( $person_id ) ) {
				return PersonResolutionResult::stopped( DidarOutcomeReason::MISSING_ID, $lookup_count, $used_local_fallback, true );
			}

			return PersonResolutionResult::resolved_after_duplicate_race( $person_id, $lookup_count, $used_local_fallback );
		}

		return PersonResolutionResult::stopped( $race_lookup->reason(), $lookup_count, $used_local_fallback, true );
	}
}
