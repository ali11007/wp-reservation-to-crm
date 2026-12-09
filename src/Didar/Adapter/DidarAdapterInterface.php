<?php
/**
 * Server-side Didar CRM adapter boundary interface (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Isolates Didar Person lookup/creation and Deal creation behind typed/safe result categories.
 */
interface DidarAdapterInterface {

	/**
	 * Looks up a Person by mobile phone (POST /api/contact/getbyphonenumber).
	 *
	 * @param FindPersonRequest $request Lookup mobile phone request.
	 * @return FindPersonResult Typed none/one/multiple/failure/unknown outcome.
	 */
	public function find_person_by_mobile( FindPersonRequest $request ): FindPersonResult;

	/**
	 * Creates a Person (POST /api/contact/save) after zero-result lookup.
	 *
	 * @param CreatePersonRequest $request Validated Person payload request.
	 * @return CreatePersonResult Typed created/duplicate_mobile_race/failure/unknown outcome.
	 */
	public function create_person( CreatePersonRequest $request ): CreatePersonResult;

	/**
	 * Creates a Deal (POST /api/deal/save_v2) linked to an existing non-empty Person ID.
	 *
	 * @param CreateDealRequest $request Validated Deal payload request.
	 * @return CreateDealResult Typed created/rejected/failure/unknown outcome.
	 */
	public function create_deal( CreateDealRequest $request ): CreateDealResult;
}
