<?php
/**
 * Normalized raw HTTP transport response DTO for Didar requests (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

/**
 * Represents a single HTTP POST outcome (status/body, timeout, or ambiguous transport failure) without secrets.
 */
final class DidarHttpResponse {

	/**
	 * Completed HTTP response with status code and body.
	 *
	 * @var string
	 */
	public const KIND_HTTP = 'http';

	/**
	 * Operation timed out awaiting Didar response.
	 *
	 * @var string
	 */
	public const KIND_TIMEOUT = 'timeout';

	/**
	 * Network/socket/transport failure without a valid HTTP status.
	 *
	 * @var string
	 */
	public const KIND_TRANSPORT_ERROR = 'transport_error';

	/**
	 * Response kind constant.
	 *
	 * @var string
	 */
	private string $kind;

	/**
	 * HTTP status code when kind is KIND_HTTP; null otherwise.
	 *
	 * @var int|null
	 */
	private ?int $status_code;

	/**
	 * Raw HTTP response body when kind is KIND_HTTP; empty string otherwise.
	 *
	 * @var string
	 */
	private string $body;

	/**
	 * Constructor.
	 *
	 * @param string   $kind        One of KIND_*.
	 * @param int|null $status_code HTTP status code or null.
	 * @param string   $body        Response body string.
	 */
	private function __construct( string $kind, ?int $status_code, string $body ) {
		$this->kind        = $kind;
		$this->status_code = $status_code;
		$this->body        = $body;
	}

	/**
	 * Creates a completed HTTP response.
	 *
	 * @param int    $status_code HTTP status code (100-599).
	 * @param string $body        Raw HTTP response body.
	 * @return self
	 */
	public static function http( int $status_code, string $body ): self {
		if ( $status_code < 100 || $status_code > 599 ) {
			return self::transport_error();
		}

		return new self( self::KIND_HTTP, $status_code, $body );
	}

	/**
	 * Creates a timeout transport response.
	 *
	 * @return self
	 */
	public static function timeout(): self {
		return new self( self::KIND_TIMEOUT, null, '' );
	}

	/**
	 * Creates a generic ambiguous transport-error response.
	 *
	 * @return self
	 */
	public static function transport_error(): self {
		return new self( self::KIND_TRANSPORT_ERROR, null, '' );
	}

	/**
	 * Returns response kind constant.
	 *
	 * @return string
	 */
	public function kind(): string {
		return $this->kind;
	}

	/**
	 * Returns HTTP status code when present, or null on timeout/transport failure.
	 *
	 * @return int|null
	 */
	public function status_code(): ?int {
		return $this->status_code;
	}

	/**
	 * Returns HTTP response body (internal parser input only; never expose to browser/logs).
	 *
	 * @return string
	 */
	public function body(): string {
		return $this->body;
	}

	/**
	 * Returns whether an HTTP status code was received.
	 *
	 * @return bool
	 */
	public function is_http(): bool {
		return self::KIND_HTTP === $this->kind && null !== $this->status_code;
	}

	/**
	 * Returns whether the request timed out.
	 *
	 * @return bool
	 */
	public function is_timeout(): bool {
		return self::KIND_TIMEOUT === $this->kind;
	}

	/**
	 * Returns whether the request failed at the transport layer.
	 *
	 * @return bool
	 */
	public function is_transport_error(): bool {
		return self::KIND_TRANSPORT_ERROR === $this->kind;
	}

	/**
	 * Returns whether the response has a 2xx HTTP status code.
	 *
	 * @return bool
	 */
	public function is_2xx(): bool {
		return $this->is_http() && null !== $this->status_code && $this->status_code >= 200 && $this->status_code <= 299;
	}
}
