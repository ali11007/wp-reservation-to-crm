<?php
/**
 * HTTPS transport enforcement guard for public and administrative booking endpoints.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Enforces HTTPS on booking API and form-context boundaries (API / SEC baseline).
 */
final class HttpsGuard {

	/**
	 * Optional callable override evaluating whether a request is HTTPS: (SecurityRequest): bool.
	 *
	 * @var callable|null
	 */
	private $https_checker;

	/**
	 * Whether HTTPS enforcement is active.
	 *
	 * @var bool
	 */
	private bool $enforce;

	/**
	 * Constructor.
	 *
	 * @param callable|null $https_checker Optional custom HTTPS predicate receiving SecurityRequest.
	 * @param bool          $enforce       Whether to reject non-HTTPS requests (default true).
	 */
	public function __construct( ?callable $https_checker = null, bool $enforce = true ) {
		$this->https_checker = $https_checker;
		$this->enforce       = $enforce;
	}

	/**
	 * Verifies that the incoming request is over HTTPS.
	 *
	 * @param SecurityRequest $request Normalized request snapshot.
	 * @return bool|SafeErrorEnvelope True when permitted, or safe 403 envelope when denied.
	 */
	public function verify( SecurityRequest $request ) {
		if ( ! $this->enforce ) {
			return true;
		}

		$is_https = null !== $this->https_checker
			? (bool) ( $this->https_checker )( $request )
			: $request->is_https();

		if ( $is_https ) {
			return true;
		}

		return SafeErrorEnvelope::make(
			'mc_https_required',
			Localization::translate( 'HTTPS is required for booking requests.' ),
			403
		);
	}

	/**
	 * Detects HTTPS from WordPress is_ssl() or authoritative server variables without trusting spoofable proxy headers.
	 *
	 * @param array<string, mixed> $server Server variables array.
	 * @return bool
	 */
	public static function detect_https_from_server( array $server ): bool {
		if ( function_exists( 'is_ssl' ) && is_ssl() ) {
			return true;
		}

		if ( isset( $server['HTTPS'] ) && is_string( $server['HTTPS'] ) ) {
			$https = strtolower( trim( $server['HTTPS'] ) );
			if ( 'on' === $https || '1' === $https ) {
				return true;
			}
		}

		if ( isset( $server['REQUEST_SCHEME'] ) && is_string( $server['REQUEST_SCHEME'] ) ) {
			if ( 'https' === strtolower( trim( $server['REQUEST_SCHEME'] ) ) ) {
				return true;
			}
		}

		if ( isset( $server['SERVER_PORT'] ) && 443 === (int) $server['SERVER_PORT'] ) {
			return true;
		}

		return false;
	}
}
