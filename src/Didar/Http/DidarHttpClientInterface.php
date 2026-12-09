<?php
/**
 * Server-only HTTP JSON transport interface for Didar CRM requests (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

/**
 * Executes a single non-replayed HTTPS JSON POST request with explicit timeout.
 */
interface DidarHttpClientInterface {

	/**
	 * Sends a single HTTPS POST JSON request without automatic retries or redirects.
	 *
	 * @param string $url             Full HTTPS endpoint URL including apikey query parameter.
	 * @param string $json_body       Encoded JSON request payload.
	 * @param int    $timeout_seconds Positive per-operation timeout in seconds (default 15).
	 * @return DidarHttpResponse Normalized HTTP status/body, timeout, or transport failure.
	 * @throws DidarTransportException When URL/transport invariants fail before or during dispatch.
	 */
	public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse;
}
