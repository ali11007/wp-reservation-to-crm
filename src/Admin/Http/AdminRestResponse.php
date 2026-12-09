<?php
/**
 * Immutable administrator REST success response wrapper bridging WordPress WP_REST_Response and unit-test boundaries (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Http;

/**
 * Encapsulates an explicit HTTP status code, JSON-serializable body payload, and response headers.
 */
final class AdminRestResponse {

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
	 * Optional HTTP response headers.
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
		$this->headers = $headers;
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

	/**
	 * Returns envelope array for deterministic assertions.
	 *
	 * @return array{status:int,data:array<string, mixed>,headers:array<string, string>}
	 */
	public function to_array(): array {
		return [
			'status'  => $this->status,
			'data'    => $this->data,
			'headers' => $this->headers,
		];
	}
}
