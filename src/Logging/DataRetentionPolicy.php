<?php
/**
 * Data-retention boundary and encrypted incident-mobile handler (SEC-004, SEC-008, BR-031).
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\NonSecretConfig;
use RuntimeException;

/**
 * Enforces zero customer/booking persistence and permits only 30-day encrypted normalized mobile on Person/Deal failures.
 */
final class DataRetentionPolicy {

	/**
	 * Incident category for Didar Person lookup/create failures.
	 *
	 * @var string
	 */
	public const INCIDENT_PERSON_FAILURE = 'didar_person_failure';

	/**
	 * Incident category for Didar Deal creation failures.
	 *
	 * @var string
	 */
	public const INCIDENT_DEAL_FAILURE = 'didar_deal_failure';

	/**
	 * Incident categories permitted to retain encrypted normalized mobile for 30-day follow-up (SEC-008 / BR-031).
	 *
	 * @var string[]
	 */
	public const ALLOWED_MOBILE_INCIDENT_TYPES = [
		self::INCIDENT_PERSON_FAILURE,
		self::INCIDENT_DEAL_FAILURE,
	];

	/**
	 * Retention duration in days for Person/Deal failure incident records.
	 *
	 * @var int
	 */
	public const INCIDENT_RETENTION_DAYS = NonSecretConfig::INCIDENT_LOG_RETENTION_DAYS;

	/**
	 * Authenticated encryption cipher used for incident mobile storage.
	 *
	 * @var string
	 */
	private const CIPHER_METHOD = 'aes-256-gcm';

	/**
	 * Binary length of GCM initialization vector.
	 *
	 * @var int
	 */
	private const IV_BYTES = 12;

	/**
	 * Binary length of GCM authentication tag.
	 *
	 * @var int
	 */
	private const TAG_BYTES = 16;

	/**
	 * Ciphertext envelope version prefix.
	 *
	 * @var string
	 */
	private const CIPHER_PREFIX = 'v1:';

	/**
	 * Domain-separation context string for key derivation and GCM AAD.
	 *
	 * @var string
	 */
	private const KEY_DOMAIN = 'mc_incident_mobile_v1';

	/**
	 * Optional explicit secret override for pure unit tests.
	 *
	 * @var string|null
	 */
	private ?string $secret_override;

	/**
	 * Constructor.
	 *
	 * @param string|null $secret_override Optional encryption master secret override.
	 */
	public function __construct( ?string $secret_override = null ) {
		$this->secret_override = $secret_override;
	}

	/**
	 * Returns whether an incident type is permitted to retain an encrypted normalized mobile.
	 *
	 * @param string $incident_type Incident category identifier.
	 * @return bool
	 */
	public static function is_mobile_retention_allowed( string $incident_type ): bool {
		return in_array( $incident_type, self::ALLOWED_MOBILE_INCIDENT_TYPES, true );
	}

	/**
	 * Validates that a mobile string is strictly normalized E.164 format (+[1-9] followed by 7-14 digits).
	 *
	 * @param string $mobile Candidate normalized mobile string.
	 * @return bool
	 */
	public static function is_valid_normalized_mobile( string $mobile ): bool {
		return 1 === preg_match( '/^\+[1-9][0-9]{7,14}$/', $mobile );
	}

	/**
	 * Computes the authoritative UTC expiration timestamp (+30 days) for an incident record.
	 *
	 * @param DateTimeImmutable $occurred_at_utc Incident timestamp.
	 * @return DateTimeImmutable UTC expiration timestamp.
	 */
	public static function compute_incident_expiry_utc( DateTimeImmutable $occurred_at_utc ): DateTimeImmutable {
		$utc = $occurred_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );

		return $utc->modify( '+' . self::INCIDENT_RETENTION_DAYS . ' days' );
	}

	/**
	 * Determines whether an incident record has expired relative to the supplied UTC reference instant.
	 *
	 * @param DateTimeImmutable $expires_at_utc Stored expiration instant.
	 * @param DateTimeImmutable $now_utc        Current UTC instant.
	 * @return bool
	 */
	public static function is_incident_expired( DateTimeImmutable $expires_at_utc, DateTimeImmutable $now_utc ): bool {
		$utc = new DateTimeZone( 'UTC' );

		return $expires_at_utc->setTimezone( $utc ) <= $now_utc->setTimezone( $utc );
	}

	/**
	 * Encrypts a normalized E.164 mobile solely for permitted Person/Deal failure incidents using AES-256-GCM.
	 *
	 * @param string $normalized_mobile Strict E.164 mobile (e.g. +989121234567).
	 * @param string $incident_type     Permitted Person/Deal failure incident category.
	 * @return string Versioned authenticated ciphertext envelope.
	 * @throws InvalidArgumentException When incident_type is disallowed or mobile is not normalized E.164.
	 * @throws RuntimeException When OpenSSL encryption or master key resolution fails.
	 */
	public function encrypt_incident_mobile( string $normalized_mobile, string $incident_type ): string {
		if ( ! self::is_mobile_retention_allowed( $incident_type ) ) {
			throw new InvalidArgumentException( 'Mobile retention is permitted only for Person/Deal failure incidents.' );
		}

		if ( ! self::is_valid_normalized_mobile( $normalized_mobile ) ) {
			throw new InvalidArgumentException( 'Incident retention requires a normalized E.164 mobile number.' );
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			throw new RuntimeException( 'OpenSSL extension is required for incident mobile encryption.' );
		}

		$key = $this->derive_encryption_key();
		$iv  = Crypto::random_bytes( self::IV_BYTES );
		$tag = '';
		$aad = self::KEY_DOMAIN . '|' . $incident_type;

		$ciphertext = openssl_encrypt(
			$normalized_mobile,
			self::CIPHER_METHOD,
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad,
			self::TAG_BYTES
		);

		if ( ! is_string( $ciphertext ) || '' === $ciphertext || self::TAG_BYTES !== strlen( $tag ) ) {
			throw new RuntimeException( 'Failed to encrypt incident mobile.' );
		}

		return self::CIPHER_PREFIX . bin2hex( $iv . $tag . $ciphertext );
	}

	/**
	 * Decrypts an encrypted incident mobile for authorized follow-up tooling.
	 *
	 * @param string $encoded_ciphertext Ciphertext produced by encrypt_incident_mobile().
	 * @param string $incident_type      Original incident category bound in GCM AAD.
	 * @return string Decrypted normalized E.164 mobile.
	 * @throws InvalidArgumentException When incident_type is disallowed or ciphertext format/tag is invalid.
	 * @throws RuntimeException When OpenSSL decryption or key resolution fails.
	 */
	public function decrypt_incident_mobile( string $encoded_ciphertext, string $incident_type ): string {
		if ( ! self::is_mobile_retention_allowed( $incident_type ) ) {
			throw new InvalidArgumentException( 'Mobile retention is permitted only for Person/Deal failure incidents.' );
		}

		if ( 0 !== strpos( $encoded_ciphertext, self::CIPHER_PREFIX ) ) {
			throw new InvalidArgumentException( 'Unsupported encrypted incident mobile format.' );
		}

		$hex_payload = substr( $encoded_ciphertext, strlen( self::CIPHER_PREFIX ) );
		if ( '' === $hex_payload || 0 !== ( strlen( $hex_payload ) % 2 ) || ! ctype_xdigit( $hex_payload ) ) {
			throw new InvalidArgumentException( 'Malformed encrypted incident mobile payload.' );
		}

		$binary = hex2bin( $hex_payload );
		if ( ! is_string( $binary ) || strlen( $binary ) <= ( self::IV_BYTES + self::TAG_BYTES ) ) {
			throw new InvalidArgumentException( 'Truncated encrypted incident mobile payload.' );
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			throw new RuntimeException( 'OpenSSL extension is required for incident mobile decryption.' );
		}

		$iv         = substr( $binary, 0, self::IV_BYTES );
		$tag        = substr( $binary, self::IV_BYTES, self::TAG_BYTES );
		$ciphertext = substr( $binary, self::IV_BYTES + self::TAG_BYTES );
		$key        = $this->derive_encryption_key();
		$aad        = self::KEY_DOMAIN . '|' . $incident_type;

		$plaintext = openssl_decrypt(
			$ciphertext,
			self::CIPHER_METHOD,
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad
		);

		if ( ! is_string( $plaintext ) || ! self::is_valid_normalized_mobile( $plaintext ) ) {
			throw new InvalidArgumentException( 'Failed to authenticate encrypted incident mobile.' );
		}

		return $plaintext;
	}

	/**
	 * Builds a strictly redacted, retention-compliant incident record.
	 *
	 * @param string               $incident_type     Incident category string.
	 * @param string               $safe_code         Safe machine error code.
	 * @param DateTimeImmutable    $occurred_at_utc   UTC timestamp when the incident occurred.
	 * @param string|null          $normalized_mobile Optional normalized E.164 mobile (permitted only on Person/Deal failures).
	 * @param array<string, mixed> $context           Optional structured metadata (automatically redacted).
	 * @return array{
	 *     incident_type:string,
	 *     error_code:string,
	 *     occurred_at_utc:string,
	 *     expires_at_utc:string,
	 *     encrypted_mobile:?string,
	 *     context:array<mixed>
	 * }
	 * @throws InvalidArgumentException When incident_type/safe_code is empty or mobile is supplied for a disallowed category.
	 */
	public function prepare_incident_record(
		string $incident_type,
		string $safe_code,
		DateTimeImmutable $occurred_at_utc,
		?string $normalized_mobile = null,
		array $context = []
	): array {
		$trimmed_type = trim( $incident_type );
		if ( '' === $trimmed_type ) {
			throw new InvalidArgumentException( 'Incident type cannot be empty.' );
		}

		$trimmed_code = trim( $safe_code );
		if ( '' === $trimmed_code ) {
			throw new InvalidArgumentException( 'Incident error code cannot be empty.' );
		}

		$encrypted_mobile = null;
		if ( null !== $normalized_mobile ) {
			$encrypted_mobile = $this->encrypt_incident_mobile( $normalized_mobile, $trimmed_type );
		}

		$utc_occurred = $occurred_at_utc->setTimezone( new DateTimeZone( 'UTC' ) );
		$expires_at   = self::compute_incident_expiry_utc( $utc_occurred );

		return [
			'incident_type'    => $trimmed_type,
			'error_code'       => $trimmed_code,
			'occurred_at_utc'  => $utc_occurred->format( 'Y-m-d\TH:i:s.u\Z' ),
			'expires_at_utc'   => $expires_at->format( 'Y-m-d\TH:i:s.u\Z' ),
			'encrypted_mobile' => $encrypted_mobile,
			'context'          => RedactionPolicy::redact_array( $context ),
		];
	}

	/**
	 * Derives a 256-bit AES key from the site secret using HMAC-SHA256 domain separation.
	 *
	 * @return string 32-byte binary key.
	 */
	private function derive_encryption_key(): string {
		$master = Crypto::resolve_site_hmac_secret( $this->secret_override );

		return hash_hmac( 'sha256', self::KEY_DOMAIN, $master, true );
	}
}
