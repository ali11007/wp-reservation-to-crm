<?php
/**
 * Immutable HTTP request snapshot for framework-independent security middleware evaluation.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Normalizes method, HTTPS state, headers, cookies, params, and client IP from WP_REST_Request or PHP globals.
 */
final class SecurityRequest {

	/**
	 * Uppercase HTTP method (e.g. GET, POST).
	 *
	 * @var string
	 */
	private string $method;

	/**
	 * Whether the request arrived over HTTPS.
	 *
	 * @var bool
	 */
	private bool $is_https;

	/**
	 * Lowercase-keyed HTTP headers.
	 *
	 * @var array<string, string>
	 */
	private array $headers;

	/**
	 * Request cookie values keyed by cookie name.
	 *
	 * @var array<string, string>
	 */
	private array $cookies;

	/**
	 * Parsed request parameters (query/body).
	 *
	 * @var array<string, mixed>
	 */
	private array $params;

	/**
	 * Validated client IP from trusted server socket address (REMOTE_ADDR), or empty string if unavailable.
	 *
	 * @var string
	 */
	private string $client_ip;

	/**
	 * Constructor.
	 *
	 * @param string                $method    HTTP method.
	 * @param bool                  $is_https  Whether transport is HTTPS.
	 * @param array<string, string> $headers   HTTP headers.
	 * @param array<string, string> $cookies   HTTP cookies.
	 * @param array<string, mixed>  $params    Request parameters.
	 * @param string                $client_ip Validated client IP address.
	 */
	private function __construct(
		string $method,
		bool $is_https,
		array $headers,
		array $cookies,
		array $params,
		string $client_ip
	) {
		$normalized_headers = [];
		foreach ( $headers as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) ) {
				$normalized_headers[ strtolower( trim( $name ) ) ] = trim( $value );
			}
		}

		$normalized_cookies = [];
		foreach ( $cookies as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) ) {
				$normalized_cookies[ $name ] = $value;
			}
		}

		$validated_ip = filter_var( trim( $client_ip ), FILTER_VALIDATE_IP );

		$this->method    = strtoupper( trim( $method ) ) !== '' ? strtoupper( trim( $method ) ) : 'GET';
		$this->is_https  = $is_https;
		$this->headers   = $normalized_headers;
		$this->cookies   = $normalized_cookies;
		$this->params    = $params;
		$this->client_ip = is_string( $validated_ip ) ? $validated_ip : '';
	}

	/**
	 * Creates a SecurityRequest explicitly for unit tests or custom adapters.
	 *
	 * @param string                $method    HTTP method.
	 * @param bool                  $is_https  Whether transport is HTTPS.
	 * @param array<string, string> $headers   HTTP headers.
	 * @param array<string, string> $cookies   HTTP cookies.
	 * @param array<string, mixed>  $params    Request parameters.
	 * @param string                $client_ip Client IP address.
	 * @return self
	 */
	public static function create(
		string $method = 'GET',
		bool $is_https = true,
		array $headers = [],
		array $cookies = [],
		array $params = [],
		string $client_ip = ''
	): self {
		return new self( $method, $is_https, $headers, $cookies, $params, $client_ip );
	}

	/**
	 * Builds a SecurityRequest from a WordPress WP_REST_Request instance.
	 *
	 * @param object                    $wp_request  WP_REST_Request instance (typed as object for PHP 7.4 unit compatibility).
	 * @param array<string, mixed>|null $server      Optional $_SERVER override.
	 * @param array<string, mixed>|null $cookies     Optional $_COOKIE override.
	 * @param bool|null                 $is_https    Optional HTTPS override.
	 * @return self
	 */
	public static function from_wp_rest_request(
		object $wp_request,
		?array $server = null,
		?array $cookies = null,
		?bool $is_https = null
	): self {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only server/cookie snapshot normalized below.
		$server_vars = $server ?? $_SERVER;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Opaque cookie token validated cryptographically downstream.
		$cookie_vars = $cookies ?? $_COOKIE;

		$method = method_exists( $wp_request, 'get_method' ) ? (string) $wp_request->get_method() : 'GET';

		$headers = [];
		if ( method_exists( $wp_request, 'get_headers' ) ) {
			$raw_headers = $wp_request->get_headers();
			if ( is_array( $raw_headers ) ) {
				foreach ( $raw_headers as $name => $values ) {
					$key = str_replace( '_', '-', strtolower( (string) $name ) );
					if ( is_array( $values ) && isset( $values[0] ) && is_string( $values[0] ) ) {
						$headers[ $key ] = $values[0];
					} elseif ( is_string( $values ) ) {
						$headers[ $key ] = $values;
					}
				}
			}
		}

		$params = [];
		if ( method_exists( $wp_request, 'get_params' ) ) {
			$raw_params = $wp_request->get_params();
			if ( is_array( $raw_params ) ) {
				$params = $raw_params;
			}
		}

		$detected_https = null !== $is_https ? $is_https : HttpsGuard::detect_https_from_server( $server_vars );
		$remote_addr    = isset( $server_vars['REMOTE_ADDR'] ) && is_string( $server_vars['REMOTE_ADDR'] )
			? $server_vars['REMOTE_ADDR']
			: '';

		$clean_cookies = [];
		foreach ( $cookie_vars as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) ) {
				$clean_cookies[ $name ] = function_exists( 'wp_unslash' ) ? (string) wp_unslash( $value ) : $value;
			}
		}

		return new self( $method, $detected_https, $headers, $clean_cookies, $params, $remote_addr );
	}

	/**
	 * Builds a SecurityRequest from standard PHP/WordPress superglobals.
	 *
	 * @param array<string, mixed>|null $server  Optional $_SERVER array.
	 * @param array<string, mixed>|null $cookies Optional $_COOKIE array.
	 * @param array<string, mixed>|null $params  Optional parsed request params.
	 * @return self
	 */
	public static function from_globals(
		?array $server = null,
		?array $cookies = null,
		?array $params = null
	): self {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only server/cookie snapshot normalized below.
		$server_vars = $server ?? $_SERVER;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Opaque cookie token validated cryptographically downstream.
		$cookie_vars = $cookies ?? $_COOKIE;
		$param_vars  = $params ?? [];

		$method = isset( $server_vars['REQUEST_METHOD'] ) && is_string( $server_vars['REQUEST_METHOD'] )
			? $server_vars['REQUEST_METHOD']
			: 'GET';

		$headers = [];
		foreach ( $server_vars as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) && 0 === strpos( $key, 'HTTP_' ) ) {
				$header_name             = strtolower( str_replace( '_', '-', substr( $key, 5 ) ) );
				$headers[ $header_name ] = $value;
			}
		}

		$clean_cookies = [];
		foreach ( $cookie_vars as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) ) {
				$clean_cookies[ $name ] = function_exists( 'wp_unslash' ) ? (string) wp_unslash( $value ) : $value;
			}
		}

		$remote_addr = isset( $server_vars['REMOTE_ADDR'] ) && is_string( $server_vars['REMOTE_ADDR'] )
			? $server_vars['REMOTE_ADDR']
			: '';

		return new self(
			$method,
			HttpsGuard::detect_https_from_server( $server_vars ),
			$headers,
			$clean_cookies,
			$param_vars,
			$remote_addr
		);
	}

	/**
	 * Returns the uppercase HTTP method.
	 *
	 * @return string
	 */
	public function method(): string {
		return $this->method;
	}

	/**
	 * Returns whether the request uses HTTPS.
	 *
	 * @return bool
	 */
	public function is_https(): bool {
		return $this->is_https;
	}

	/**
	 * Returns whether the HTTP method is state-changing.
	 *
	 * @return bool
	 */
	public function is_state_changing(): bool {
		return in_array( $this->method, [ 'POST', 'PUT', 'PATCH', 'DELETE' ], true );
	}

	/**
	 * Returns a header value by case-insensitive name, or null if absent.
	 *
	 * @param string $name Header name.
	 * @return string|null
	 */
	public function header( string $name ): ?string {
		$key = strtolower( trim( $name ) );

		return $this->headers[ $key ] ?? null;
	}

	/**
	 * Returns a cookie value by name, or null if absent.
	 *
	 * @param string $name Cookie name.
	 * @return string|null
	 */
	public function cookie( string $name ): ?string {
		return $this->cookies[ $name ] ?? null;
	}

	/**
	 * Returns a parameter value by name, or null if absent.
	 *
	 * @param string $name Parameter name.
	 * @return mixed
	 */
	public function param( string $name ) {
		return $this->params[ $name ] ?? null;
	}

	/**
	 * Returns the validated client IP address, or empty string if unavailable.
	 *
	 * @return string
	 */
	public function client_ip(): string {
		return $this->client_ip;
	}
}
