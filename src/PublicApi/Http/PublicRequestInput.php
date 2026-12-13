<?php
/**
 * Strict request input extractor and allowlist validator for public REST endpoints (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\Uuid;

/**
 * Validates public route, query, and JSON body inputs server-side without silent coercion.
 */
final class PublicRequestInput {

	/**
	 * Security-normalized request snapshot.
	 *
	 * @var SecurityRequest
	 */
	private SecurityRequest $security_request;

	/**
	 * Optional raw WP_REST_Request object.
	 *
	 * @var object|null
	 */
	private ?object $raw_request;

	/**
	 * Cached merged JSON/body parameters.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $body_params = null;

	/**
	 * Cached route/URL parameters.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $route_params = null;

	/**
	 * Constructor.
	 *
	 * @param SecurityRequest $security_request Normalized request wrapper.
	 * @param mixed           $raw_request      Optional raw WP_REST_Request object.
	 */
	public function __construct( SecurityRequest $security_request, $raw_request = null ) {
		$this->security_request = $security_request;
		$this->raw_request      = is_object( $raw_request ) ? $raw_request : null;
	}

	/**
	 * Reads a parameter across route params, JSON/body params, and SecurityRequest params.
	 *
	 * @param string $key Parameter name.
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
	 * Returns whether any candidate key exists on route, body, or query params.
	 *
	 * @param string $key Parameter name.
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
	 * Enforces an explicit allowlist on top-level request body keys.
	 *
	 * @param string[] $allowed_keys Permitted top-level body keys.
	 * @param string   $error_code   Safe machine error code on rejection.
	 * @return void
	 * @throws PublicInputValidationException When an unexpected parameter is supplied.
	 */
	public function assert_allowed_body_keys( array $allowed_keys, string $error_code = 'invalid_request' ): void {
		$body = $this->body_params();
		if ( [] === $body ) {
			return;
		}

		$route_keys = array_keys( $this->route_params() );
		$permitted  = array_flip( array_merge( $allowed_keys, $route_keys ) );

		foreach ( array_keys( $body ) as $key ) {
			if ( ! is_string( $key ) || ! isset( $permitted[ $key ] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed key/code identifiers.
				throw PublicInputValidationException::create(
					Localization::translate( 'Request contains an unexpected parameter.' ),
					$error_code,
					400,
					is_string( $key ) ? $key : null
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/**
	 * Reads a required canonical UUID from the first matching candidate key.
	 *
	 * @param string[] $keys       Candidate parameter keys in precedence order.
	 * @param string   $error_code Safe error code on failure.
	 * @param string   $field_name Non-sensitive field identifier for error metadata.
	 * @return string Canonical lowercase UUID string.
	 * @throws PublicInputValidationException When missing or malformed UUID.
	 */
	public function require_uuid(
		array $keys,
		string $error_code = 'invalid_uuid',
		string $field_name = 'id'
	): string {
		$raw = $this->first_present_value( $keys );
		if ( null === $raw || ! is_string( $raw ) || '' === trim( $raw ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field/code constants.
			throw PublicInputValidationException::create(
				Localization::translate( 'A valid identifier is required.' ),
				$error_code,
				400,
				$field_name
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		try {
			return Uuid::from_binary( Uuid::to_binary( trim( $raw ) ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field/code constants.
			throw PublicInputValidationException::create(
				Localization::translate( 'Invalid identifier format.' ),
				$error_code,
				400,
				$field_name,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Reads an optional canonical UUID across candidate keys, returning null when absent or empty.
	 *
	 * @param string[] $keys       Candidate parameter keys.
	 * @param string   $error_code Safe error code when present with invalid format.
	 * @param string   $field_name Non-sensitive field identifier.
	 * @return string|null
	 * @throws PublicInputValidationException When supplied with non-string or malformed UUID.
	 */
	public function optional_uuid(
		array $keys,
		string $error_code = 'invalid_uuid',
		string $field_name = 'id'
	): ?string {
		if ( ! $this->has_any( $keys ) ) {
			return null;
		}

		$raw = $this->first_present_value( $keys );
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		return $this->require_uuid( $keys, $error_code, $field_name );
	}

	/**
	 * Reads an optional trimmed non-empty string token (returning null when absent or null).
	 *
	 * @param string[] $keys       Candidate parameter keys.
	 * @param string   $error_code Safe error code on non-string or empty input when supplied.
	 * @param string   $field_name Field identifier.
	 * @param int      $max_length Maximum allowed length in bytes.
	 * @return string|null
	 * @throws PublicInputValidationException When non-string, blank, control-char, or oversized.
	 */
	public function optional_token_string(
		array $keys,
		string $error_code = 'invalid_request',
		string $field_name = 'token',
		int $max_length = 256
	): ?string {
		if ( ! $this->has_any( $keys ) ) {
			return null;
		}

		$raw = $this->first_present_value( $keys );
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field/code constants.
			throw PublicInputValidationException::create(
				Localization::translate( 'Invalid request parameter format.' ),
				$error_code,
				400,
				$field_name
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$trimmed = trim( $raw );
		if ( '' === $trimmed || strlen( $trimmed ) > $max_length || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field/code constants.
			throw PublicInputValidationException::create(
				Localization::translate( 'Invalid request parameter format.' ),
				$error_code,
				400,
				$field_name
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $trimmed;
	}

	/**
	 * Reads a required trimmed non-empty string token across candidate keys.
	 *
	 * @param string[] $keys       Candidate parameter keys.
	 * @param string   $error_code Safe error code on failure.
	 * @param string   $field_name Field identifier.
	 * @param int      $max_length Maximum allowed length.
	 * @return string
	 * @throws PublicInputValidationException When missing or invalid.
	 */
	public function require_token_string(
		array $keys,
		string $error_code = 'invalid_request',
		string $field_name = 'token',
		int $max_length = 256
	): string {
		$value = $this->optional_token_string( $keys, $error_code, $field_name, $max_length );
		if ( null === $value ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field/code constants.
			throw PublicInputValidationException::create(
				Localization::translate( 'A required parameter is missing.' ),
				$error_code,
				400,
				$field_name
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $value;
	}

	/**
	 * Reads an optional strict non-negative integer across candidate keys.
	 *
	 * @param string[] $keys       Candidate parameter keys.
	 * @param string   $field_name Field identifier.
	 * @return int|null
	 * @throws PublicInputValidationException When present with non-integer value.
	 */
	public function optional_non_negative_int( array $keys, string $field_name = 'revision' ): ?int {
		if ( ! $this->has_any( $keys ) ) {
			return null;
		}

		$raw = $this->first_present_value( $keys );
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		$parsed = null;
		if ( is_int( $raw ) ) {
			$parsed = $raw;
		} elseif ( is_string( $raw ) && 1 === preg_match( '/^\d+$/', $raw ) ) {
			$parsed = (int) $raw;
		}

		if ( null === $parsed || $parsed < 0 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and fixed field identifier.
			throw PublicInputValidationException::create(
				Localization::translate( 'Invalid numeric parameter value.' ),
				'invalid_request',
				400,
				$field_name
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $parsed;
	}

	/**
	 * Reads a required supported locale (`fa`, `ar`, or `en`) without fallback.
	 *
	 * @param string[] $keys Candidate parameter keys.
	 * @return string
	 * @throws PublicInputValidationException When missing or unsupported locale.
	 */
	public function require_locale( array $keys = [ 'locale' ] ): string {
		$raw = $this->first_present_value( $keys );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
			throw PublicInputValidationException::create(
				Localization::translate( 'A supported locale (fa, ar, en) is required.' ),
				'invalid_locale',
				400,
				'locale'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		try {
			return Localization::require_supported_locale( $raw );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message and internal exception chaining.
			throw PublicInputValidationException::create(
				Localization::translate( 'Unsupported locale requested.' ),
				'invalid_locale',
				400,
				'locale',
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Reads an optional supported locale (`fa`, `ar`, or `en`), returning null if omitted.
	 *
	 * @param string[] $keys Candidate parameter keys.
	 * @return string|null
	 * @throws PublicInputValidationException When present with an unsupported locale value.
	 */
	public function optional_locale( array $keys = [ 'locale' ] ): ?string {
		if ( ! $this->has_any( $keys ) ) {
			return null;
		}

		$raw = $this->first_present_value( $keys );
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		return $this->require_locale( $keys );
	}

	/**
	 * Returns whether any candidate key is present.
	 *
	 * @param string[] $keys Candidate parameter keys.
	 * @return bool
	 */
	private function has_any( array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( $this->has( $key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the value for the first present candidate key.
	 *
	 * @param string[] $keys Candidate parameter keys.
	 * @return mixed|null
	 */
	private function first_present_value( array $keys ) {
		foreach ( $keys as $key ) {
			if ( $this->has( $key ) ) {
				return $this->get( $key );
			}
		}

		return null;
	}

	/**
	 * Extracts JSON/body params from WP_REST_Request.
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
	 * Extracts URL/route params from WP_REST_Request if present.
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
