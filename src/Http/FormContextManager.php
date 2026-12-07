<?php
/**
 * Opaque secure SameSite cookie context and bound form-token manager.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Issues and verifies opaque HttpOnly/Secure/SameSite browser contexts and HMAC-bound form tokens (HOLD / SEC / API).
 */
final class FormContextManager {

	/**
	 * Default opaque booking context cookie name.
	 *
	 * @var string
	 */
	public const COOKIE_NAME = 'mc_booking_ctx';

	/**
	 * Request header carrying the opaque form token bound to the context cookie.
	 *
	 * @var string
	 */
	public const FORM_TOKEN_HEADER = 'X-MC-Form-Token';

	/**
	 * Fallback request parameter carrying the opaque form token.
	 *
	 * @var string
	 */
	public const FORM_TOKEN_PARAM = 'form_token';

	/**
	 * SameSite=Lax attribute value.
	 *
	 * @var string
	 */
	public const SAMESITE_LAX = 'Lax';

	/**
	 * SameSite=Strict attribute value.
	 *
	 * @var string
	 */
	public const SAMESITE_STRICT = 'Strict';

	/**
	 * Default form token lifetime in seconds (12 hours).
	 *
	 * @var int
	 */
	public const DEFAULT_FORM_TOKEN_TTL_SECONDS = 43200;

	/**
	 * Minimum acceptable opaque cookie character length (128 bits hex = 32 chars).
	 *
	 * @var int
	 */
	private const MIN_COOKIE_LENGTH = 32;

	/**
	 * Maximum acceptable opaque cookie character length.
	 *
	 * @var int
	 */
	private const MAX_COOKIE_LENGTH = 256;

	/**
	 * Domain separation tag for bound form tokens.
	 *
	 * @var string
	 */
	private const TOKEN_DOMAIN = 'mc_form_token_v1';

	/**
	 * Optional site HMAC secret override for unit tests.
	 *
	 * @var string|null
	 */
	private ?string $hmac_secret_override;

	/**
	 * Clock callable returning current UTC Unix timestamp.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * SameSite cookie attribute ('Lax' or 'Strict').
	 *
	 * @var string
	 */
	private string $samesite;

	/**
	 * Whether cookies require the Secure flag.
	 *
	 * @var bool
	 */
	private bool $require_secure_cookie;

	/**
	 * Form token lifetime in seconds.
	 *
	 * @var int
	 */
	private int $form_token_ttl_seconds;

	/**
	 * Cookie name.
	 *
	 * @var string
	 */
	private string $cookie_name;

	/**
	 * Constructor.
	 *
	 * @param string|null   $hmac_secret_override   Optional explicit HMAC secret override.
	 * @param callable|null $clock                  Optional UTC Unix timestamp provider.
	 * @param string        $samesite               Cookie SameSite policy ('Lax' or 'Strict').
	 * @param bool          $require_secure_cookie  Whether Set-Cookie attributes enforce Secure=true.
	 * @param int           $form_token_ttl_seconds Form token TTL in seconds.
	 * @param string        $cookie_name            Cookie name override.
	 * @throws InvalidArgumentException When configuration invariants are violated.
	 */
	public function __construct(
		?string $hmac_secret_override = null,
		?callable $clock = null,
		string $samesite = self::SAMESITE_LAX,
		bool $require_secure_cookie = true,
		int $form_token_ttl_seconds = self::DEFAULT_FORM_TOKEN_TTL_SECONDS,
		string $cookie_name = self::COOKIE_NAME
	) {
		if ( ! in_array( $samesite, [ self::SAMESITE_LAX, self::SAMESITE_STRICT ], true ) ) {
			throw new InvalidArgumentException( 'Context cookie SameSite policy must be Lax or Strict.' );
		}

		if ( $form_token_ttl_seconds < 60 ) {
			throw new InvalidArgumentException( 'Form token TTL must be at least 60 seconds.' );
		}

		$trimmed_cookie = trim( $cookie_name );
		if ( '' === $trimmed_cookie ) {
			throw new InvalidArgumentException( 'Context cookie name cannot be empty.' );
		}

		$this->hmac_secret_override   = $hmac_secret_override;
		$this->clock                  = $clock ?? static function (): int {
			return time();
		};
		$this->samesite               = $samesite;
		$this->require_secure_cookie  = $require_secure_cookie;
		$this->form_token_ttl_seconds = $form_token_ttl_seconds;
		$this->cookie_name            = $trimmed_cookie;
	}

	/**
	 * Returns the configured cookie name.
	 *
	 * @return string
	 */
	public function cookie_name(): string {
		return $this->cookie_name;
	}

	/**
	 * Returns secure HttpOnly SameSite cookie attributes for PHP setcookie() / Set-Cookie headers.
	 *
	 * @param int    $expires Optional Unix expiration timestamp (0 for session cookie).
	 * @param string $path    Cookie path (defaults to '/').
	 * @return array{expires:int,path:string,secure:bool,httponly:bool,samesite:string}
	 */
	public function build_cookie_attributes( int $expires = 0, string $path = '/' ): array {
		return [
			'expires'  => $expires >= 0 ? $expires : 0,
			'path'     => '' !== trim( $path ) ? $path : '/',
			'secure'   => $this->require_secure_cookie,
			'httponly' => true,
			'samesite' => $this->samesite,
		];
	}

	/**
	 * Mints a fresh opaque context cookie secret, its BINARY(32) context_hash, and a bound form token.
	 *
	 * @param int    $cookie_expires Optional cookie expiration Unix timestamp (0 for browser session).
	 * @param string $path           Cookie path.
	 * @return array{
	 *     context:FormContext,
	 *     raw_cookie_value:string,
	 *     cookie_name:string,
	 *     cookie_attributes:array{expires:int,path:string,secure:bool,httponly:bool,samesite:string},
	 *     form_token:string
	 * }
	 */
	public function issue_context( int $cookie_expires = 0, string $path = '/' ): array {
		$raw_cookie   = Crypto::generate_token( Crypto::DEFAULT_TOKEN_BYTES );
		$context_hash = $this->derive_context_hash( $raw_cookie );
		$context      = new FormContext( $context_hash, true );
		$form_token   = $this->issue_form_token( $context_hash );

		return [
			'context'           => $context,
			'raw_cookie_value'  => $raw_cookie,
			'cookie_name'       => $this->cookie_name,
			'cookie_attributes' => $this->build_cookie_attributes( $cookie_expires, $path ),
			'form_token'        => $form_token,
		];
	}

	/**
	 * Derives the BINARY(32) context_hash from a validated raw opaque cookie value.
	 *
	 * @param string $raw_cookie Opaque cookie value.
	 * @return string 32-byte binary context_hash.
	 */
	public function derive_context_hash( string $raw_cookie ): string {
		$secret = Crypto::resolve_site_hmac_secret( $this->hmac_secret_override );

		return Crypto::derive_context_hash( $raw_cookie, $secret );
	}

	/**
	 * Issues an opaque form token cryptographically bound to the supplied BINARY(32) context_hash.
	 *
	 * @param string $context_hash 32-byte binary context_hash.
	 * @return string Opaque bound form token.
	 * @throws InvalidArgumentException When context_hash is not 32 binary bytes.
	 */
	public function issue_form_token( string $context_hash ): string {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			throw new InvalidArgumentException( 'Context hash must be 32 binary bytes when issuing a form token.' );
		}

		$now        = (int) ( $this->clock )();
		$expires_at = $now + $this->form_token_ttl_seconds;
		$nonce      = Crypto::generate_token( 16 );
		$expires    = dechex( $expires_at );
		$secret     = Crypto::resolve_site_hmac_secret( $this->hmac_secret_override );
		$payload    = self::TOKEN_DOMAIN . '|' . $context_hash . '|' . $expires . '|' . $nonce;
		$signature  = Crypto::hmac_sha256_hex( $payload, $secret );

		return $expires . '.' . $nonce . '.' . $signature;
	}

	/**
	 * Verifies a presented form token against the caller's derived BINARY(32) context_hash and clock.
	 *
	 * @param string $presented_token Untrusted form token from header or body.
	 * @param string $context_hash    32-byte binary context_hash derived from the request cookie.
	 * @return bool
	 */
	public function verify_form_token( string $presented_token, string $context_hash ): bool {
		if ( '' === $presented_token || Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			return false;
		}

		$parts = explode( '.', $presented_token );
		if ( 3 !== count( $parts ) ) {
			return false;
		}

		[ $expires_hex, $nonce, $signature ] = $parts;

		if ( '' === $expires_hex || strlen( $expires_hex ) > 14 || ! ctype_xdigit( $expires_hex ) ) {
			return false;
		}

		if ( 32 !== strlen( $nonce ) || ! ctype_xdigit( $nonce ) ) {
			return false;
		}

		if ( 64 !== strlen( $signature ) || ! ctype_xdigit( $signature ) ) {
			return false;
		}

		$expires_at = (int) hexdec( $expires_hex );
		$now        = (int) ( $this->clock )();
		if ( $expires_at < $now ) {
			return false;
		}

		$secret   = Crypto::resolve_site_hmac_secret( $this->hmac_secret_override );
		$payload  = self::TOKEN_DOMAIN . '|' . $context_hash . '|' . strtolower( $expires_hex ) . '|' . strtolower( $nonce );
		$expected = Crypto::hmac_sha256_hex( $payload, $secret );

		return Crypto::equals( $expected, strtolower( $signature ) );
	}

	/**
	 * Verifies the opaque context cookie and (when required) the bound form token on an incoming request.
	 *
	 * @param SecurityRequest $request            Normalized request snapshot.
	 * @param bool            $require_form_token Whether a valid context-bound form token is also mandatory.
	 * @return FormContext|SafeErrorEnvelope Verified context or secret-free 403 error envelope.
	 */
	public function verify_context( SecurityRequest $request, bool $require_form_token = true ) {
		$raw_cookie = $request->cookie( $this->cookie_name );
		if ( null === $raw_cookie || ! self::is_valid_opaque_cookie_format( $raw_cookie ) ) {
			return SafeErrorEnvelope::make(
				'mc_context_invalid',
				Localization::translate( 'Your booking session is missing or invalid. Please reload the page.' ),
				403
			);
		}

		$context_hash = $this->derive_context_hash( $raw_cookie );

		if ( $require_form_token ) {
			$presented = $this->extract_form_token( $request );
			if ( null === $presented || ! $this->verify_form_token( $presented, $context_hash ) ) {
				return SafeErrorEnvelope::make(
					'mc_form_token_invalid',
					Localization::translate( 'Security verification failed. Please refresh the page and try again.' ),
					403
				);
			}
		}

		return new FormContext( $context_hash, false );
	}

	/**
	 * Validates the syntactic shape of an opaque hex context cookie before hashing.
	 *
	 * @param string $cookie_value Untrusted cookie value.
	 * @return bool
	 */
	public static function is_valid_opaque_cookie_format( string $cookie_value ): bool {
		$length = strlen( $cookie_value );
		if ( $length < self::MIN_COOKIE_LENGTH || $length > self::MAX_COOKIE_LENGTH ) {
			return false;
		}

		return ctype_xdigit( $cookie_value );
	}

	/**
	 * Extracts the presented form token from header or fallback parameter.
	 *
	 * @param SecurityRequest $request Normalized request snapshot.
	 * @return string|null
	 */
	private function extract_form_token( SecurityRequest $request ): ?string {
		$from_header = $request->header( self::FORM_TOKEN_HEADER );
		if ( null !== $from_header && '' !== $from_header ) {
			return $from_header;
		}

		$from_param = $request->param( self::FORM_TOKEN_PARAM );
		if ( is_string( $from_param ) && '' !== trim( $from_param ) ) {
			return trim( $from_param );
		}

		return null;
	}
}
