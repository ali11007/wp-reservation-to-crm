<?php
/**
 * WordPress server-only HTTPS JSON transport client for Didar CRM requests (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

use MahanClinic\Booking\Support\NonSecretConfig;
use Throwable;

/**
 * Executes single non-replayed, non-redirecting HTTPS POST JSON calls via wp_remote_post().
 */
final class WpDidarHttpClient implements DidarHttpClientInterface {

	/**
	 * Optional custom HTTP POST invoker callable: (string $url, array $args): mixed.
	 *
	 * @var callable|null
	 */
	private $http_post_invoker;

	/**
	 * Constructor.
	 *
	 * @param callable|null $http_post_invoker Optional override for wp_remote_post() in controlled tests.
	 */
	public function __construct( ?callable $http_post_invoker = null ) {
		$this->http_post_invoker = $http_post_invoker;
	}

	/**
	 * Executes a single HTTPS JSON POST request without redirects or automatic replay.
	 *
	 * @param string $url             Full HTTPS endpoint URL including apikey query parameter.
	 * @param string $json_body       Encoded JSON request body.
	 * @param int    $timeout_seconds Positive operation timeout in seconds (defaults to 15 if invalid).
	 * @return DidarHttpResponse
	 * @throws DidarTransportException When URL is non-HTTPS or underlying invoker throws (scrubbed).
	 */
	public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
		if ( ! self::is_valid_https_url( $url ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static safe message with scrubbed URL.
			throw DidarTransportException::non_https_url( $url );
		}

		$resolved_timeout = ( $timeout_seconds >= NonSecretConfig::MIN_DIDAR_TIMEOUT_SECONDS && $timeout_seconds <= NonSecretConfig::MAX_DIDAR_TIMEOUT_SECONDS )
			? $timeout_seconds
			: NonSecretConfig::DEFAULT_DIDAR_TIMEOUT_SECONDS;

		$args = [
			'method'      => 'POST',
			'timeout'     => $resolved_timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'blocking'    => true,
			'headers'     => [
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			],
			'body'        => $json_body,
		];

		try {
			if ( null !== $this->http_post_invoker ) {
				$raw_response = ( $this->http_post_invoker )( $url, $args );
			} elseif ( function_exists( 'wp_remote_post' ) ) {
				$raw_response = wp_remote_post( $url, $args );
			} else {
				return DidarHttpResponse::transport_error();
			}
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message and URL are redacted inside DidarTransportException.
			throw DidarTransportException::from_throwable( $exception, $url );
		}

		if ( self::is_wp_error_like( $raw_response ) ) {
			return self::is_timeout_error_object( $raw_response )
				? DidarHttpResponse::timeout()
				: DidarHttpResponse::transport_error();
		}

		if ( ! is_array( $raw_response ) ) {
			return DidarHttpResponse::transport_error();
		}

		$status_code = self::extract_status_code( $raw_response );
		if ( $status_code < 100 || $status_code > 599 ) {
			return DidarHttpResponse::transport_error();
		}

		$body = self::extract_body( $raw_response );

		return DidarHttpResponse::http( $status_code, $body );
	}

	/**
	 * Validates that the target URL uses HTTPS with a non-empty host and no control characters.
	 *
	 * @param string $url Candidate endpoint URL.
	 * @return bool
	 */
	private static function is_valid_https_url( string $url ): bool {
		$trimmed = trim( $url );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure-PHP URL validation without WP bootstrap dependency.
		$parts = parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		return 'https' === strtolower( (string) $parts['scheme'] );
	}

	/**
	 * Detects WP_Error or WP_Error-compatible error objects without coupling strictly to WP globals.
	 *
	 * @param mixed $response Raw HTTP return value.
	 * @return bool
	 */
	private static function is_wp_error_like( $response ): bool {
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			return true;
		}

		return is_object( $response )
			&& method_exists( $response, 'get_error_code' )
			&& method_exists( $response, 'get_error_message' );
	}

	/**
	 * Determines whether a WP_Error-like object represents an HTTP timeout.
	 *
	 * @param object $error WP_Error-like object.
	 * @return bool
	 */
	private static function is_timeout_error_object( object $error ): bool {
		$code    = method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
		$message = method_exists( $error, 'get_error_message' ) ? (string) $error->get_error_message() : '';

		return DidarTransportException::looks_like_timeout( $code . ' ' . $message );
	}

	/**
	 * Extracts integer HTTP status code from a WordPress HTTP response array.
	 *
	 * @param array<mixed> $response WordPress HTTP response array.
	 * @return int
	 */
	private static function extract_status_code( array $response ): int {
		if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
			return (int) wp_remote_retrieve_response_code( $response );
		}

		if ( isset( $response['response'] ) && is_array( $response['response'] ) && isset( $response['response']['code'] ) ) {
			return (int) $response['response']['code'];
		}

		return 0;
	}

	/**
	 * Extracts string response body from a WordPress HTTP response array.
	 *
	 * @param array<mixed> $response WordPress HTTP response array.
	 * @return string
	 */
	private static function extract_body( array $response ): string {
		if ( function_exists( 'wp_remote_retrieve_body' ) ) {
			return (string) wp_remote_retrieve_body( $response );
		}

		return isset( $response['body'] ) && is_string( $response['body'] ) ? $response['body'] : '';
	}
}
