<?php
/**
 * Immutable structured, redacted diagnostic incident entry.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Uuid;
use RuntimeException;

/**
 * Represents a single redacted diagnostic incident with explicit UTC timestamps and optional 30-day encrypted mobile.
 */
final class IncidentEntry {

	/**
	 * Informational diagnostic severity.
	 *
	 * @var string
	 */
	public const SEVERITY_INFO = 'info';

	/**
	 * Warning diagnostic severity.
	 *
	 * @var string
	 */
	public const SEVERITY_WARNING = 'warning';

	/**
	 * Error diagnostic severity.
	 *
	 * @var string
	 */
	public const SEVERITY_ERROR = 'error';

	/**
	 * Critical alert diagnostic severity.
	 *
	 * @var string
	 */
	public const SEVERITY_CRITICAL = 'critical';

	/**
	 * Allowlisted severity levels.
	 *
	 * @var string[]
	 */
	public const ALLOWED_SEVERITIES = [
		self::SEVERITY_INFO,
		self::SEVERITY_WARNING,
		self::SEVERITY_ERROR,
		self::SEVERITY_CRITICAL,
	];

	/**
	 * Canonical UTC ISO 8601 microsecond timestamp format.
	 *
	 * @var string
	 */
	public const UTC_ISO_FORMAT = 'Y-m-d\TH:i:s.u\Z';

	/**
	 * Unique canonical UUID v4 identifier for this incident entry.
	 *
	 * @var string
	 */
	private string $incident_id;

	/**
	 * Incident category identifier (e.g. didar_person_failure, didar_deal_failure, maintenance_failure).
	 *
	 * @var string
	 */
	private string $incident_type;

	/**
	 * Severity level.
	 *
	 * @var string
	 */
	private string $severity;

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Redacted human-readable diagnostic summary.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * UTC timestamp when the incident occurred.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $occurred_at_utc;

	/**
	 * UTC timestamp when the incident record expires for retention cleanup.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at_utc;

	/**
	 * Optional validated WordPress site IANA timezone string (display/diagnostics metadata only).
	 *
	 * @var string|null
	 */
	private ?string $site_timezone;

	/**
	 * Optional encrypted normalized E.164 mobile (permitted only on Person/Deal failures).
	 *
	 * @var string|null
	 */
	private ?string $encrypted_mobile;

	/**
	 * Redacted structured context metadata.
	 *
	 * @var array<mixed>
	 */
	private array $context;

	/**
	 * Constructor.
	 *
	 * @param string            $incident_id      Canonical UUID string.
	 * @param string            $incident_type    Incident category.
	 * @param string            $severity         Allowlisted severity level.
	 * @param string            $error_code       Safe machine error code.
	 * @param string            $message          Summary message (automatically scrubbed).
	 * @param DateTimeImmutable $occurred_at_utc  UTC occurrence instant.
	 * @param DateTimeImmutable $expires_at_utc   UTC expiration instant.
	 * @param string|null       $site_timezone    Optional site IANA timezone string.
	 * @param string|null       $encrypted_mobile Optional encrypted normalized mobile.
	 * @param array<mixed>      $context          Structured metadata (automatically redacted).
	 * @throws InvalidArgumentException When invariants fail (invalid UUID, severity, disallowed mobile retention, or non-encrypted mobile).
	 */
	public function __construct(
		string $incident_id,
		string $incident_type,
		string $severity,
		string $error_code,
		string $message,
		DateTimeImmutable $occurred_at_utc,
		DateTimeImmutable $expires_at_utc,
		?string $site_timezone = null,
		?string $encrypted_mobile = null,
		array $context = []
	) {
		if ( ! Uuid::is_valid( $incident_id ) ) {
			throw new InvalidArgumentException( 'Incident ID must be a valid canonical UUID.' );
		}

		$trimmed_type = trim( $incident_type );
		if ( '' === $trimmed_type ) {
			throw new InvalidArgumentException( 'Incident type cannot be empty.' );
		}

		if ( ! in_array( $severity, self::ALLOWED_SEVERITIES, true ) ) {
			throw new InvalidArgumentException( 'Unsupported incident severity level.' );
		}

		$trimmed_code = trim( $error_code );
		if ( '' === $trimmed_code ) {
			throw new InvalidArgumentException( 'Incident error code cannot be empty.' );
		}

		if ( null !== $encrypted_mobile ) {
			if ( ! DataRetentionPolicy::is_mobile_retention_allowed( $trimmed_type ) ) {
				throw new InvalidArgumentException( 'Encrypted mobile retention is permitted only for Person/Deal failure incidents.' );
			}

			if ( 0 !== strpos( $encrypted_mobile, 'v1:' ) ) {
				throw new InvalidArgumentException( 'Incident mobile must be encrypted before storage.' );
			}
		}

		$utc                    = new DateTimeZone( 'UTC' );
		$this->incident_id      = Uuid::normalize( $incident_id );
		$this->incident_type    = $trimmed_type;
		$this->severity         = $severity;
		$this->error_code       = $trimmed_code;
		$this->message          = RedactionPolicy::redact_string( trim( $message ) );
		$this->occurred_at_utc  = $occurred_at_utc->setTimezone( $utc );
		$this->expires_at_utc   = $expires_at_utc->setTimezone( $utc );
		$this->site_timezone    = null !== $site_timezone && '' !== trim( $site_timezone )
			? trim( $site_timezone )
			: null;
		$this->encrypted_mobile = $encrypted_mobile;
		$this->context          = RedactionPolicy::redact_array( $context );
	}

	/**
	 * Reconstructs an IncidentEntry from a persisted associative array, returning null if malformed.
	 *
	 * @param array<mixed> $data Persisted incident data.
	 * @return self|null
	 */
	public static function from_array( array $data ): ?self {
		if (
			! isset( $data['incident_id'], $data['incident_type'], $data['severity'], $data['error_code'], $data['occurred_at_utc'], $data['expires_at_utc'] )
			|| ! is_string( $data['incident_id'] )
			|| ! is_string( $data['incident_type'] )
			|| ! is_string( $data['severity'] )
			|| ! is_string( $data['error_code'] )
			|| ! is_string( $data['occurred_at_utc'] )
			|| ! is_string( $data['expires_at_utc'] )
		) {
			return null;
		}

		$occurred = self::parse_utc_iso( $data['occurred_at_utc'] );
		$expires  = self::parse_utc_iso( $data['expires_at_utc'] );
		if ( null === $occurred || null === $expires ) {
			return null;
		}

		$message          = isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : '';
		$site_timezone    = isset( $data['site_timezone'] ) && is_string( $data['site_timezone'] ) ? $data['site_timezone'] : null;
		$encrypted_mobile = isset( $data['encrypted_mobile'] ) && is_string( $data['encrypted_mobile'] ) ? $data['encrypted_mobile'] : null;
		$context          = isset( $data['context'] ) && is_array( $data['context'] ) ? $data['context'] : [];

		try {
			return new self(
				$data['incident_id'],
				$data['incident_type'],
				$data['severity'],
				$data['error_code'],
				$message,
				$occurred,
				$expires,
				$site_timezone,
				$encrypted_mobile,
				$context
			);
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );

			return null;
		}
	}

	/**
	 * Returns the canonical UUID identifier.
	 *
	 * @return string
	 */
	public function incident_id(): string {
		return $this->incident_id;
	}

	/**
	 * Returns the incident category.
	 *
	 * @return string
	 */
	public function incident_type(): string {
		return $this->incident_type;
	}

	/**
	 * Returns the severity level.
	 *
	 * @return string
	 */
	public function severity(): string {
		return $this->severity;
	}

	/**
	 * Returns the safe machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Returns the redacted summary message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Returns the UTC occurrence timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function occurred_at_utc(): DateTimeImmutable {
		return $this->occurred_at_utc;
	}

	/**
	 * Returns the UTC expiration timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function expires_at_utc(): DateTimeImmutable {
		return $this->expires_at_utc;
	}

	/**
	 * Returns the optional validated site timezone string.
	 *
	 * @return string|null
	 */
	public function site_timezone(): ?string {
		return $this->site_timezone;
	}

	/**
	 * Returns the optional encrypted normalized E.164 mobile ciphertext.
	 *
	 * @return string|null
	 */
	public function encrypted_mobile(): ?string {
		return $this->encrypted_mobile;
	}

	/**
	 * Returns the redacted structured context metadata.
	 *
	 * @return array<mixed>
	 */
	public function context(): array {
		return $this->context;
	}

	/**
	 * Checks whether this entry is expired relative to the supplied UTC timestamp.
	 *
	 * @param DateTimeImmutable $now_utc Reference UTC timestamp.
	 * @return bool
	 */
	public function is_expired( DateTimeImmutable $now_utc ): bool {
		return DataRetentionPolicy::is_incident_expired( $this->expires_at_utc, $now_utc );
	}

	/**
	 * Serializes the redacted incident entry to an associative array with explicit UTC ISO instants.
	 *
	 * @return array{
	 *     incident_id:string,
	 *     incident_type:string,
	 *     severity:string,
	 *     error_code:string,
	 *     message:string,
	 *     occurred_at_utc:string,
	 *     expires_at_utc:string,
	 *     site_timezone:?string,
	 *     encrypted_mobile:?string,
	 *     context:array<mixed>
	 * }
	 */
	public function to_array(): array {
		return [
			'incident_id'      => $this->incident_id,
			'incident_type'    => $this->incident_type,
			'severity'         => $this->severity,
			'error_code'       => $this->error_code,
			'message'          => $this->message,
			'occurred_at_utc'  => $this->occurred_at_utc->format( self::UTC_ISO_FORMAT ),
			'expires_at_utc'   => $this->expires_at_utc->format( self::UTC_ISO_FORMAT ),
			'site_timezone'    => $this->site_timezone,
			'encrypted_mobile' => $this->encrypted_mobile,
			'context'          => $this->context,
		];
	}

	/**
	 * Serializes the redacted incident entry to JSON.
	 *
	 * @return string
	 * @throws RuntimeException When JSON encoding fails.
	 */
	public function to_json(): string {
		$payload = $this->to_array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload ) : json_encode( $payload );

		if ( ! is_string( $json ) ) {
			throw new RuntimeException( 'Failed to encode diagnostic incident entry.' );
		}

		return $json;
	}

	/**
	 * Parses an explicit UTC ISO 8601 timestamp string.
	 *
	 * @param string $value Timestamp string.
	 * @return DateTimeImmutable|null
	 */
	private static function parse_utc_iso( string $value ): ?DateTimeImmutable {
		$utc = new DateTimeZone( 'UTC' );

		$parsed = DateTimeImmutable::createFromFormat( self::UTC_ISO_FORMAT, $value, $utc );
		if ( $parsed instanceof DateTimeImmutable ) {
			return $parsed;
		}

		$fallback = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s\Z', $value, $utc );
		if ( $fallback instanceof DateTimeImmutable ) {
			return $fallback;
		}

		return null;
	}
}
