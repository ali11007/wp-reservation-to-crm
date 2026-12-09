<?php
/**
 * Secret-safe parser and error normalizer for documented Didar JSON responses (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;

/**
 * Normalizes HTTP status codes, timeouts, malformed JSON, missing Response, and missing/empty IDs into typed results.
 */
final class DidarResponseParser {

	/**
	 * Parses a raw HTTP response for POST /api/contact/getbyphonenumber into FindPersonResult.
	 *
	 * @param DidarHttpResponse $response Raw HTTP transport response.
	 * @return FindPersonResult
	 */
	public static function parse_find_person( DidarHttpResponse $response ): FindPersonResult {
		if ( $response->is_timeout() ) {
			return FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT );
		}

		if ( $response->is_transport_error() ) {
			return FindPersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		$status_code = $response->status_code();
		if ( null === $status_code ) {
			return FindPersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		if ( ! $response->is_2xx() ) {
			$failure_reason = self::classify_non_2xx_reason( $status_code );
			if ( DidarOutcomeReason::TIMEOUT === $failure_reason ) {
				return FindPersonResult::unknown( DidarOutcomeReason::TIMEOUT );
			}

			return FindPersonResult::failure( $failure_reason );
		}

		$decoded = self::decode_json_object( $response->body() );
		if ( null === $decoded || ! array_key_exists( 'Response', $decoded ) || ! is_array( $decoded['Response'] ) ) {
			return FindPersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		$items = $decoded['Response'];
		if ( ! self::is_list_array( $items ) ) {
			return FindPersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		$count = count( $items );
		if ( 0 === $count ) {
			return FindPersonResult::none();
		}

		if ( $count > 1 ) {
			return FindPersonResult::multiple();
		}

		$first = $items[0];
		if ( ! is_array( $first ) ) {
			return FindPersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		if ( ! array_key_exists( 'Id', $first ) || ! is_string( $first['Id'] ) ) {
			return FindPersonResult::missing_id();
		}

		return FindPersonResult::from_single_id( $first['Id'] );
	}

	/**
	 * Parses a raw HTTP response for POST /api/contact/save into CreatePersonResult.
	 *
	 * @param DidarHttpResponse $response Raw HTTP transport response.
	 * @return CreatePersonResult
	 */
	public static function parse_create_person( DidarHttpResponse $response ): CreatePersonResult {
		if ( $response->is_timeout() ) {
			return CreatePersonResult::unknown( DidarOutcomeReason::TIMEOUT );
		}

		if ( $response->is_transport_error() ) {
			return CreatePersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		$status_code = $response->status_code();
		if ( null === $status_code ) {
			return CreatePersonResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		if ( ! $response->is_2xx() ) {
			$failure_reason = self::classify_non_2xx_reason( $status_code );
			if ( DidarOutcomeReason::TIMEOUT === $failure_reason ) {
				return CreatePersonResult::unknown( DidarOutcomeReason::TIMEOUT );
			}

			return CreatePersonResult::failure( $failure_reason );
		}

		$decoded = self::decode_json_object( $response->body() );
		if ( null === $decoded || ! array_key_exists( 'Response', $decoded ) || ! is_array( $decoded['Response'] ) ) {
			return CreatePersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		$entity = $decoded['Response'];
		if ( [] !== $entity && self::is_list_array( $entity ) ) {
			return CreatePersonResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		if ( ! array_key_exists( 'Id', $entity ) || ! is_string( $entity['Id'] ) ) {
			return CreatePersonResult::missing_id();
		}

		return CreatePersonResult::from_response_id( $entity['Id'] );
	}

	/**
	 * Parses a raw HTTP response for POST /api/deal/save_v2 into CreateDealResult.
	 *
	 * @param DidarHttpResponse $response Raw HTTP transport response.
	 * @return CreateDealResult
	 */
	public static function parse_create_deal( DidarHttpResponse $response ): CreateDealResult {
		if ( $response->is_timeout() ) {
			return CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT );
		}

		if ( $response->is_transport_error() ) {
			return CreateDealResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		$status_code = $response->status_code();
		if ( null === $status_code ) {
			return CreateDealResult::unknown( DidarOutcomeReason::TRANSPORT_AMBIGUOUS );
		}

		if ( ! $response->is_2xx() ) {
			if ( 400 === $status_code || 422 === $status_code ) {
				return CreateDealResult::rejected();
			}

			$failure_reason = self::classify_non_2xx_reason( $status_code );
			if ( DidarOutcomeReason::TIMEOUT === $failure_reason ) {
				return CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT );
			}

			return CreateDealResult::failure( $failure_reason );
		}

		$decoded = self::decode_json_object( $response->body() );
		if ( null === $decoded || ! array_key_exists( 'Response', $decoded ) || ! is_array( $decoded['Response'] ) ) {
			return CreateDealResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		$entity = $decoded['Response'];
		if ( [] !== $entity && self::is_list_array( $entity ) ) {
			return CreateDealResult::failure( DidarOutcomeReason::MALFORMED_RESPONSE );
		}

		if ( ! array_key_exists( 'Id', $entity ) || ! is_string( $entity['Id'] ) ) {
			return CreateDealResult::missing_id();
		}

		return CreateDealResult::from_response_id( $entity['Id'] );
	}

	/**
	 * Classifies non-2xx HTTP status codes into allowlisted safe reason tokens.
	 *
	 * @param int $status_code Non-2xx HTTP status code.
	 * @return string One of DidarOutcomeReason constants.
	 */
	private static function classify_non_2xx_reason( int $status_code ): string {
		if ( 401 === $status_code || 403 === $status_code ) {
			return DidarOutcomeReason::AUTH_FAILED;
		}

		if ( 408 === $status_code || 504 === $status_code ) {
			return DidarOutcomeReason::TIMEOUT;
		}

		return DidarOutcomeReason::HTTP_ERROR;
	}

	/**
	 * Decodes a JSON object body into an associative array, returning null on empty/malformed/non-object JSON.
	 *
	 * @param string $body Raw HTTP body.
	 * @return array<mixed>|null
	 */
	private static function decode_json_object( string $body ): ?array {
		$trimmed = trim( $body );
		if ( '' === $trimmed ) {
			return null;
		}

		$decoded = json_decode( $trimmed, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return null;
		}

		if ( [] !== $decoded && self::is_list_array( $decoded ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * PHP 7.4-compatible check whether an array has sequential 0..n-1 integer keys.
	 *
	 * @param array<mixed> $value Array to inspect.
	 * @return bool
	 */
	private static function is_list_array( array $value ): bool {
		if ( [] === $value ) {
			return true;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
