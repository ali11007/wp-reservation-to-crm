<?php
/**
 * Allowlisted safe reason codes for Didar adapter results (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Restricts adapter result reasons to fixed machine tokens so raw Didar errors, responses, or query keys cannot leak.
 */
final class DidarOutcomeReason {

	/**
	 * Person lookup matched zero records.
	 *
	 * @var string
	 */
	public const NONE = 'none';

	/**
	 * Person lookup matched exactly one record with non-empty ID.
	 *
	 * @var string
	 */
	public const FOUND_ONE = 'found_one';

	/**
	 * Person lookup matched multiple records.
	 *
	 * @var string
	 */
	public const MULTIPLE_MATCHES = 'multiple_matches';

	/**
	 * Person or Deal record created with non-empty ID.
	 *
	 * @var string
	 */
	public const CREATED = 'created';

	/**
	 * Person creation hit a duplicate-mobile race after prior zero-result lookup.
	 *
	 * @var string
	 */
	public const DUPLICATE_MOBILE_RACE = 'duplicate_mobile_race';

	/**
	 * Didar rejected the request (validation/business rejection without ambiguous transport).
	 *
	 * @var string
	 */
	public const REJECTED = 'rejected';

	/**
	 * Response lacked a required non-empty Response.Id.
	 *
	 * @var string
	 */
	public const MISSING_ID = 'missing_id';

	/**
	 * Response JSON or expected Response structure was malformed/missing.
	 *
	 * @var string
	 */
	public const MALFORMED_RESPONSE = 'malformed_response';

	/**
	 * Didar returned an authentication failure (e.g. HTTP 401) without exposing API key.
	 *
	 * @var string
	 */
	public const AUTH_FAILED = 'auth_failed';

	/**
	 * Didar returned a non-2xx HTTP status or API error envelope.
	 *
	 * @var string
	 */
	public const HTTP_ERROR = 'http_error';

	/**
	 * General definite request failure prior to valid confirmation.
	 *
	 * @var string
	 */
	public const REQUEST_FAILED = 'request_failed';

	/**
	 * Operation reached the configured 15-second timeout with unresolved external state.
	 *
	 * @var string
	 */
	public const TIMEOUT = 'timeout';

	/**
	 * Transport or external outcome was ambiguous / unresolved.
	 *
	 * @var string
	 */
	public const TRANSPORT_AMBIGUOUS = 'transport_ambiguous';

	/**
	 * Complete allowlist of approved normalized reason codes.
	 *
	 * @var string[]
	 */
	private const ALLOWED = [
		self::NONE,
		self::FOUND_ONE,
		self::MULTIPLE_MATCHES,
		self::CREATED,
		self::DUPLICATE_MOBILE_RACE,
		self::REJECTED,
		self::MISSING_ID,
		self::MALFORMED_RESPONSE,
		self::AUTH_FAILED,
		self::HTTP_ERROR,
		self::REQUEST_FAILED,
		self::TIMEOUT,
		self::TRANSPORT_AMBIGUOUS,
	];

	/**
	 * Failure-category reasons allowed for definite failures.
	 *
	 * @var string[]
	 */
	private const FAILURE_REASONS = [
		self::REJECTED,
		self::MISSING_ID,
		self::MALFORMED_RESPONSE,
		self::AUTH_FAILED,
		self::HTTP_ERROR,
		self::REQUEST_FAILED,
	];

	/**
	 * Ambiguous/unknown-category reasons allowed for unknown outcomes.
	 *
	 * @var string[]
	 */
	private const UNKNOWN_REASONS = [
		self::TIMEOUT,
		self::TRANSPORT_AMBIGUOUS,
	];

	/**
	 * Validates that a reason token belongs to the fixed allowlist.
	 *
	 * @param string $reason Candidate reason code.
	 * @return string Normalized reason token.
	 * @throws DidarAdapterException When the reason is not allowlisted.
	 */
	public static function assert_allowed( string $reason ): string {
		$trimmed = trim( $reason );
		if ( ! in_array( $trimmed, self::ALLOWED, true ) ) {
			throw DidarAdapterException::invalid_reason();
		}

		return $trimmed;
	}

	/**
	 * Validates that a reason token is an approved definite-failure reason.
	 *
	 * @param string $reason Candidate failure reason.
	 * @return string Normalized failure reason token.
	 * @throws DidarAdapterException When the reason is not an approved failure reason.
	 */
	public static function assert_failure_reason( string $reason ): string {
		$trimmed = trim( $reason );
		if ( ! in_array( $trimmed, self::FAILURE_REASONS, true ) ) {
			throw DidarAdapterException::invalid_reason();
		}

		return $trimmed;
	}

	/**
	 * Validates that a reason token is an approved unknown/ambiguous reason.
	 *
	 * @param string $reason Candidate unknown reason.
	 * @return string Normalized unknown reason token.
	 * @throws DidarAdapterException When the reason is not an approved unknown reason.
	 */
	public static function assert_unknown_reason( string $reason ): string {
		$trimmed = trim( $reason );
		if ( ! in_array( $trimmed, self::UNKNOWN_REASONS, true ) ) {
			throw DidarAdapterException::invalid_reason();
		}

		return $trimmed;
	}

	/**
	 * Returns all allowlisted reason tokens.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return self::ALLOWED;
	}
}
