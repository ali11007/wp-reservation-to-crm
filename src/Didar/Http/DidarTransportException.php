<?php
/**
 * Secret-redacted transport exception for Didar HTTPS requests (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

use MahanClinic\Booking\Logging\RedactionPolicy;
use RuntimeException;
use Throwable;

/**
 * Ensures any transport-level exception scrubs query secrets, API keys, and mobile PII before escaping.
 */
final class DidarTransportException extends RuntimeException {

	/**
	 * Non-HTTPS or malformed Didar endpoint URL.
	 *
	 * @var string
	 */
	public const CODE_NON_HTTPS_URL = 'didar_non_https_url';

	/**
	 * JSON serialization failure for outbound Didar payload.
	 *
	 * @var string
	 */
	public const CODE_JSON_ENCODE_FAILED = 'didar_json_encode_failed';

	/**
	 * Transport timeout reached while awaiting Didar HTTP response.
	 *
	 * @var string
	 */
	public const CODE_TIMEOUT = 'didar_transport_timeout';

	/**
	 * Transport-level network/client exception without confirmed HTTP outcome.
	 *
	 * @var string
	 */
	public const CODE_TRANSPORT_ERROR = 'didar_transport_error';

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Redacted endpoint URL without query string or credentials.
	 *
	 * @var string
	 */
	private string $redacted_url;

	/**
	 * Whether this transport failure represents a request timeout.
	 *
	 * @var bool
	 */
	private bool $is_timeout;

	/**
	 * Constructor.
	 *
	 * @param string $message      Safe or scrubbed diagnostic message.
	 * @param string $error_code   Machine error code.
	 * @param string $redacted_url Endpoint URL scrubbed of query parameters.
	 * @param bool   $is_timeout   Whether the failure was a timeout.
	 * @param int    $numeric_code Numeric error code.
	 */
	private function __construct(
		string $message,
		string $error_code,
		string $redacted_url = '',
		bool $is_timeout = false,
		int $numeric_code = 0
	) {
		$scrubbed_message = RedactionPolicy::redact_string( $message );
		$scrubbed_url     = RedactionPolicy::redact_url( $redacted_url );

		// Never link raw upstream Throwable as $previous so stack/exception strings never leak query secrets.
		parent::__construct( $scrubbed_message, $numeric_code );
		$this->error_code   = $error_code;
		$this->redacted_url = $scrubbed_url;
		$this->is_timeout   = $is_timeout;
	}

	/**
	 * Normalizes an arbitrary transport Throwable into a secret-redacted DidarTransportException.
	 *
	 * @param Throwable $exception    Captured transport exception (never retained as previous).
	 * @param string    $endpoint_url Target endpoint URL (query string scrubbed automatically).
	 * @param bool      $is_timeout   Optional explicit timeout override.
	 * @return self
	 */
	public static function from_throwable( Throwable $exception, string $endpoint_url = '', bool $is_timeout = false ): self {
		$detected_timeout = $is_timeout || self::looks_like_timeout( $exception->getMessage() );
		$scrubbed_url     = RedactionPolicy::redact_url( $endpoint_url );
		$scrubbed_detail  = RedactionPolicy::redact_string( $exception->getMessage() );

		$message = '' !== $scrubbed_url
			? sprintf( 'Didar HTTP transport failed for %s: %s', $scrubbed_url, $scrubbed_detail )
			: sprintf( 'Didar HTTP transport failed: %s', $scrubbed_detail );

		return new self(
			$message,
			$detected_timeout ? self::CODE_TIMEOUT : self::CODE_TRANSPORT_ERROR,
			$scrubbed_url,
			$detected_timeout,
			(int) $exception->getCode()
		);
	}

	/**
	 * Builds an exception when an outbound Didar URL is not strictly HTTPS.
	 *
	 * @param string $endpoint_url Candidate URL (query string scrubbed automatically).
	 * @return self
	 */
	public static function non_https_url( string $endpoint_url = '' ): self {
		return new self(
			'Didar HTTP transport requires a valid HTTPS endpoint URL.',
			self::CODE_NON_HTTPS_URL,
			$endpoint_url,
			false,
			400
		);
	}

	/**
	 * Builds an exception when JSON encoding of an outbound request payload fails.
	 *
	 * @param string $endpoint_url Target endpoint URL (query string scrubbed automatically).
	 * @return self
	 */
	public static function json_encode_failed( string $endpoint_url = '' ): self {
		return new self(
			'Failed to encode Didar JSON request body.',
			self::CODE_JSON_ENCODE_FAILED,
			$endpoint_url,
			false,
			500
		);
	}

	/**
	 * Returns safe machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Returns endpoint URL scrubbed of query secrets and userinfo.
	 *
	 * @return string
	 */
	public function redacted_url(): string {
		return $this->redacted_url;
	}

	/**
	 * Returns whether the transport failure was a timeout.
	 *
	 * @return bool
	 */
	public function is_timeout(): bool {
		return $this->is_timeout;
	}

	/**
	 * Detects common PHP/cURL/WordPress timeout descriptions from exception messages.
	 *
	 * @param string $raw_message Raw exception message.
	 * @return bool
	 */
	public static function looks_like_timeout( string $raw_message ): bool {
		return 1 === preg_match( '/\b(timed?\s*out|timeout|curl\s*error\s*28|operation_timedout)\b/i', $raw_message );
	}
}
