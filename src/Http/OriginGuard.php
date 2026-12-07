<?php
/**
 * Same-origin guard validating Origin, Referer, and Sec-Fetch-Site headers against WordPress site origins.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Enforces strict origin matching on public and administrative endpoints (API / SEC baseline).
 */
final class OriginGuard {

	/**
	 * Explicit allowed normalized origins (scheme://host[:port]), or null to resolve lazily from WordPress.
	 *
	 * @var string[]|null
	 */
	private ?array $allowed_origins;

	/**
	 * Optional site URL provider returning a URL or array of URLs for allowed origins.
	 *
	 * @var callable|null
	 */
	private $site_url_provider;

	/**
	 * Constructor.
	 *
	 * @param string[]|null $allowed_origins   Optional explicit allowed origin URLs.
	 * @param callable|null $site_url_provider Optional callback returning site URL string(s).
	 */
	public function __construct( ?array $allowed_origins = null, ?callable $site_url_provider = null ) {
		if ( null !== $allowed_origins ) {
			$normalized = [];
			foreach ( $allowed_origins as $candidate ) {
				if ( is_string( $candidate ) ) {
					$origin = self::normalize_origin( $candidate );
					if ( null !== $origin ) {
						$normalized[] = $origin;
					}
				}
			}
			$this->allowed_origins = array_values( array_unique( $normalized ) );
		} else {
			$this->allowed_origins = null;
		}

		$this->site_url_provider = $site_url_provider;
	}

	/**
	 * Verifies that the request originates from an allowlisted site origin.
	 *
	 * @param SecurityRequest $request                 Normalized request snapshot.
	 * @param bool            $require_origin_header   Whether at least Origin or Referer must be present (true for mutations).
	 * @return bool|SafeErrorEnvelope True when allowed, or safe 403 envelope without echoing submitted headers.
	 */
	public function verify( SecurityRequest $request, bool $require_origin_header = true ) {
		$sec_fetch_site = $request->header( 'sec-fetch-site' );
		if ( null !== $sec_fetch_site ) {
			$normalized_fetch_site = strtolower( trim( $sec_fetch_site ) );
			if ( 'cross-site' === $normalized_fetch_site ) {
				return $this->deny();
			}
		}

		$allowed = $this->resolve_allowed_origins();
		if ( [] === $allowed ) {
			return $this->deny();
		}

		$origin_header = $request->header( 'origin' );
		if ( null !== $origin_header ) {
			$normalized_origin = self::normalize_origin( $origin_header );
			if ( null === $normalized_origin || ! $this->is_origin_allowed( $normalized_origin, $allowed ) ) {
				return $this->deny();
			}

			return true;
		}

		$referer_header = $request->header( 'referer' );
		if ( null !== $referer_header && '' !== $referer_header ) {
			$normalized_referer = self::normalize_origin( $referer_header );
			if ( null === $normalized_referer || ! $this->is_origin_allowed( $normalized_referer, $allowed ) ) {
				return $this->deny();
			}

			return true;
		}

		if ( $require_origin_header ) {
			return $this->deny();
		}

		return true;
	}

	/**
	 * Normalizes a URL or origin header into canonical lowercase scheme://host[:port], rejecting invalid/null/userinfo inputs.
	 *
	 * @param string $url Raw Origin or Referer URL.
	 * @return string|null Canonical origin string or null when malformed/disallowed.
	 */
	public static function normalize_origin( string $url ): ?string {
		$trimmed = trim( $url );
		if ( '' === $trimmed || 'null' === strtolower( $trimmed ) ) {
			return null;
		}

		// Reject control characters or whitespace inside the header value.
		if ( 1 === preg_match( '/[\x00-\x20\x7f]/', $trimmed ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure-PHP origin normalization works without WordPress loaded.
		$parts = parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( '' === $host ) {
			return null;
		}

		$port_suffix = '';
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port < 1 || $port > 65535 ) {
				return null;
			}
			$is_default = ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port );
			if ( ! $is_default ) {
				$port_suffix = ':' . $port;
			}
		}

		return $scheme . '://' . $host . $port_suffix;
	}

	/**
	 * Resolves the allowlist of normalized site origins.
	 *
	 * @return string[]
	 */
	private function resolve_allowed_origins(): array {
		if ( null !== $this->allowed_origins ) {
			return $this->allowed_origins;
		}

		$candidates = [];

		if ( null !== $this->site_url_provider ) {
			$provided = ( $this->site_url_provider )();
			if ( is_string( $provided ) ) {
				$candidates[] = $provided;
			} elseif ( is_array( $provided ) ) {
				foreach ( $provided as $item ) {
					if ( is_string( $item ) ) {
						$candidates[] = $item;
					}
				}
			}
		} else {
			if ( function_exists( 'home_url' ) ) {
				$candidates[] = (string) home_url();
			}
			if ( function_exists( 'site_url' ) ) {
				$candidates[] = (string) site_url();
			}
		}

		$normalized = [];
		foreach ( $candidates as $candidate ) {
			$origin = self::normalize_origin( $candidate );
			if ( null !== $origin ) {
				$normalized[] = $origin;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Compares a normalized candidate origin against the allowlist in constant time.
	 *
	 * @param string   $candidate Normalized origin.
	 * @param string[] $allowed   Normalized allowed origins.
	 * @return bool
	 */
	private function is_origin_allowed( string $candidate, array $allowed ): bool {
		foreach ( $allowed as $expected ) {
			if ( Crypto::equals( $expected, $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns a generic secret-free origin-denial error envelope.
	 *
	 * @return SafeErrorEnvelope
	 */
	private function deny(): SafeErrorEnvelope {
		return SafeErrorEnvelope::make(
			'mc_origin_forbidden',
			Localization::translate( 'Request origin is not permitted.' ),
			403
		);
	}
}
