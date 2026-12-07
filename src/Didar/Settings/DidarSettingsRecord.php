<?php
/**
 * Internal persisted Didar settings record matching mc_didar_settings (no SourceId, encrypted API key).
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Encapsulates mc_didar_settings row values and validates HTTPS base URL and required fields.
 */
final class DidarSettingsRecord {

	/**
	 * Singleton row ID in mc_didar_settings.
	 *
	 * @var int
	 */
	public const SETTINGS_ID = 1;

	/**
	 * Official documented Didar base URL (didar-clinic-configuration.md).
	 *
	 * @var string
	 */
	public const DEFAULT_BASE_URL = 'https://app.didar.me';

	/**
	 * Maximum VARCHAR(255) base_url length.
	 *
	 * @var int
	 */
	public const MAX_BASE_URL_LENGTH = 255;

	/**
	 * Maximum VARCHAR(64) runtime ID length.
	 *
	 * @var int
	 */
	public const MAX_RUNTIME_ID_LENGTH = 64;

	/**
	 * Whether Didar integration is enabled.
	 *
	 * @var bool
	 */
	private bool $is_enabled;

	/**
	 * Normalized HTTPS base URL (or empty string when disabled/unconfigured).
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Encrypted API key binary ciphertext (empty string if unset).
	 *
	 * @var string
	 */
	private string $api_key_ciphertext;

	/**
	 * Encryption key version (>= 1).
	 *
	 * @var int
	 */
	private int $key_version;

	/**
	 * Shared Person/Deal owner runtime ID.
	 *
	 * @var string
	 */
	private string $owner_id;

	/**
	 * Didar pipeline runtime ID.
	 *
	 * @var string
	 */
	private string $pipeline_id;

	/**
	 * Didar stage runtime ID.
	 *
	 * @var string
	 */
	private string $stage_id;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * UTC update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param bool              $is_enabled         Enabled flag.
	 * @param string            $base_url           HTTPS base URL (or '' when disabled).
	 * @param string            $api_key_ciphertext Encrypted LONGBLOB ciphertext (or '' when disabled).
	 * @param int               $key_version        Key version (>= 1).
	 * @param string            $owner_id           Configured owner ID.
	 * @param string            $pipeline_id        Configured pipeline ID.
	 * @param string            $stage_id           Configured stage ID.
	 * @param DateTimeImmutable $created_at         UTC creation timestamp.
	 * @param DateTimeImmutable $updated_at         UTC update timestamp.
	 * @throws DidarSettingsException When field formats or enabled-completeness requirements fail.
	 */
	public function __construct(
		bool $is_enabled,
		string $base_url,
		string $api_key_ciphertext,
		int $key_version,
		string $owner_id,
		string $pipeline_id,
		string $stage_id,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		if ( $key_version < 1 ) {
			throw new DidarSettingsException( 'Didar key version must be at least 1.' );
		}

		$norm_base_url = self::normalize_and_validate_base_url( $base_url );
		$norm_owner    = self::validate_runtime_id( $owner_id, 'owner_id' );
		$norm_pipeline = self::validate_runtime_id( $pipeline_id, 'pipeline_id' );
		$norm_stage    = self::validate_runtime_id( $stage_id, 'stage_id' );

		$utc                      = new DateTimeZone( 'UTC' );
		$this->is_enabled         = $is_enabled;
		$this->base_url           = $norm_base_url;
		$this->api_key_ciphertext = $api_key_ciphertext;
		$this->key_version        = $key_version;
		$this->owner_id           = $norm_owner;
		$this->pipeline_id        = $norm_pipeline;
		$this->stage_id           = $norm_stage;
		$this->created_at         = $created_at->setTimezone( $utc );
		$this->updated_at         = $updated_at->setTimezone( $utc );

		if ( $this->is_enabled && ! $this->is_complete() ) {
			throw new DidarSettingsException( 'Enabling Didar integration requires HTTPS base URL, encrypted API key, owner ID, pipeline ID, and stage ID.' );
		}
	}

	/**
	 * Hydrates a DidarSettingsRecord from an associative mc_didar_settings database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws DidarSettingsException When required columns are missing.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'is_enabled', 'base_url', 'api_key_ciphertext', 'key_version', 'owner_id', 'pipeline_id', 'stage_id', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new DidarSettingsException( sprintf( 'Missing required mc_didar_settings column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return new self(
			1 === (int) $row['is_enabled'],
			(string) $row['base_url'],
			(string) $row['api_key_ciphertext'],
			(int) $row['key_version'],
			(string) $row['owner_id'],
			(string) $row['pipeline_id'],
			(string) $row['stage_id'],
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
		);
	}

	/**
	 * Validates and normalizes an HTTPS base URL (rejecting HTTP, query strings, fragments, and userinfo).
	 *
	 * @param string $base_url Raw base URL (may be '' when disabled).
	 * @return string Normalized HTTPS base URL without trailing slash, or ''.
	 * @throws DidarSettingsException When non-empty base_url is not a valid HTTPS URL.
	 */
	public static function normalize_and_validate_base_url( string $base_url ): string {
		$trimmed = rtrim( trim( $base_url ), '/' );
		if ( '' === $trimmed ) {
			return '';
		}

		if ( strlen( $trimmed ) > self::MAX_BASE_URL_LENGTH ) {
			throw new DidarSettingsException( 'Didar base URL exceeds 255 characters.' );
		}

		if ( 1 === preg_match( '/[\x00-\x20\x7f]/', $trimmed ) ) {
			throw new DidarSettingsException( 'Didar base URL contains invalid control characters or whitespace.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure-PHP URL validation without WP bootstrap dependency.
		$parts = parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new DidarSettingsException( 'Didar base URL must be a valid HTTPS URL.' );
		}

		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			throw new DidarSettingsException( 'Didar base URL must use HTTPS.' );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			throw new DidarSettingsException( 'Didar base URL cannot include credentials, query parameters, or fragments.' );
		}

		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
		$result = 'https://' . $host . $port . $path;

		if ( strlen( $result ) > self::MAX_BASE_URL_LENGTH ) {
			throw new DidarSettingsException( 'Didar base URL exceeds 255 characters.' );
		}

		return $result;
	}

	/**
	 * Validates an owner/pipeline/stage runtime identifier.
	 *
	 * @param string $value Raw ID value.
	 * @param string $field Field name for error clarity.
	 * @return string Trimmed identifier.
	 * @throws DidarSettingsException When control characters or length limits are violated.
	 */
	public static function validate_runtime_id( string $value, string $field ): string {
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return '';
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field identifier.
			throw new DidarSettingsException( sprintf( 'Didar %s contains invalid control characters.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( strlen( $trimmed ) > self::MAX_RUNTIME_ID_LENGTH ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field identifier.
			throw new DidarSettingsException( sprintf( 'Didar %s exceeds 64 characters.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $trimmed;
	}

	/**
	 * Returns whether all five required Didar settings are locally populated and valid (not a connectivity check).
	 *
	 * @return bool
	 */
	public function is_complete(): bool {
		return '' !== $this->base_url
			&& '' !== $this->api_key_ciphertext
			&& '' !== $this->owner_id
			&& '' !== $this->pipeline_id
			&& '' !== $this->stage_id;
	}

	/**
	 * Returns whether Didar booking integration is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->is_enabled;
	}

	/**
	 * Returns normalized HTTPS base URL.
	 *
	 * @return string
	 */
	public function base_url(): string {
		return $this->base_url;
	}

	/**
	 * Returns whether an encrypted API key is persisted.
	 *
	 * @return bool
	 */
	public function has_api_key(): bool {
		return '' !== $this->api_key_ciphertext;
	}

	/**
	 * Returns stored encrypted API key ciphertext for server-side decryption only.
	 *
	 * @return string
	 */
	public function api_key_ciphertext(): string {
		return $this->api_key_ciphertext;
	}

	/**
	 * Returns encryption key version.
	 *
	 * @return int
	 */
	public function key_version(): int {
		return $this->key_version;
	}

	/**
	 * Returns configured shared Person/Deal owner ID.
	 *
	 * @return string
	 */
	public function owner_id(): string {
		return $this->owner_id;
	}

	/**
	 * Returns configured pipeline ID.
	 *
	 * @return string
	 */
	public function pipeline_id(): string {
		return $this->pipeline_id;
	}

	/**
	 * Returns configured stage ID.
	 *
	 * @return string
	 */
	public function stage_id(): string {
		return $this->stage_id;
	}

	/**
	 * Returns UTC creation timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Converts this record into a secret-free administrator view (API key never rendered).
	 *
	 * @return DidarSettingsView
	 */
	public function to_admin_view(): DidarSettingsView {
		return new DidarSettingsView(
			$this->is_enabled,
			$this->base_url,
			$this->has_api_key(),
			$this->key_version,
			$this->owner_id,
			$this->pipeline_id,
			$this->stage_id,
			$this->is_complete(),
			InstantCodec::format_api_utc( $this->updated_at )
		);
	}
}
