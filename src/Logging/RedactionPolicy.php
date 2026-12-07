<?php
/**
 * Redaction policy for incident logs, diagnostics, and safe error boundaries.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use Throwable;

/**
 * Enforces SEC-005, SEC-008, and BR-031 by stripping secrets, URL queries, raw CRM payloads/errors, and customer PII.
 */
final class RedactionPolicy {

	/**
	 * Redacted placeholder string for scrubbed inline secrets.
	 *
	 * @var string
	 */
	public const REDACTED_VALUE = '[REDACTED]';

	/**
	 * Redacted placeholder for URL query strings.
	 *
	 * @var string
	 */
	public const REDACTED_QUERY = '[REDACTED_QUERY]';

	/**
	 * Redacted placeholder for mobile numbers detected in free text.
	 *
	 * @var string
	 */
	public const REDACTED_MOBILE = '[REDACTED_MOBILE]';

	/**
	 * Substring fragments of normalized snake_case keys that must never appear in logs or public errors.
	 *
	 * @var string[]
	 */
	private const SENSITIVE_KEY_TOKENS = [
		'apikey',
		'api_key',
		'key_version',
		'ciphertext',
		'secret',
		'password',
		'authorization',
		'cookie',
		'set_cookie',
		'nonce',
		'csrf',
		'token',
		'context',
		'session',
		'raw_response',
		'raw_error',
		'raw_message',
		'exception_message',
		'response',
		'response_body',
		'request_body',
		'body',
		'headers',
		'payload',
		'trace',
		'stack',
		'sql',
		'query',
		'deal_id',
		'person_id',
		'didar_key',
		'mapping_id',
		'field_key',
		'owner_id',
		'pipeline_id',
		'stage_id',
		'source_id',
		'first_name',
		'last_name',
		'full_name',
		'customer',
		'patient',
		'mobile',
		'phone',
		'age',
		'gender',
		'extras',
		'terms',
		'captcha',
		'challenge',
		'answer',
	];

	/**
	 * Keys containing URLs whose query/userinfo/fragment must be stripped rather than omitted completely.
	 *
	 * @var string[]
	 */
	private const URL_KEYS = [
		'url',
		'endpoint',
		'request_url',
		'target_url',
		'referer',
		'referrer',
	];

	/**
	 * Recursively redacts sensitive keys, URL queries, credentials, tokens, and customer PII from structured arrays.
	 *
	 * @param array<mixed> $data Raw metadata or log context.
	 * @return array<mixed> Redacted array safe for diagnostics and error metadata.
	 */
	public static function redact_array( array $data ): array {
		$cleaned = [];

		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) ) {
				$normalized = self::normalize_key( $key );

				if ( self::is_url_key( $normalized ) ) {
					if ( is_string( $value ) ) {
						$cleaned[ $key ] = self::redact_url( $value );
					}
					continue;
				}

				if ( self::is_sensitive_key( $normalized ) ) {
					continue;
				}
			}

			if ( is_array( $value ) ) {
				$cleaned[ $key ] = self::redact_array( $value );
				continue;
			}

			if ( is_string( $value ) ) {
				$cleaned[ $key ] = self::redact_string( $value );
				continue;
			}

			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
				$cleaned[ $key ] = $value;
			}
		}

		return $cleaned;
	}

	/**
	 * Strips userinfo, query string, and fragment from a URL so query parameters and API keys never enter logs.
	 *
	 * @param string $url Raw URL string.
	 * @return string Redacted URL without query string, userinfo, or fragment.
	 */
	public static function redact_url( string $url ): string {
		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure-PHP helper runs independently of WordPress bootstrap.
		$parts = parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return self::redact_string( $trimmed );
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) . '://' : '';
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		$has_query = isset( $parts['query'] ) && '' !== $parts['query'];

		return $scheme . $host . $port . $path . ( $has_query ? '?' . self::REDACTED_QUERY : '' );
	}

	/**
	 * Scrubs URL query strings, query secret parameters, authorization headers, cookies, long hex secrets, and phone numbers.
	 *
	 * @param string $value Arbitrary log or diagnostic text.
	 * @return string Scrubbed string safe for incident logs and error outputs.
	 */
	public static function redact_string( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		// Strip entire query strings (and fragments) from http(s) URLs so no Didar apikey or query param survives.
		$scrubbed = preg_replace(
			'~(https?://)([^/@\s]+@)?([^\s/?#]+)([^\s?#]*)\?[^\s#]*(?:#[^\s]*)?~i',
			'$1$3$4?' . self::REDACTED_QUERY,
			$value
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $value;

		// Scrub standalone key=value credential/token patterns outside full URLs.
		$scrubbed = preg_replace(
			'/([?&]?(?:api_?key|form_?token|hold_?token|commit_?token|token|secret|password|tab_?nonce)=)[^&\s#"\']+/i',
			'$1' . self::REDACTED_VALUE,
			$current
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $current;

		// Scrub Bearer / Basic authorization headers.
		$scrubbed = preg_replace(
			'/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i',
			'$1 ' . self::REDACTED_VALUE,
			$current
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $current;

		// Scrub Cookie / Set-Cookie header values.
		$scrubbed = preg_replace(
			'/\b((?:Set-)?Cookie\s*:\s*)[^\r\n]+/i',
			'$1' . self::REDACTED_VALUE,
			$current
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $current;

		// Scrub raw E.164 (+[1-9]...) or Iranian local (09xxxxxxxxx) mobile numbers in free text.
		$scrubbed = preg_replace(
			'/(?<![A-Za-z0-9_])(?:\+[1-9][0-9]{7,14}|09[0-9]{9})(?![A-Za-z0-9_])/',
			self::REDACTED_MOBILE,
			$current
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $current;

		// Scrub uninterrupted 32+ hex tokens/hashes/keys while leaving dashed UUIDs intact.
		$scrubbed = preg_replace(
			'/\b[0-9a-f]{32,}\b/i',
			self::REDACTED_VALUE,
			$current
		);

		return is_string( $scrubbed ) ? $scrubbed : $current;
	}

	/**
	 * Converts an internal Throwable into a minimal log summary without raw exception messages, SQL, or stack traces (SEC-008).
	 *
	 * @param Throwable $exception Captured throwable.
	 * @return array{exception_class:string,code:int}
	 */
	public static function redact_throwable_for_log( Throwable $exception ): array {
		return [
			'exception_class' => get_class( $exception ),
			'code'            => (int) $exception->getCode(),
		];
	}

	/**
	 * Checks whether a raw array key name matches any forbidden sensitive/PII token.
	 *
	 * @param string $key Raw array key.
	 * @return bool
	 */
	public static function is_forbidden_key( string $key ): bool {
		$normalized = self::normalize_key( $key );

		return self::is_sensitive_key( $normalized );
	}

	/**
	 * Normalizes camelCase, PascalCase, and hyphenated keys into lowercase snake_case.
	 *
	 * @param string $key Raw key.
	 * @return string Normalized snake_case key.
	 */
	private static function normalize_key( string $key ): string {
		$snake = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key );
		$base  = is_string( $snake ) ? $snake : $key;

		return strtolower( str_replace( '-', '_', $base ) );
	}

	/**
	 * Determines whether a normalized key is a URL field whose query string should be scrubbed.
	 *
	 * @param string $normalized_key Normalized snake_case key.
	 * @return bool
	 */
	private static function is_url_key( string $normalized_key ): bool {
		return in_array( $normalized_key, self::URL_KEYS, true );
	}

	/**
	 * Checks whether a normalized key contains any sensitive token fragment.
	 *
	 * @param string $normalized_key Normalized snake_case key.
	 * @return bool
	 */
	private static function is_sensitive_key( string $normalized_key ): bool {
		foreach ( self::SENSITIVE_KEY_TOKENS as $sensitive ) {
			if ( false !== strpos( $normalized_key, $sensitive ) ) {
				return true;
			}
		}

		return false;
	}
}
