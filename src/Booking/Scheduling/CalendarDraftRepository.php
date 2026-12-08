<?php
/**
 * Custom-table repository for private mc_calendar_drafts with owner+tab isolation, If-Match CAS, and 7-day expiry (CAL / IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_calendar_drafts persistence, row locking, draft_revision CAS, and bounded expiry cleanup.
 */
final class CalendarDraftRepository {

	/**
	 * Explicit allowlisted columns of mc_calendar_drafts matching database-design.md and MigrationV1Baseline.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`draft_id`, `doctor_id`, `owner_user_id`, `tab_nonce_hash`, `base_revision`, `base_scheduling_revision`, `draft_revision`, `selection_json`, `created_at`, `updated_at`, `expires_at`';

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration resolving prefixed table names and expiry constants.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * UTC session guard ensuring @@session.time_zone='+00:00'.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Active queryable connection.
	 * @param NonSecretConfig|null                 $config     Optional NonSecretConfig override.
	 * @param UtcSessionGuard|null                 $utc_guard  Optional UtcSessionGuard override.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		?NonSecretConfig $config = null,
		?UtcSessionGuard $utc_guard = null
	) {
		$this->connection = $connection;
		$this->config     = $config ?? new NonSecretConfig();
		$this->utc_guard  = $utc_guard ?? new UtcSessionGuard();
	}

	/**
	 * Returns the prefixed mc_calendar_drafts table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		return $this->config->table_name( 'mc_calendar_drafts' );
	}

	/**
	 * Loads an unexpired draft matching draft_id, owner_user_id, and tab_nonce_hash without locking.
	 *
	 * @param string $draft_id_binary 16-byte binary draft UUID.
	 * @param int    $owner_user_id   Authenticated WordPress admin user ID.
	 * @param string $tab_nonce_hash  32-byte binary SHA-256 tab secret digest.
	 * @return CalendarDraftRecord|null
	 */
	public function find_unexpired_by_id_for_owner_tab(
		string $draft_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash
	): ?CalendarDraftRecord {
		$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ? AND `expires_at` > UTC_TIMESTAMP(6)",
			[ $draft_id_binary, $owner_user_id, $tab_nonce_hash ]
		);

		return [] === $rows ? null : CalendarDraftRecord::from_row( $rows[0] );
	}

	/**
	 * Locks an unexpired draft row FOR UPDATE matching draft_id, owner_user_id, and tab_nonce_hash.
	 *
	 * @param string $draft_id_binary 16-byte binary draft UUID.
	 * @param int    $owner_user_id   Authenticated WordPress admin user ID.
	 * @param string $tab_nonce_hash  32-byte binary SHA-256 tab secret digest.
	 * @return CalendarDraftRecord|null
	 */
	public function lock_unexpired_by_id_for_owner_tab(
		string $draft_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash
	): ?CalendarDraftRecord {
		$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ? AND `expires_at` > UTC_TIMESTAMP(6) FOR UPDATE",
			[ $draft_id_binary, $owner_user_id, $tab_nonce_hash ]
		);

		return [] === $rows ? null : CalendarDraftRecord::from_row( $rows[0] );
	}

	/**
	 * Locks any draft row (expired or unexpired) matching the UNIQUE (owner_user_id, doctor_id, tab_nonce_hash) tuple.
	 *
	 * @param int    $owner_user_id    Authenticated WordPress admin user ID.
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string $tab_nonce_hash   32-byte binary SHA-256 tab secret digest.
	 * @return CalendarDraftRecord|null
	 */
	public function lock_by_owner_doctor_tab(
		int $owner_user_id,
		string $doctor_id_binary,
		string $tab_nonce_hash
	): ?CalendarDraftRecord {
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ? FOR UPDATE",
			[ $owner_user_id, $doctor_id_binary, $tab_nonce_hash ]
		);

		return [] === $rows ? null : CalendarDraftRecord::from_row( $rows[0] );
	}

	/**
	 * Inserts a fresh private draft row with draft_revision=1 and 7-day UTC idle expiry.
	 *
	 * @param string $draft_id_binary          16-byte binary draft UUID.
	 * @param string $doctor_id_binary         16-byte binary doctor UUID.
	 * @param int    $owner_user_id            Authenticated WordPress admin user ID.
	 * @param string $tab_nonce_hash           32-byte binary SHA-256 tab secret digest.
	 * @param int    $base_revision            Loaded doctor calendar revision (>= 1).
	 * @param int    $base_scheduling_revision Loaded global scheduling revision (>= 1).
	 * @param string $selection_json           Validated canonical selection JSON.
	 * @return CalendarDraftRecord
	 * @throws CalendarDraftException When insert or reload fails.
	 */
	public function create_draft(
		string $draft_id_binary,
		string $doctor_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash,
		int $base_revision,
		int $base_scheduling_revision,
		string $selection_json
	): CalendarDraftRecord {
		$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->assert_positive_revision( $base_revision, 'base_revision' );
		$this->assert_positive_revision( $base_scheduling_revision, 'base_scheduling_revision' );
		CalendarDraftSelection::decode_json( $selection_json );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$inserted = $this->connection->execute(
			"INSERT INTO `{$table}` (`draft_id`, `doctor_id`, `owner_user_id`, `tab_nonce_hash`, `base_revision`, `base_scheduling_revision`, `draft_revision`, `selection_json`, `created_at`, `updated_at`, `expires_at`) VALUES (?, ?, ?, ?, ?, ?, 1, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? DAY))",
			[
				$draft_id_binary,
				$doctor_id_binary,
				$owner_user_id,
				$tab_nonce_hash,
				$base_revision,
				$base_scheduling_revision,
				$selection_json,
				NonSecretConfig::DRAFT_IDLE_EXPIRY_DAYS,
			]
		);

		if ( 1 !== $inserted ) {
			throw CalendarDraftException::invalid_input( 'Failed to create calendar draft record.' );
		}

		$loaded = $this->find_unexpired_by_id_for_owner_tab( $draft_id_binary, $owner_user_id, $tab_nonce_hash );
		if ( null === $loaded ) {
			throw CalendarDraftException::invalid_input( 'Newly created calendar draft could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Atomically updates selection, base revisions, draft_revision, and 7-day UTC expiry when draft_revision matches If-Match.
	 *
	 * @param string $draft_id_binary          16-byte binary draft UUID.
	 * @param int    $owner_user_id            Authenticated WordPress admin user ID.
	 * @param string $tab_nonce_hash           32-byte binary SHA-256 tab secret digest.
	 * @param int    $expected_draft_revision  If-Match draft_revision (>= 1).
	 * @param string $selection_json           Validated canonical selection JSON.
	 * @param int    $base_revision            Base doctor calendar revision (>= 1).
	 * @param int    $base_scheduling_revision Base global scheduling revision (>= 1).
	 * @return bool True when exactly one matching unexpired row updated.
	 */
	public function update_with_cas(
		string $draft_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash,
		int $expected_draft_revision,
		string $selection_json,
		int $base_revision,
		int $base_scheduling_revision
	): bool {
		$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->assert_positive_revision( $expected_draft_revision, 'draft_revision' );
		$this->assert_positive_revision( $base_revision, 'base_revision' );
		$this->assert_positive_revision( $base_scheduling_revision, 'base_scheduling_revision' );
		CalendarDraftSelection::decode_json( $selection_json );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `selection_json` = ?, `base_revision` = ?, `base_scheduling_revision` = ?, `draft_revision` = `draft_revision` + 1, `updated_at` = UTC_TIMESTAMP(6), `expires_at` = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? DAY) WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ? AND `draft_revision` = ? AND `expires_at` > UTC_TIMESTAMP(6)",
			[
				$selection_json,
				$base_revision,
				$base_scheduling_revision,
				NonSecretConfig::DRAFT_IDLE_EXPIRY_DAYS,
				$draft_id_binary,
				$owner_user_id,
				$tab_nonce_hash,
				$expected_draft_revision,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Deletes a single draft strictly matching draft_id, owner_user_id, and tab_nonce_hash.
	 *
	 * @param string $draft_id_binary 16-byte binary draft UUID.
	 * @param int    $owner_user_id   Authenticated WordPress admin user ID.
	 * @param string $tab_nonce_hash  32-byte binary SHA-256 tab secret digest.
	 * @return bool True when the matching draft row existed and was deleted.
	 */
	public function delete_for_owner_tab(
		string $draft_id_binary,
		int $owner_user_id,
		string $tab_nonce_hash
	): bool {
		$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ?",
			[ $draft_id_binary, $owner_user_id, $tab_nonce_hash ]
		);

		return 1 === $affected;
	}

	/**
	 * Deletes only the draft matching owner_user_id, doctor_id, tab_nonce_hash, and optional draft_id on successful calendar save.
	 *
	 * @param int         $owner_user_id    Authenticated WordPress admin user ID.
	 * @param string      $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string      $tab_nonce_hash   32-byte binary SHA-256 tab secret digest.
	 * @param string|null $draft_id_binary  Optional 16-byte binary draft UUID.
	 * @return int Number of deleted draft rows (0 or 1).
	 */
	public function delete_for_owner_doctor_tab(
		int $owner_user_id,
		string $doctor_id_binary,
		string $tab_nonce_hash,
		?string $draft_id_binary = null
	): int {
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null !== $draft_id_binary ) {
			$this->assert_binary_uuid( $draft_id_binary, 'draft_id' );

			return $this->connection->execute(
				"DELETE FROM `{$table}` WHERE `draft_id` = ? AND `doctor_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ?",
				[ $draft_id_binary, $doctor_id_binary, $owner_user_id, $tab_nonce_hash ]
			);
		}

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ?",
			[ $owner_user_id, $doctor_id_binary, $tab_nonce_hash ]
		);
	}

	/**
	 * Removes an expired row for the same (owner, doctor, tab) tuple before creating a fresh draft.
	 *
	 * @param int    $owner_user_id    Authenticated WordPress admin user ID.
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string $tab_nonce_hash   32-byte binary SHA-256 tab secret digest.
	 * @return int Number of expired rows removed (0 or 1).
	 */
	public function delete_expired_by_owner_doctor_tab(
		int $owner_user_id,
		string $doctor_id_binary,
		string $tab_nonce_hash
	): int {
		$this->assert_owner_user_id( $owner_user_id );
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->assert_binary_hash( $tab_nonce_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ? AND `expires_at` <= UTC_TIMESTAMP(6)",
			[ $owner_user_id, $doctor_id_binary, $tab_nonce_hash ]
		);
	}

	/**
	 * Deletes up to batch_limit expired drafts strictly where expires_at <= UTC now (TEST D5 / IMP-025).
	 *
	 * @param int                    $batch_limit      Bounded cleanup batch size (>= 1).
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return int Number of deleted expired draft rows.
	 * @throws CalendarDraftException When batch_limit < 1.
	 */
	public function delete_expired_batch( int $batch_limit = 100, ?DateTimeImmutable $captured_utc_now = null ): int {
		if ( $batch_limit < 1 ) {
			throw CalendarDraftException::invalid_input( 'Draft cleanup batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null === $captured_utc_now ) {
			return $this->connection->execute(
				"DELETE FROM `{$table}` WHERE `expires_at` <= UTC_TIMESTAMP(6) ORDER BY `expires_at` ASC LIMIT ?",
				[ $batch_limit ]
			);
		}

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `expires_at` <= ? ORDER BY `expires_at` ASC LIMIT ?",
			[ InstantCodec::format_db_utc( $captured_utc_now ), $batch_limit ]
		);
	}

	/**
	 * Returns total count of unexpired drafts without exposing any owner, doctor, or selection data (IMP-018 preview).
	 *
	 * @return int
	 */
	public function count_unexpired(): int {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$rows  = $this->connection->get_rows(
			"SELECT COUNT(*) AS `draft_count` FROM `{$table}` WHERE `expires_at` > UTC_TIMESTAMP(6)"
		);

		if ( [] === $rows || ! isset( $rows[0]['draft_count'] ) ) {
			return 0;
		}

		return max( 0, (int) $rows[0]['draft_count'] );
	}

	/**
	 * Returns total count of all persisted draft rows without exposing any owner, doctor, or selection data (IMP-018).
	 *
	 * @return int
	 */
	public function count_all(): int {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$rows  = $this->connection->get_rows(
			"SELECT COUNT(*) AS `draft_count` FROM `{$table}`"
		);

		if ( [] === $rows || ! isset( $rows[0]['draft_count'] ) ) {
			return 0;
		}

		return max( 0, (int) $rows[0]['draft_count'] );
	}

	/**
	 * Deletes all drafts inside a controlled timezone migration transaction (IMP-018 / TZ-22).
	 *
	 * @return int Number of deleted draft rows.
	 */
	public function delete_all_for_timezone_migration(): int {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		return $this->connection->execute( "DELETE FROM `{$table}`" );
	}

	/**
	 * Validates a raw per-tab secret and derives its 32-byte binary SHA-256 digest.
	 *
	 * @param string $raw_tab_nonce Raw per-tab editor secret.
	 * @return string 32-byte binary SHA-256 digest.
	 * @throws CalendarDraftException When raw_tab_nonce does not meet format constraints.
	 */
	public static function hash_valid_tab_nonce( string $raw_tab_nonce ): string {
		if ( 1 !== preg_match( '/\A[\x21-\x7E]{16,256}\z/', $raw_tab_nonce ) ) {
			throw CalendarDraftException::invalid_input( 'Calendar draft tab nonce must be 16-256 printable non-whitespace ASCII characters.' );
		}

		return Crypto::hash_token( $raw_tab_nonce );
	}

	/**
	 * Validates 16-byte binary UUID.
	 *
	 * @param string $binary Binary UUID.
	 * @param string $field  Field name.
	 * @return void
	 * @throws CalendarDraftException When invalid.
	 */
	private function assert_binary_uuid( string $binary, string $field ): void {
		if ( ! Uuid::is_valid_binary( $binary ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field identifier in internal exception.
			throw CalendarDraftException::invalid_input( sprintf( 'Field "%s" must be a 16-byte binary UUID.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Validates positive owner_user_id.
	 *
	 * @param int $owner_user_id WordPress user ID.
	 * @return void
	 * @throws CalendarDraftException When not positive.
	 */
	private function assert_owner_user_id( int $owner_user_id ): void {
		if ( $owner_user_id < 1 ) {
			throw CalendarDraftException::invalid_input( 'Draft owner_user_id must be a positive integer.' );
		}
	}

	/**
	 * Validates 32-byte binary SHA-256 digest.
	 *
	 * @param string $hash Binary digest.
	 * @return void
	 * @throws CalendarDraftException When digest length is not 32 bytes.
	 */
	private function assert_binary_hash( string $hash ): void {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $hash ) ) {
			throw CalendarDraftException::invalid_input( 'Tab nonce hash must be exactly 32 binary bytes.' );
		}
	}

	/**
	 * Validates positive revision integer.
	 *
	 * @param int    $revision Revision value.
	 * @param string $field    Field name.
	 * @return void
	 * @throws CalendarDraftException When revision < 1.
	 */
	private function assert_positive_revision( int $revision, string $field ): void {
		if ( $revision < 1 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field identifier in internal exception.
			throw CalendarDraftException::invalid_input( sprintf( 'Field "%s" must be at least 1.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
