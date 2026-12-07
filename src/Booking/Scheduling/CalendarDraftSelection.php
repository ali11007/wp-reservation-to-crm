<?php
/**
 * Canonical validator and JSON codec for private calendar draft selection_json payloads (CAL / IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use JsonException;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimeException;

/**
 * Validates, deduplicates, sorts, and encodes/decodes canonical grid slot selection arrays with zero customer/hold data.
 */
final class CalendarDraftSelection {

	/**
	 * Exact allowlisted keys permitted on each draft selection entry.
	 *
	 * @var string[]
	 */
	private const ALLOWED_ENTRY_KEYS = [
		'local_date',
		'local_time',
		'enabled',
	];

	/**
	 * Validates, normalizes, deterministically sorts, and encodes a draft selection array.
	 *
	 * @param array<int, mixed> $entries Raw selection entries.
	 * @return array{
	 *     entries:array<int, array{local_date:string,local_time:string,enabled:bool}>,
	 *     json:string
	 * }
	 * @throws CalendarDraftException When entry structure, dates/times, types, duplicates, or extra keys are invalid.
	 */
	public static function normalize_and_encode( array $entries ): array {
		$normalized = self::normalize( $entries );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $normalized ) : json_encode( $normalized );
		if ( ! is_string( $json ) ) {
			throw CalendarDraftException::invalid_input( 'Unable to encode calendar draft selection JSON.' );
		}

		return [
			'entries' => $normalized,
			'json'    => $json,
		];
	}

	/**
	 * Validates, deduplicates, and deterministically sorts selection entries without extra customer or hold keys.
	 *
	 * @param array<int, mixed> $entries Raw selection entries.
	 * @return array<int, array{local_date:string,local_time:string,enabled:bool}>
	 * @throws CalendarDraftException When entry structure, dates/times, types, duplicates, or extra keys are invalid.
	 */
	public static function normalize( array $entries ): array {
		$by_coord = [];

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				throw CalendarDraftException::invalid_input( 'Each draft selection entry must be an object/associative array.' );
			}

			$extra_keys = array_diff( array_keys( $entry ), self::ALLOWED_ENTRY_KEYS );
			if ( [] !== $extra_keys ) {
				throw CalendarDraftException::invalid_input( 'Draft selection entries may only contain local_date, local_time, and enabled fields.' );
			}

			if ( ! isset( $entry['local_date'], $entry['local_time'] ) ) {
				throw CalendarDraftException::invalid_input( 'Each draft selection entry must provide local_date and local_time.' );
			}

			if ( ! is_string( $entry['local_date'] ) || ! is_string( $entry['local_time'] ) ) {
				throw CalendarDraftException::invalid_input( 'Draft selection local_date and local_time values must be strings.' );
			}

			try {
				$norm_date = LocalDateTimeProjector::parse_local_date( trim( $entry['local_date'] ) )['formatted'];
				$norm_hm   = LocalDateTimeProjector::parse_local_time( trim( $entry['local_time'] ), true )['formatted_hm'];
			} catch ( TimeException $exception ) {
				unset( $exception );
				throw CalendarDraftException::invalid_input( 'Draft selection contains an invalid local_date or local_time format.' );
			}

			if ( array_key_exists( 'enabled', $entry ) ) {
				if ( ! is_bool( $entry['enabled'] ) ) {
					throw CalendarDraftException::invalid_input( 'Draft selection enabled flag must be a boolean.' );
				}
				$enabled = $entry['enabled'];
			} else {
				$enabled = true;
			}

			$coord = $norm_date . '|' . $norm_hm;
			if ( isset( $by_coord[ $coord ] ) && $by_coord[ $coord ]['enabled'] !== $enabled ) {
				throw CalendarDraftException::invalid_input( 'Duplicate draft slot position specifies conflicting enabled states.' );
			}

			$by_coord[ $coord ] = [
				'local_date' => $norm_date,
				'local_time' => $norm_hm,
				'enabled'    => $enabled,
			];
		}

		ksort( $by_coord, SORT_STRING );

		return array_values( $by_coord );
	}

	/**
	 * Decodes and validates a persisted selection_json payload.
	 *
	 * @param string $json Persisted JSON string.
	 * @return array<int, array{local_date:string,local_time:string,enabled:bool}>
	 * @throws CalendarDraftException When persisted JSON is malformed or violates selection invariants.
	 */
	public static function decode_json( string $json ): array {
		try {
			$decoded = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			unset( $exception );
			throw CalendarDraftException::invalid_input( 'Persisted draft selection_json is not valid JSON.' );
		}

		if ( ! is_array( $decoded ) ) {
			throw CalendarDraftException::invalid_input( 'Persisted draft selection_json must decode to an array.' );
		}

		return self::normalize( $decoded );
	}
}
