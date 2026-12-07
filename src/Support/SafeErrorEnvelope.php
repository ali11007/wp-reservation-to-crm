<?php
/**
 * Secret-free error envelope for REST and administrative boundaries.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Normalizes application and infrastructure errors into safe, localized, redacted envelopes.
 */
final class SafeErrorEnvelope {

	/**
	 * Sensitive field/key fragments excluded from public and admin error metadata.
	 *
	 * @var string[]
	 */
	private const SENSITIVE_KEY_TOKENS = [
		'apikey',
		'api_key',
		'ciphertext',
		'token',
		'context_hash',
		'context',
		'nonce',
		'secret',
		'password',
		'authorization',
		'cookie',
		'raw_response',
		'raw_error',
		'trace',
		'stack',
		'sql',
		'query',
		'mobile',
		'phone',
		'person_id',
		'deal_id',
		'didar_key',
		'owner_id',
		'pipeline_id',
		'stage_id',
		'first_name',
		'last_name',
		'full_name',
		'customer',
		'patient',
		'payload',
		'body',
		'headers',
		'captcha',
		'challenge',
		'answer',
		'encrypted_mobile',
		'session',
	];

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Safe human-readable localized error message.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * HTTP status code (400-599).
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Redacted extra error metadata.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @param string               $code    Safe machine error code.
	 * @param string               $message Safe localized message.
	 * @param int                  $status  HTTP status code (400-599).
	 * @param array<string, mixed> $data    Additional metadata to redact.
	 * @throws InvalidArgumentException When code/message is empty or status is outside 400-599.
	 */
	private function __construct( string $code, string $message, int $status, array $data ) {
		$trimmed_code = trim( $code );
		if ( '' === $trimmed_code ) {
			throw new InvalidArgumentException( 'Error envelope code cannot be empty.' );
		}

		$trimmed_message = trim( $message );
		if ( '' === $trimmed_message ) {
			throw new InvalidArgumentException( 'Error envelope message cannot be empty.' );
		}

		if ( $status < 400 || $status > 599 ) {
			throw new InvalidArgumentException( 'Error envelope HTTP status must be between 400 and 599.' );
		}

		$this->code    = $trimmed_code;
		$this->message = self::scrub_query_secrets( $trimmed_message );
		$this->status  = $status;
		$this->data    = self::redact_array( $data );
	}

	/**
	 * Creates a safe error envelope with explicit code, message, HTTP status, and redacted metadata.
	 *
	 * @param string               $code    Safe error code.
	 * @param string               $message Safe human-readable message.
	 * @param int                  $status  HTTP status code (400-599).
	 * @param array<string, mixed> $data    Optional extra metadata (secrets stripped automatically).
	 * @return self
	 */
	public static function make( string $code, string $message, int $status = 400, array $data = [] ): self {
		return new self( $code, $message, $status, $data );
	}

	/**
	 * Creates a generic localized internal error envelope without exposing diagnostics or secrets.
	 *
	 * @param string|null $message Optional safe override message.
	 * @param int         $status  HTTP error status (default 500).
	 * @return self
	 */
	public static function internal_error( ?string $message = null, int $status = 500 ): self {
		$safe_message = null !== $message && '' !== trim( $message )
			? $message
			: Localization::translate( 'An internal error occurred. Please try again.' );

		return new self( 'internal_error', $safe_message, $status, [] );
	}

	/**
	 * Converts an internal exception into a safe error envelope while discarding raw exception messages and traces.
	 *
	 * @param Throwable   $exception    Captured throwable (never exposed in message/data).
	 * @param string      $code         Safe public/admin error code.
	 * @param string|null $safe_message Safe localized message; defaults to generic internal error text.
	 * @param int         $status       HTTP error status (default 500).
	 * @return self
	 */
	public static function from_throwable(
		Throwable $exception,
		string $code = 'internal_error',
		?string $safe_message = null,
		int $status = 500
	): self {
		unset( $exception );

		$message = null !== $safe_message && '' !== trim( $safe_message )
			? $safe_message
			: Localization::translate( 'An internal error occurred. Please try again.' );

		return new self( $code, $message, $status, [] );
	}

	/**
	 * Returns the safe machine error code.
	 *
	 * @return string
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Returns the safe localized error message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Returns the HTTP status code.
	 *
	 * @return int
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Returns the redacted extra metadata array (without 'status').
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Serializes the envelope into the canonical WordPress REST error payload array.
	 *
	 * @return array{code:string,message:string,data:array<string,mixed>}
	 */
	public function to_array(): array {
		return [
			'code'    => $this->code,
			'message' => $this->message,
			'data'    => array_merge(
				$this->data,
				[ 'status' => $this->status ]
			),
		];
	}

	/**
	 * Converts the envelope into a WordPress WP_Error instance.
	 *
	 * @return \WP_Error
	 * @throws RuntimeException When WP_Error is not loaded.
	 */
	public function to_wp_error() {
		if ( ! class_exists( '\\WP_Error' ) ) {
			throw new RuntimeException( 'WP_Error class is unavailable outside WordPress.' );
		}

		return new \WP_Error(
			$this->code,
			$this->message,
			array_merge(
				$this->data,
				[ 'status' => $this->status ]
			)
		);
	}

	/**
	 * Recursively strips sensitive keys and scrubs URL apikey query secrets from metadata arrays.
	 *
	 * @param array<mixed> $data Raw metadata array.
	 * @return array<mixed> Redacted array.
	 */
	private static function redact_array( array $data ): array {
		$cleaned = [];

		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::is_sensitive_key( $key ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$cleaned[ $key ] = self::redact_array( $value );
				continue;
			}

			if ( is_string( $value ) ) {
				$cleaned[ $key ] = self::scrub_query_secrets( $value );
				continue;
			}

			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
				$cleaned[ $key ] = $value;
			}
		}

		return $cleaned;
	}

	/**
	 * Checks whether an array key matches any sensitive/secret token name.
	 *
	 * @param string $key Array key.
	 * @return bool
	 */
	private static function is_sensitive_key( string $key ): bool {
		$snake      = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key );
		$base       = is_string( $snake ) ? $snake : $key;
		$normalized = strtolower( str_replace( '-', '_', $base ) );

		foreach ( self::SENSITIVE_KEY_TOKENS as $sensitive ) {
			if ( false !== strpos( $normalized, $sensitive ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Scrubs query-string credential values (such as Didar apikey=...) from arbitrary strings.
	 *
	 * @param string $value Input string.
	 * @return string Scrubbed string.
	 */
	private static function scrub_query_secrets( string $value ): string {
		$scrubbed = preg_replace(
			'/([?&](?:api_?key|form_?token|hold_?token|commit_?token|token|secret|password)=)[^&\s#]+/i',
			'$1[REDACTED]',
			$value
		);
		$current  = is_string( $scrubbed ) ? $scrubbed : $value;

		$scrubbed = preg_replace(
			'/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i',
			'$1 [REDACTED]',
			$current
		);

		return is_string( $scrubbed ) ? $scrubbed : $current;
	}
}
