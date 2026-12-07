<?php
/**
 * Immutable entity matching one row in mc_calendar_drafts without exposing raw secrets (CAL / IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one private administrator+tab calendar draft row.
 */
final class CalendarDraftRecord {

	/**
	 * 16-byte binary draft UUID.
	 *
	 * @var string
	 */
	private string $draft_id_binary;

	/**
	 * Canonical draft UUID string.
	 *
	 * @var string
	 */
	private string $draft_id;

	/**
	 * 16-byte binary doctor UUID.
	 *
	 * @var string
	 */
	private string $doctor_id_binary;

	/**
	 * Canonical doctor UUID string.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Owning WordPress administrator user ID.
	 *
	 * @var int
	 */
	private int $owner_user_id;

	/**
	 * 32-byte binary SHA-256 digest of the raw per-tab nonce (internal only; never serialized).
	 *
	 * @var string
	 */
	private string $tab_nonce_hash;

	/**
	 * Loaded doctor calendar revision at draft creation/rebase.
	 *
	 * @var int
	 */
	private int $base_revision;

	/**
	 * Loaded global scheduling revision at draft creation/rebase.
	 *
	 * @var int
	 */
	private int $base_scheduling_revision;

	/**
	 * Monotonic per-draft CAS write version (initial 1).
	 *
	 * @var int
	 */
	private int $draft_revision;

	/**
	 * Validated canonical selection array.
	 *
	 * @var array<int, array{local_date:string,local_time:string,enabled:bool}>
	 */
	private array $selection;

	/**
	 * Canonical JSON representation of selection.
	 *
	 * @var string
	 */
	private string $selection_json;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * UTC last-update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * UTC idle expiration timestamp (updated_at + 7 days).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at;

	/**
	 * Constructor.
	 *
	 * @param string                                                              $draft_id_binary          16-byte binary draft UUID.
	 * @param string                                                              $doctor_id_binary         16-byte binary doctor UUID.
	 * @param int                                                                 $owner_user_id            Owning WP admin user ID (> 0).
	 * @param string                                                              $tab_nonce_hash           32-byte binary SHA-256 digest.
	 * @param int                                                                 $base_revision            Base doctor calendar revision (>= 1).
	 * @param int                                                                 $base_scheduling_revision Base global scheduling revision (>= 1).
	 * @param int                                                                 $draft_revision           Per-draft CAS revision (>= 1).
	 * @param array<int, array{local_date:string,local_time:string,enabled:bool}> $selection                Canonical selection list.
	 * @param string                                                              $selection_json           Canonical selection JSON.
	 * @param DateTimeImmutable                                                   $created_at               UTC creation instant.
	 * @param DateTimeImmutable                                                   $updated_at               UTC update instant.
	 * @param DateTimeImmutable                                                   $expires_at               UTC expiry instant.
	 * @throws CalendarDraftException When field invariants fail.
	 */
	public function __construct(
		string $draft_id_binary,
		string $doctor_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash,
		int $base_revision,
		int $base_scheduling_revision,
		int $draft_revision,
		array $selection,
		string $selection_json,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at,
		DateTimeImmutable $expires_at
	) {
		try {
			$draft_uuid  = Uuid::from_binary( $draft_id_binary );
			$doctor_uuid = Uuid::from_binary( $doctor_id_binary );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			throw CalendarDraftException::invalid_input( 'Draft record UUID columns must be 16-byte binary UUIDs.' );
		}

		if ( $owner_user_id < 1 ) {
			throw CalendarDraftException::invalid_input( 'Draft owner_user_id must be a positive integer.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $tab_nonce_hash ) ) {
			throw CalendarDraftException::invalid_input( 'Draft tab_nonce_hash must be 32 binary bytes.' );
		}

		if ( $base_revision < 1 || $base_scheduling_revision < 1 || $draft_revision < 1 ) {
			throw CalendarDraftException::invalid_input( 'Draft revision counters must be at least 1.' );
		}

		$utc                            = new DateTimeZone( 'UTC' );
		$this->draft_id_binary          = $draft_id_binary;
		$this->draft_id                 = $draft_uuid;
		$this->doctor_id_binary         = $doctor_id_binary;
		$this->doctor_id                = $doctor_uuid;
		$this->owner_user_id            = $owner_user_id;
		$this->tab_nonce_hash           = $tab_nonce_hash;
		$this->base_revision            = $base_revision;
		$this->base_scheduling_revision = $base_scheduling_revision;
		$this->draft_revision           = $draft_revision;
		$this->selection                = $selection;
		$this->selection_json           = $selection_json;
		$this->created_at               = $created_at->setTimezone( $utc );
		$this->updated_at               = $updated_at->setTimezone( $utc );
		$this->expires_at               = $expires_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a CalendarDraftRecord from an associative mc_calendar_drafts database row.
	 *
	 * @param array<string, mixed> $row Raw database row.
	 * @return self
	 * @throws CalendarDraftException When required columns are missing or malformed.
	 */
	public static function from_row( array $row ): self {
		$required = [
			'draft_id',
			'doctor_id',
			'owner_user_id',
			'tab_nonce_hash',
			'base_revision',
			'base_scheduling_revision',
			'draft_revision',
			'selection_json',
			'created_at',
			'updated_at',
			'expires_at',
		];

		foreach ( $required as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed column identifier in internal exception.
				throw CalendarDraftException::invalid_input( sprintf( 'Missing required mc_calendar_drafts column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$selection_json = (string) $row['selection_json'];
		$selection      = CalendarDraftSelection::decode_json( $selection_json );

		return new self(
			(string) $row['draft_id'],
			(string) $row['doctor_id'],
			(int) $row['owner_user_id'],
			(string) $row['tab_nonce_hash'],
			(int) $row['base_revision'],
			(int) $row['base_scheduling_revision'],
			(int) $row['draft_revision'],
			$selection,
			$selection_json,
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] ),
			InstantCodec::parse_db_utc( (string) $row['expires_at'] )
		);
	}

	/**
	 * Returns 16-byte binary draft UUID.
	 *
	 * @return string
	 */
	public function draft_id_binary(): string {
		return $this->draft_id_binary;
	}

	/**
	 * Returns canonical draft UUID string.
	 *
	 * @return string
	 */
	public function draft_id(): string {
		return $this->draft_id;
	}

	/**
	 * Returns 16-byte binary doctor UUID.
	 *
	 * @return string
	 */
	public function doctor_id_binary(): string {
		return $this->doctor_id_binary;
	}

	/**
	 * Returns canonical doctor UUID string.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns owning WordPress administrator user ID.
	 *
	 * @return int
	 */
	public function owner_user_id(): int {
		return $this->owner_user_id;
	}

	/**
	 * Returns 32-byte binary SHA-256 hash of the tab nonce (internal use only).
	 *
	 * @return string
	 */
	public function tab_nonce_hash(): string {
		return $this->tab_nonce_hash;
	}

	/**
	 * Returns base doctor calendar revision.
	 *
	 * @return int
	 */
	public function base_revision(): int {
		return $this->base_revision;
	}

	/**
	 * Returns base global scheduling revision.
	 *
	 * @return int
	 */
	public function base_scheduling_revision(): int {
		return $this->base_scheduling_revision;
	}

	/**
	 * Returns per-draft CAS revision.
	 *
	 * @return int
	 */
	public function draft_revision(): int {
		return $this->draft_revision;
	}

	/**
	 * Returns validated canonical selection entries.
	 *
	 * @return array<int, array{local_date:string,local_time:string,enabled:bool}>
	 */
	public function selection(): array {
		return $this->selection;
	}

	/**
	 * Returns canonical selection JSON string.
	 *
	 * @return string
	 */
	public function selection_json(): string {
		return $this->selection_json;
	}

	/**
	 * Returns UTC creation instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC last-update instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Returns UTC idle expiration instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function expires_at(): DateTimeImmutable {
		return $this->expires_at;
	}

	/**
	 * Returns whether this draft's base revisions lag behind current saved revisions.
	 *
	 * @param int $current_doctor_revision     Current persisted doctor calendar revision.
	 * @param int $current_scheduling_revision Current persisted global scheduling revision.
	 * @return bool
	 */
	public function is_stale_against( int $current_doctor_revision, int $current_scheduling_revision ): bool {
		return $this->base_revision !== $current_doctor_revision
			|| $this->base_scheduling_revision !== $current_scheduling_revision;
	}

	/**
	 * Serializes a safe administrator DTO without exposing tab_nonce_hash or raw secrets.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'draft_id'                 => $this->draft_id,
			'doctor_id'                => $this->doctor_id,
			'owner_user_id'            => $this->owner_user_id,
			'base_revision'            => $this->base_revision,
			'base_scheduling_revision' => $this->base_scheduling_revision,
			'draft_revision'           => $this->draft_revision,
			'etag'                     => '"' . $this->draft_revision . '"',
			'selection'                => $this->selection,
			'created_at'               => InstantCodec::format_api_utc( $this->created_at ),
			'updated_at'               => InstantCodec::format_api_utc( $this->updated_at ),
			'expires_at'               => InstantCodec::format_api_utc( $this->expires_at ),
		];
	}
}
