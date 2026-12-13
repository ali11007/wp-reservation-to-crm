<?php
/**
 * Immutable public REST success response wrapper with no-store caching and secure cookie serialization (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

/**
 * Encapsulates an HTTP status, JSON-serializable payload, and non-cacheable headers/cookies.
 */
final class PublicRestResponse {

	/**
	 * HTTP status code.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Response JSON payload.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * HTTP response headers.
	 *
	 * @var array<string, string>
	 */
	private array $headers;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>  $data    JSON-serializable body array.
	 * @param int                   $status  HTTP status code (default 200).
	 * @param array<string, string> $headers Optional response headers.
	 */
	public function __construct( array $data, int $status = 200, array $headers = [] ) {
		$this->data    = $data;
		$this->status  = $status;
		$this->headers = array_merge(
			[
				'Cache-Control' => 'no-store, private',
				'Pragma'        => 'no-cache',
			],
			$headers
		);
	}

	/**
	 * Creates a 200 OK response.
	 *
	 * @param array<string, mixed>  $data    Payload array.
	 * @param array<string, string> $headers Optional headers.
	 * @return self
	 */
	public static function ok( array $data, array $headers = [] ): self {
		return new self( $data, 200, $headers );
	}

	/**
	 * Creates a 201 Created response.
	 *
	 * @param array<string, mixed>  $data    Payload array.
	 * @param array<string, string> $headers Optional headers.
	 * @return self
	 */
	public static function created( array $data, array $headers = [] ): self {
		return new self( $data, 201, $headers );
	}

	/**
	 * Formats an RFC 6265 Set-Cookie header string from FormContextManager attributes.
	 *
	 * @param string                                                                   $name       Cookie name.
	 * @param string                                                                   $value      Cookie opaque token value.
	 * @param array{expires:int,path:string,secure:bool,httponly:bool,samesite:string} $attributes Cookie attributes.
	 * @return string
	 */
	public static function format_set_cookie_header( string $name, string $value, array $attributes ): string {
		$parts = [
			rawurlencode( $name ) . '=' . rawurlencode( $value ),
			'Path=' . ( $attributes['path'] ?? '/' ),
		];

		if ( isset( $attributes['expires'] ) && (int) $attributes['expires'] > 0 ) {
			$parts[] = 'Expires=' . gmdate( 'D, d M Y H:i:s \G\M\T', (int) $attributes['expires'] );
		}

		if ( true === ( $attributes['httponly'] ?? true ) ) {
			$parts[] = 'HttpOnly';
		}

		if ( true === ( $attributes['secure'] ?? true ) ) {
			$parts[] = 'Secure';
		}

		if ( isset( $attributes['samesite'] ) && '' !== $attributes['samesite'] ) {
			$parts[] = 'SameSite=' . $attributes['samesite'];
		}

		return implode( '; ', $parts );
	}

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Returns payload data.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Returns HTTP response headers.
	 *
	 * @return array<string, string>
	 */
	public function headers(): array {
		return $this->headers;
	}

	/**
	 * Converts to native WP_REST_Response when running inside WordPress, or returns self in standalone tests.
	 *
	 * @return \WP_REST_Response|self
	 */
	public function to_rest_response() {
		if ( class_exists( \WP_REST_Response::class ) ) {
			return new \WP_REST_Response( $this->data, $this->status, $this->headers );
		}

		return $this;
	}
}
