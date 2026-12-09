<?php
/**
 * Strict request input extractor and schema validator for administrator REST endpoints (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Support\Uuid;

/**
 * Extracts and validates typed JSON/body/route parameters without silent type coercion or secret leakage.
 */
final class AdminRequestInput {

	/**
	 * Security-normalized request wrapper.
	 *
	 * @var SecurityRequest
	 */
	private SecurityRequest $security_request;

	/**
	 * Raw REST request object if available.
	 *
	 * @var object|null
	 */
	private ?object $raw_request;

	/**
	 * Merged body/JSON parameters extracted from the request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $body_params = null;

	/**
	 * Route/query parameters extracted from the request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $route_params = null;

	/**
	 * Constructor.
	 *
	 * @param SecurityRequest $security_request Verified security request wrapper.
	 * @param mixed           $raw_request      Optional raw WP_REST_Request or SecurityRequest.
	 */
	public function __construct( SecurityRequest $security_request, $raw_request = null ) {
		$this->security_request = $security_request;
		$this->raw_request      = is_object( $raw_request ) ? $raw_request : null;
	}

	/**
	 * Reads a sanitized HTTP request header case-insensitively.
	 *
	 * @param string $name Header name (e.g., If-Match, X-MC-Draft-Tab-Secret).
	 * @return string|null
	 */
	public function header( string $name ): ?string {
		return $this->security_request->header( $name );
	}

	/**
	 * Reads an HTTP cookie by name.
	 *
	 * @param string $name Cookie name.
	 * @return string|null
	 */
	public function cookie( string $name ): ?string {
		return $this->security_request->cookie( $name );
	}

	/**
	 * Reads a parameter from route params, body/JSON payload, or query fallback.
	 *
	 * @param string $key Parameter key.
	 * @return mixed|null
	 */
	public function get( string $key ) {
		$route = $this->route_params();
		if ( array_key_exists( $key, $route ) ) {
			return $route[ $key ];
		}

		$body = $this->body_params();
		if ( array_key_exists( $key, $body ) ) {
			return $body[ $key ];
		}

		return $this->security_request->param( $key );
	}

	/**
	 * Returns true if the parameter key was explicitly supplied in route or body/query.
	 *
	 * @param string $key Parameter key.
	 * @return bool
	 */
	public function has( string $key ): bool {
		$route = $this->route_params();
		if ( array_key_exists( $key, $route ) ) {
			return true;
		}

		$body = $this->body_params();
		if ( array_key_exists( $key, $body ) ) {
			return true;
		}

		return null !== $this->security_request->param( $key );
	}

	/**
	 * Returns extracted body/JSON payload map after asserting keys are valid.
	 *
	 * @return array<string, mixed>
	 */
	public function body_params(): array {
		if ( null !== $this->body_params ) {
			return $this->body_params;
		}

		$body = [];

		if ( null !== $this->raw_request ) {
			if ( method_exists( $this->raw_request, 'get_json_params' ) ) {
				$json = $this->raw_request->get_json_params();
				if ( is_array( $json ) ) {
					$body = $json;
				}
			}

			if ( [] === $body && method_exists( $this->raw_request, 'get_body_params' ) ) {
				$form = $this->raw_request->get_body_params();
				if ( is_array( $form ) ) {
					$body = $form;
				}
			}

			if ( [] === $body && method_exists( $this->raw_request, 'get_params' ) ) {
				$all = $this->raw_request->get_params();
				if ( is_array( $all ) ) {
					$body = $all;
				}
			}
		}

		$this->body_params = $body;

		return $this->body_params;
	}

	/**
	 * Enforces an allowlist on top-level body keys (rejecting unrecognized keys like SourceId).
	 *
	 * @param string[] $allowed_keys Permitted top-level body parameter names.
	 * @return void
	 * @throws AdminInputValidationException When any unexpected key is present.
	 */
	public function assert_allowed_body_keys( array $allowed_keys ): void {
		$body = $this->body_params();
		if ( [] === $body ) {
			return;
		}

		$route_keys = array_keys( $this->route_params() );
		$permitted  = array_flip( array_merge( $allowed_keys, $route_keys ) );

		foreach ( array_keys( $body ) as $key ) {
			if ( ! is_string( $key ) || ! isset( $permitted[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field key metadata is redacted/not echoed in message.
				throw new AdminInputValidationException( 'Request payload contains an unrecognized or disallowed parameter.', 'mc_admin_unexpected_parameter', 400, is_string( $key ) ? $key : null );
			}
		}
	}

	/**
	 * Parses a canonical UUID parameter strictly.
	 *
	 * @param string $key Parameter name.
	 * @return string Canonical lowercase UUID string.
	 * @throws AdminInputValidationException When missing, non-string, or malformed UUID.
	 */
	public function require_uuid( string $key ): string {
		$raw = $this->get( $key );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static validation text with parameter key name only.
			throw new AdminInputValidationException( sprintf( 'Missing required UUID parameter "%s".', $key ), 'mc_admin_invalid_uuid', 400, $key );
		}

		try {
			return Uuid::from_binary( Uuid::to_binary( trim( $raw ) ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static validation text with parameter key name only.
			throw new AdminInputValidationException( sprintf( 'Invalid UUID format for "%s".', $key ), 'mc_admin_invalid_uuid', 400, $key, $exception );
		}
	}

	/**
	 * Parses an optional canonical UUID parameter, returning null when absent or null.
	 *
	 * @param string $key Parameter name.
	 * @return string|null
	 * @throws AdminInputValidationException When supplied with invalid non-UUID value.
	 */
	public function optional_uuid( string $key ): ?string {
		if ( ! $this->has( $key ) ) {
			return null;
		}

		$raw = $this->get( $key );
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		return $this->require_uuid( $key );
	}

	/**
	 * Parses a GET query boolean parameter accepting strict booleans or exact string flags (`true`/`false`/`1`/`0`).
	 *
	 * @param string $key      Query parameter name.
	 * @param bool   $fallback Default value when omitted.
	 * @return bool
	 * @throws AdminInputValidationException When supplied value is not an accepted query boolean token.
	 */
	public function optional_query_bool( string $key, bool $fallback = true ): bool {
		if ( ! $this->has( $key ) ) {
			return $fallback;
		}

		$raw = $this->get( $key );
		if ( null === $raw || '' === $raw ) {
			return $fallback;
		}

		if ( is_bool( $raw ) ) {
			return $raw;
		}

		if ( is_string( $raw ) ) {
			$normalized = strtolower( trim( $raw ) );
			if ( 'true' === $normalized || '1' === $normalized ) {
				return true;
			}
			if ( 'false' === $normalized || '0' === $normalized ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
		throw new AdminInputValidationException( sprintf( 'Query parameter "%s" must be a boolean.', $key ), 'mc_admin_invalid_input', 400, $key );
	}

	/**
	 * Parses a required non-empty string without trimming hidden null bytes into acceptance.
	 *
	 * @param string $key Parameter name.
	 * @return string Trimmed string.
	 * @throws AdminInputValidationException When missing or non-string/empty.
	 */
	public function require_non_empty_string( string $key ): string {
		$raw = $this->get( $key );
		if ( ! is_string( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be a string.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" cannot be empty.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $trimmed;
	}

	/**
	 * Parses a required or optional string parameter strictly (null when absent).
	 *
	 * @param string $key Parameter name.
	 * @return string|null
	 * @throws AdminInputValidationException When supplied as a non-string type.
	 */
	public function optional_string( string $key ): ?string {
		if ( ! $this->has( $key ) ) {
			return null;
		}

		$raw = $this->get( $key );
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be a string.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $raw;
	}

	/**
	 * Parses a strict JSON boolean (never coercing arbitrary strings such as "false" to true).
	 *
	 * @param string $key Parameter name.
	 * @return bool
	 * @throws AdminInputValidationException When missing or not a strict boolean value.
	 */
	public function require_bool( string $key ): bool {
		if ( ! $this->has( $key ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Missing required boolean parameter "%s".', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $this->parse_strict_bool( $this->get( $key ), $key );
	}

	/**
	 * Parses an optional strict boolean parameter.
	 *
	 * @param string $key      Parameter name.
	 * @param bool   $fallback Fallback when absent.
	 * @return bool
	 * @throws AdminInputValidationException When present with non-boolean value.
	 */
	public function optional_bool( string $key, bool $fallback = false ): bool {
		if ( ! $this->has( $key ) ) {
			return $fallback;
		}

		$raw = $this->get( $key );
		if ( null === $raw ) {
			return $fallback;
		}

		return $this->parse_strict_bool( $raw, $key );
	}

	/**
	 * Parses a required strict integer parameter.
	 *
	 * @param string $key Parameter name.
	 * @return int
	 * @throws AdminInputValidationException When missing or not an integer.
	 */
	public function require_int( string $key ): int {
		if ( ! $this->has( $key ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Missing required integer parameter "%s".', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $this->parse_strict_int( $this->get( $key ), $key );
	}

	/**
	 * Parses an optional strict nullable integer parameter.
	 *
	 * @param string $key Parameter name.
	 * @return int|null
	 * @throws AdminInputValidationException When present as a non-integer, non-null value.
	 */
	public function optional_nullable_int( string $key ): ?int {
		if ( ! $this->has( $key ) ) {
			return null;
		}

		$raw = $this->get( $key );
		if ( null === $raw ) {
			return null;
		}

		return $this->parse_strict_int( $raw, $key );
	}

	/**
	 * Parses a required array parameter.
	 *
	 * @param string $key Parameter name.
	 * @return array<int|string, mixed>
	 * @throws AdminInputValidationException When missing or not an array.
	 */
	public function require_array( string $key ): array {
		$raw = $this->get( $key );
		if ( ! is_array( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be an object or list.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $raw;
	}

	/**
	 * Parses an optional array parameter, defaulting to an empty list/map when absent.
	 *
	 * @param string $key Parameter name.
	 * @return array<int|string, mixed>
	 * @throws AdminInputValidationException When present with non-array type.
	 */
	public function optional_array( string $key ): array {
		if ( ! $this->has( $key ) ) {
			return [];
		}

		$raw = $this->get( $key );
		if ( null === $raw ) {
			return [];
		}

		if ( ! is_array( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be an object or list.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $raw;
	}

	/**
	 * Parses a required explicit three-locale string map (`fa`, `ar`, `en`).
	 *
	 * @param string $key Parameter name.
	 * @return array{fa:string, ar:string, en:string}
	 * @throws AdminInputValidationException When missing, malformed, missing any locale, or extra keys exist.
	 */
	public function require_locale_map( string $key ): array {
		$raw      = $this->require_array( $key );
		$expected = [ 'fa', 'ar', 'en' ];

		foreach ( array_keys( $raw ) as $locale_key ) {
			if ( ! in_array( $locale_key, $expected, true ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
				throw new AdminInputValidationException( sprintf( 'Localized map "%s" accepts only fa, ar, and en keys.', $key ), 'mc_admin_invalid_locale_map', 400, $key );
			}
		}

		$result = [];
		foreach ( $expected as $locale ) {
			if ( ! array_key_exists( $locale, $raw ) || ! is_string( $raw[ $locale ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key and locale identifiers only.
				throw new AdminInputValidationException( sprintf( 'Localized map "%s" must include string value for "%s".', $key, $locale ), 'mc_admin_invalid_locale_map', 400, $key );
			}
			$result[ $locale ] = $raw[ $locale ];
		}

		return $result;
	}

	/**
	 * Strictly interprets native booleans only.
	 *
	 * @param mixed  $value Candidate value.
	 * @param string $key   Parameter name.
	 * @return bool
	 * @throws AdminInputValidationException When value is not a native boolean.
	 */
	private function parse_strict_bool( $value, string $key ): bool {
		if ( ! is_bool( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
			throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be a strict boolean.', $key ), 'mc_admin_invalid_input', 400, $key );
		}

		return $value;
	}

	/**
	 * Strictly interprets integers without accepting booleans or floats.
	 *
	 * @param mixed  $value Candidate value.
	 * @param string $key   Parameter name.
	 * @return int
	 * @throws AdminInputValidationException When value is not an integer.
	 */
	private function parse_strict_int( $value, string $key ): int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ) {
			return (int) $value;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static key name only.
		throw new AdminInputValidationException( sprintf( 'Parameter "%s" must be an integer.', $key ), 'mc_admin_invalid_input', 400, $key );
	}

	/**
	 * Reads URL/route parameters from WP_REST_Request if present.
	 *
	 * @return array<string, mixed>
	 */
	private function route_params(): array {
		if ( null !== $this->route_params ) {
			return $this->route_params;
		}

		$route = [];
		if ( null !== $this->raw_request && method_exists( $this->raw_request, 'get_url_params' ) ) {
			$url_params = $this->raw_request->get_url_params();
			if ( is_array( $url_params ) ) {
				$route = $url_params;
			}
		}

		$this->route_params = $route;

		return $this->route_params;
	}
}
