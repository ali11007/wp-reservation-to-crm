<?php
/**
 * Capacity-row repository for mc_doctor_slots with ordered row locking and strict state/privacy guards (DB / STATE / HOLD).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_doctor_slots reads, ordered FOR UPDATE locking, state transitions, and zero-customer-data persistence.
 */
final class DoctorSlotRepository {

	/**
	 * Explicit allowlisted column projection matching mc_doctor_slots in database-design.md.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `state`, `enabled`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at`';

	/**
	 * Forbidden customer, Person, Deal, or hold-token field fragments that may never be persisted on mc_doctor_slots.
	 *
	 * @var string[]
	 */
	private const FORBIDDEN_FIELD_TOKENS = [
		'first_name',
		'last_name',
		'full_name',
		'customer',
		'patient',
		'mobile',
		'phone',
		'age',
		'gender',
		'extras',
		'person_id',
		'deal_id',
		'payload',
		'raw_response',
		'hold_token',
		'context_hash',
	];

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration resolving prefixed table names.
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
	 * @param QueryableDatabaseConnectionInterface $connection Active queryable database connection.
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
	 * Returns the prefixed mc_doctor_slots table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		return $this->config->table_name( 'mc_doctor_slots' );
	}

	/**
	 * Validates that an input payload contains zero customer, Person, Deal, or hold-context fields.
	 *
	 * @param array<string, mixed> $fields Candidate attribute array.
	 * @return void
	 * @throws SlotStateException When any forbidden customer/CRM/hold field is supplied.
	 */
	public static function assert_no_customer_or_crm_fields( array $fields ): void {
		foreach ( array_keys( $fields ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$snake      = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key );
			$normalized = strtolower( str_replace( '-', '_', is_string( $snake ) ? $snake : $key ) );

			foreach ( self::FORBIDDEN_FIELD_TOKENS as $forbidden ) {
				if ( false !== strpos( $normalized, $forbidden ) ) {
					throw new SlotStateException( 'Forbidden customer, CRM, or hold-secret field cannot be persisted on mc_doctor_slots.' );
				}
			}
		}
	}

	/**
	 * Finds one slot row without acquiring a row lock.
	 *
	 * @param string $slot_id_binary 16-byte binary slot UUID.
	 * @return DoctorSlotRecord|null
	 * @throws SlotStateException When slot_id_binary is not 16 bytes.
	 */
	public function find_by_id( string $slot_id_binary ): ?DoctorSlotRecord {
		$this->assert_binary_uuid( $slot_id_binary, 'slot_id' );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` = ?",
			[ $slot_id_binary ]
		);

		if ( [] === $rows ) {
			return null;
		}

		return DoctorSlotRecord::from_row( $rows[0] );
	}

	/**
	 * Queries a doctor's configured slots within an inclusive local-date horizon using the indexed public key.
	 *
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string $start_local_date Inclusive start Gregorian YYYY-MM-DD date.
	 * @param string $end_local_date   Inclusive end Gregorian YYYY-MM-DD date.
	 * @return DoctorSlotRecord[]
	 */
	public function find_doctor_slots_in_horizon(
		string $doctor_id_binary,
		string $start_local_date,
		string $end_local_date
	): array {
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$start = LocalDateTimeProjector::parse_local_date( $start_local_date )['formatted'];
		$end   = LocalDateTimeProjector::parse_local_date( $end_local_date )['formatted'];
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? ORDER BY `local_date` ASC, `local_start_time` ASC",
			[ $doctor_id_binary, $start, $end ]
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Queries one doctor's enabled future available slots in [start_local_date, end_local_date] via the public index.
	 *
	 * @param string            $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string            $start_local_date Inclusive start Gregorian YYYY-MM-DD local date.
	 * @param string            $end_local_date   Inclusive end Gregorian YYYY-MM-DD local date.
	 * @param DateTimeImmutable $captured_utc_now Request-captured UTC instant for future filtering.
	 * @return DoctorSlotRecord[]
	 */
	public function find_public_available_slots_in_horizon(
		string $doctor_id_binary,
		string $start_local_date,
		string $end_local_date,
		DateTimeImmutable $captured_utc_now
	): array {
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$start = LocalDateTimeProjector::parse_local_date( $start_local_date )['formatted'];
		$end   = LocalDateTimeProjector::parse_local_date( $end_local_date )['formatted'];
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? AND `enabled` = 1 AND `state` = ? AND `starts_at_utc` > ? ORDER BY `local_date` ASC, `local_start_time` ASC",
			[
				$doctor_id_binary,
				$start,
				$end,
				SlotState::AVAILABLE,
				InstantCodec::format_db_utc( $captured_utc_now ),
			]
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Locks one slot row FOR UPDATE.
	 *
	 * @param string $slot_id_binary 16-byte binary slot UUID.
	 * @return DoctorSlotRecord|null
	 */
	public function lock_slot_by_id( string $slot_id_binary ): ?DoctorSlotRecord {
		$locked = $this->lock_slots_by_ids( [ $slot_id_binary ] );

		return $locked[ $slot_id_binary ] ?? null;
	}

	/**
	 * Deduplicates, sorts in ascending binary slot_id order, and locks multiple slot rows FOR UPDATE.
	 *
	 * @param string[] $slot_ids_binary List of 16-byte binary slot UUIDs.
	 * @return array<string, DoctorSlotRecord> Map keyed by 16-byte binary slot_id in locked ascending order.
	 * @throws SlotStateException When any slot ID is not a 16-byte binary UUID.
	 */
	public function lock_slots_by_ids( array $slot_ids_binary ): array {
		if ( [] === $slot_ids_binary ) {
			return [];
		}

		try {
			$sorted_ids = Uuid::sort_binary( $slot_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException(
				$exception->getMessage(),
				0,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_ids ), '?' ) );
		$table        = $this->table_name();
		$cols         = self::SELECT_COLUMNS;

		$rows = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` IN ({$placeholders}) ORDER BY `slot_id` ASC FOR UPDATE",
			$sorted_ids
		);

		$map = [];
		foreach ( $this->hydrate_rows( $rows ) as $record ) {
			$map[ $record->slot_id_binary() ] = $record;
		}

		return $map;
	}

	/**
	 * Locks all configured slots for a doctor in a local-date range in ascending binary slot_id order.
	 *
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string $start_local_date Inclusive start Gregorian YYYY-MM-DD date.
	 * @param string $end_local_date   Inclusive end Gregorian YYYY-MM-DD date.
	 * @return DoctorSlotRecord[]
	 */
	public function lock_doctor_slots_in_date_range(
		string $doctor_id_binary,
		string $start_local_date,
		string $end_local_date
	): array {
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$start = LocalDateTimeProjector::parse_local_date( $start_local_date )['formatted'];
		$end   = LocalDateTimeProjector::parse_local_date( $end_local_date )['formatted'];
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? ORDER BY `slot_id` ASC FOR UPDATE",
			[ $doctor_id_binary, $start, $end ]
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Loads all future/unended slots for one doctor without locking.
	 *
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @return DoctorSlotRecord[]
	 */
	public function find_future_doctor_slots( string $doctor_id_binary ): array {
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? AND `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `starts_at_utc` ASC, `slot_id` ASC",
			[ $doctor_id_binary ]
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Locks all future/unended slots for one doctor in ascending binary slot_id order.
	 *
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @return DoctorSlotRecord[]
	 */
	public function lock_future_doctor_slots( string $doctor_id_binary ): array {
		$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? AND `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `slot_id` ASC FOR UPDATE",
			[ $doctor_id_binary ]
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Loads all future/unended slots across a set of doctors without locking.
	 *
	 * @param string[] $doctor_ids_binary 16-byte binary doctor UUIDs.
	 * @return DoctorSlotRecord[]
	 * @throws SlotStateException When any doctor ID is invalid.
	 */
	public function find_future_slots_for_doctors( array $doctor_ids_binary ): array {
		if ( [] === $doctor_ids_binary ) {
			return [];
		}

		try {
			$sorted_doctors = Uuid::sort_binary( $doctor_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_doctors ), '?' ) );
		$table        = $this->table_name();
		$cols         = self::SELECT_COLUMNS;
		$rows         = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` IN ({$placeholders}) AND `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `slot_id` ASC",
			$sorted_doctors
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Locks all future/unended slots across a set of doctors in ascending binary slot_id order.
	 *
	 * @param string[] $doctor_ids_binary 16-byte binary doctor UUIDs.
	 * @return DoctorSlotRecord[]
	 * @throws SlotStateException When any doctor ID is invalid.
	 */
	public function lock_future_slots_for_doctors( array $doctor_ids_binary ): array {
		if ( [] === $doctor_ids_binary ) {
			return [];
		}

		try {
			$sorted_doctors = Uuid::sort_binary( $doctor_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_doctors ), '?' ) );
		$table        = $this->table_name();
		$cols         = self::SELECT_COLUMNS;
		$rows         = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` IN ({$placeholders}) AND `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `slot_id` ASC FOR UPDATE",
			$sorted_doctors
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Loads all future/unended slots across all doctors without locking (used by timezone migration preview).
	 *
	 * @return DoctorSlotRecord[]
	 */
	public function find_all_future_slots(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `doctor_id` ASC, `starts_at_utc` ASC, `slot_id` ASC"
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Locks all future/unended slots across all doctors in ascending binary slot_id order.
	 *
	 * @return DoctorSlotRecord[]
	 */
	public function lock_all_future_slots(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `slot_id` ASC FOR UPDATE"
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Queries needs_review_locked slots for authorized incident diagnostics without customer/CRM data (IMP-026).
	 *
	 * @param string|null            $doctor_id_binary Optional 16-byte binary doctor UUID filter.
	 * @param bool                   $include_past     Whether to include past uncleaned needs_review_locked rows.
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override when $include_past is false.
	 * @return DoctorSlotRecord[]
	 * @throws SlotStateException When doctor_id_binary is invalid.
	 */
	public function find_needs_review_locked_slots(
		?string $doctor_id_binary = null,
		bool $include_past = true,
		?DateTimeImmutable $captured_utc_now = null
	): array {
		if ( null !== $doctor_id_binary ) {
			$this->assert_binary_uuid( $doctor_id_binary, 'doctor_id' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table      = $this->table_name();
		$cols       = self::SELECT_COLUMNS;
		$conditions = [ '`state` = ?' ];
		$params     = [ SlotState::NEEDS_REVIEW_LOCKED ];

		if ( null !== $doctor_id_binary ) {
			$conditions[] = '`doctor_id` = ?';
			$params[]     = $doctor_id_binary;
		}

		if ( ! $include_past ) {
			if ( null === $captured_utc_now ) {
				$conditions[] = '`ends_at_utc` > UTC_TIMESTAMP(6)';
			} else {
				$conditions[] = '`ends_at_utc` > ?';
				$params[]     = InstantCodec::format_db_utc( $captured_utc_now );
			}
		}

		$where = implode( ' AND ', $conditions );
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE {$where} ORDER BY `starts_at_utc` ASC, `slot_id` ASC",
			$params
		);

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Locks up to batch_limit expired booking_in_progress rows in ascending slot_id order for recovery.
	 *
	 * @param int                    $batch_limit      Bounded batch size (>= 1).
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return DoctorSlotRecord[]
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function lock_expired_commit_leases( int $batch_limit = 100, ?DateTimeImmutable $captured_utc_now = null ): array {
		if ( $batch_limit < 1 ) {
			throw new SlotStateException( 'Batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;

		if ( null === $captured_utc_now ) {
			$rows = $this->connection->get_rows(
				"SELECT {$cols} FROM `{$table}` WHERE `state` = ? AND `commit_expires_at` <= UTC_TIMESTAMP(6) ORDER BY `slot_id` ASC LIMIT ? FOR UPDATE",
				[ SlotState::BOOKING_IN_PROGRESS, $batch_limit ]
			);
		} else {
			$rows = $this->connection->get_rows(
				"SELECT {$cols} FROM `{$table}` WHERE `state` = ? AND `commit_expires_at` <= ? ORDER BY `slot_id` ASC LIMIT ? FOR UPDATE",
				[ SlotState::BOOKING_IN_PROGRESS, InstantCodec::format_db_utc( $captured_utc_now ), $batch_limit ]
			);
		}

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Inserts a newly configured capacity row (only 'available' with enabled=1 or 'unavailable' with enabled=0).
	 *
	 * @param string               $slot_id_binary   16-byte binary slot UUID.
	 * @param string               $doctor_id_binary 16-byte binary doctor UUID.
	 * @param string               $local_date       Derived Gregorian YYYY-MM-DD local date.
	 * @param string               $local_start_time Derived HH:mm:ss local start time.
	 * @param DateTimeImmutable    $starts_at_utc    UTC start instant.
	 * @param DateTimeImmutable    $ends_at_utc      UTC end instant.
	 * @param string               $state            Initial persisted state ('available' or 'unavailable').
	 * @param bool                 $enabled          Enabled flag (must match initial state).
	 * @param array<string, mixed> $extra_guard   Optional input guard payload verified to contain no customer/CRM fields.
	 * @return DoctorSlotRecord
	 * @throws SlotStateException When initial state, timestamps, UUIDs, or forbidden fields violate invariants.
	 */
	public function create_configured_slot(
		string $slot_id_binary,
		string $doctor_id_binary,
		string $local_date,
		string $local_start_time,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $state = SlotState::AVAILABLE,
		bool $enabled = true,
		array $extra_guard = []
	): DoctorSlotRecord {
		self::assert_no_customer_or_crm_fields( $extra_guard );
		SlotState::assert_persisted_state( $state );

		if ( ! in_array( $state, [ SlotState::AVAILABLE, SlotState::UNAVAILABLE ], true ) ) {
			throw new SlotStateException( 'New configured slots may only start in available or unavailable state.' );
		}

		if ( SlotState::AVAILABLE === $state && ! $enabled ) {
			throw new SlotStateException( 'An available slot must be enabled.' );
		}

		if ( SlotState::UNAVAILABLE === $state && $enabled ) {
			throw new SlotStateException( 'An unavailable slot must have enabled=0.' );
		}

		$now_utc = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$record  = new DoctorSlotRecord(
			$slot_id_binary,
			$doctor_id_binary,
			$local_date,
			$local_start_time,
			$starts_at_utc,
			$ends_at_utc,
			$state,
			$enabled,
			null,
			null,
			null,
			$now_utc,
			$now_utc
		);

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"INSERT INTO `{$table}` (`slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `state`, `enabled`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
			[
				$record->slot_id_binary(),
				$record->doctor_id_binary(),
				$record->local_date(),
				$record->local_start_time(),
				InstantCodec::format_db_utc( $record->starts_at_utc() ),
				InstantCodec::format_db_utc( $record->ends_at_utc() ),
				$record->state(),
				$record->enabled() ? 1 : 0,
			]
		);

		if ( 1 !== $affected ) {
			throw new SlotStateException( 'Expected exactly one inserted mc_doctor_slots capacity row.' );
		}

		return $this->find_by_id( $slot_id_binary ) ?? $record;
	}

	/**
	 * Applies a calendar-admin availability transition (available <-> unavailable), prohibiting terminal/locked mutations.
	 *
	 * @param DoctorSlotRecord $locked_slot  Locked slot record.
	 * @param string           $target_state Target state ('available' or 'unavailable').
	 * @return bool True when row was updated.
	 * @throws SlotStateException When slot is terminal/locked or target state is invalid.
	 */
	public function set_admin_availability( DoctorSlotRecord $locked_slot, string $target_state ): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			$target_state,
			SlotState::ACTOR_CALENDAR_ADMIN
		);

		$this->utc_guard->verify_utc_session( $this->connection );

		$enabled = SlotState::AVAILABLE === $target_state ? 1 : 0;
		$table   = $this->table_name();

		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `state` = ?, `enabled` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ?",
			[ $target_state, $enabled, $locked_slot->slot_id_binary(), $locked_slot->state() ]
		);

		return 1 === $affected;
	}

	/**
	 * Rebuilds only local_date and local_start_time during controlled timezone migration while keeping UTC instants and states immutable.
	 *
	 * @param DoctorSlotRecord $locked_slot          Locked slot record.
	 * @param string           $new_local_date       Reprojected Gregorian YYYY-MM-DD local date.
	 * @param string           $new_local_start_time Reprojected 24-hour HH:mm:ss local start time.
	 * @return bool
	 * @throws SlotStateException When slot is booking_in_progress or inputs are invalid.
	 */
	public function update_local_projection_preserving_utc(
		DoctorSlotRecord $locked_slot,
		string $new_local_date,
		string $new_local_start_time
	): bool {
		if ( SlotState::BOOKING_IN_PROGRESS === $locked_slot->state() ) {
			throw new SlotStateException( 'Cannot reproject a slot while booking_in_progress is active.' );
		}

		$norm_date = LocalDateTimeProjector::parse_local_date( $new_local_date )['formatted'];
		$norm_time = LocalDateTimeProjector::parse_local_time( $new_local_start_time, false )['formatted_hms'];

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `local_date` = ?, `local_start_time` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ?",
			[ $norm_date, $norm_time, $locked_slot->slot_id_binary() ]
		);

		return 1 === $affected;
	}

	/**
	 * Atomically converts an available enabled slot into a database-backed booking_in_progress commit lease.
	 *
	 * @param DoctorSlotRecord $locked_slot       Locked slot record.
	 * @param string           $commit_token_hash 32-byte binary SHA-256 commit token digest.
	 * @param int              $lease_seconds     Commit lease TTL in seconds (default 120).
	 * @return bool
	 * @throws SlotStateException When state transition, enabled flag, token hash, or lease TTL is invalid.
	 */
	public function start_commit_lease(
		DoctorSlotRecord $locked_slot,
		string $commit_token_hash,
		int $lease_seconds = NonSecretConfig::COMMIT_LEASE_SECONDS
	): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			SlotState::BOOKING_IN_PROGRESS,
			SlotState::ACTOR_BOOKING_WORKER
		);

		if ( ! $locked_slot->enabled() ) {
			throw new SlotStateException( 'Cannot start a booking commit lease on a disabled slot.' );
		}

		$this->assert_binary_hash( $commit_token_hash );
		if ( $lease_seconds < 1 ) {
			throw new SlotStateException( 'Commit lease duration must be at least 1 second.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `state` = ?, `commit_token_hash` = ?, `commit_started_at` = UTC_TIMESTAMP(6), `commit_expires_at` = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND), `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ? AND `enabled` = 1",
			[
				SlotState::BOOKING_IN_PROGRESS,
				$commit_token_hash,
				$lease_seconds,
				$locked_slot->slot_id_binary(),
				SlotState::AVAILABLE,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Finalizes a booking_in_progress slot to terminal booked state for the matching commit token hash.
	 *
	 * @param DoctorSlotRecord $locked_slot       Locked slot record.
	 * @param string           $commit_token_hash 32-byte binary commit token digest.
	 * @return bool
	 * @throws SlotStateException When state or commit token hash mismatches.
	 */
	public function finalize_booked_from_commit( DoctorSlotRecord $locked_slot, string $commit_token_hash ): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			SlotState::BOOKED,
			SlotState::ACTOR_BOOKING_WORKER
		);
		$this->assert_matching_commit_hash( $locked_slot, $commit_token_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `state` = ?, `commit_token_hash` = NULL, `commit_started_at` = NULL, `commit_expires_at` = NULL, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ? AND `commit_token_hash` = ?",
			[
				SlotState::BOOKED,
				$locked_slot->slot_id_binary(),
				SlotState::BOOKING_IN_PROGRESS,
				$commit_token_hash,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Releases a worker-handled definite-failure/ambiguous booking_in_progress lease back to available for matching token hash.
	 *
	 * @param DoctorSlotRecord $locked_slot       Locked slot record.
	 * @param string           $commit_token_hash 32-byte binary commit token digest.
	 * @return bool
	 * @throws SlotStateException When state or commit token hash mismatches.
	 */
	public function release_commit_to_available( DoctorSlotRecord $locked_slot, string $commit_token_hash ): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			SlotState::AVAILABLE,
			SlotState::ACTOR_BOOKING_WORKER
		);
		$this->assert_matching_commit_hash( $locked_slot, $commit_token_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `state` = ?, `enabled` = 1, `commit_token_hash` = NULL, `commit_started_at` = NULL, `commit_expires_at` = NULL, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ? AND `commit_token_hash` = ?",
			[
				SlotState::AVAILABLE,
				$locked_slot->slot_id_binary(),
				SlotState::BOOKING_IN_PROGRESS,
				$commit_token_hash,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Transitions an expired booking_in_progress slot to needs_review_locked (never available).
	 *
	 * @param DoctorSlotRecord       $locked_slot      Locked slot record.
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return bool
	 */
	public function recover_expired_commit_to_needs_review( DoctorSlotRecord $locked_slot, ?DateTimeImmutable $captured_utc_now = null ): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			SlotState::NEEDS_REVIEW_LOCKED,
			SlotState::ACTOR_RECOVERY
		);
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null === $captured_utc_now ) {
			$affected = $this->connection->execute(
				"UPDATE `{$table}` SET `state` = ?, `commit_token_hash` = NULL, `commit_started_at` = NULL, `commit_expires_at` = NULL, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ? AND `commit_expires_at` <= UTC_TIMESTAMP(6)",
				[
					SlotState::NEEDS_REVIEW_LOCKED,
					$locked_slot->slot_id_binary(),
					SlotState::BOOKING_IN_PROGRESS,
				]
			);
		} else {
			$now_str  = InstantCodec::format_db_utc( $captured_utc_now );
			$affected = $this->connection->execute(
				"UPDATE `{$table}` SET `state` = ?, `commit_token_hash` = NULL, `commit_started_at` = NULL, `commit_expires_at` = NULL, `updated_at` = ? WHERE `slot_id` = ? AND `state` = ? AND `commit_expires_at` <= ?",
				[
					SlotState::NEEDS_REVIEW_LOCKED,
					$now_str,
					$locked_slot->slot_id_binary(),
					SlotState::BOOKING_IN_PROGRESS,
					$now_str,
				]
			);
		}

		return 1 === $affected;
	}

	/**
	 * Finalizes a needs_review_locked slot solely to booked or unavailable via authorized incident workflow.
	 *
	 * @param DoctorSlotRecord $locked_slot  Locked slot record.
	 * @param string           $target_state Either 'booked' or 'unavailable'.
	 * @return bool
	 * @throws SlotStateException When slot is not needs_review_locked or target_state tries to reopen availability.
	 */
	public function finalize_needs_review( DoctorSlotRecord $locked_slot, string $target_state ): bool {
		SlotState::assert_transition_allowed(
			$locked_slot->state(),
			$target_state,
			SlotState::ACTOR_INCIDENT_FINALIZATION
		);
		$this->utc_guard->verify_utc_session( $this->connection );

		$enabled  = SlotState::UNAVAILABLE === $target_state ? 0 : ( $locked_slot->enabled() ? 1 : 0 );
		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `state` = ?, `enabled` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ?",
			[
				$target_state,
				$enabled,
				$locked_slot->slot_id_binary(),
				SlotState::NEEDS_REVIEW_LOCKED,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Deletes an unbooked/non-terminal configured slot (used when calendar save or catalog delete unconfigures it).
	 *
	 * Prohibits early deletion of booked, needs_review_locked, or booking_in_progress rows.
	 *
	 * @param DoctorSlotRecord $locked_slot Locked slot record.
	 * @return bool
	 * @throws SlotStateException When attempting to delete a terminal or commit-locked slot.
	 */
	public function delete_unconfigured_slot( DoctorSlotRecord $locked_slot ): bool {
		if ( $locked_slot->is_terminal_or_locked() ) {
			throw new SlotStateException( 'Terminal or in-progress slots cannot be deleted before ends_at_utc passes.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->table_name();
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `state` IN (?, ?)",
			[
				$locked_slot->slot_id_binary(),
				SlotState::AVAILABLE,
				SlotState::UNAVAILABLE,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Deletes up to batch_limit past slots strictly where ends_at_utc <= UTC_TIMESTAMP(6).
	 *
	 * @param int $batch_limit Bounded cleanup batch size (>= 1).
	 * @return int Number of deleted rows.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function delete_past_slots_batch( int $batch_limit = 100 ): int {
		if ( $batch_limit < 1 ) {
			throw new SlotStateException( 'Cleanup batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6) ORDER BY `ends_at_utc` ASC LIMIT ?",
			[ $batch_limit ]
		);
	}

	/**
	 * Selects up to batch_limit binary slot_ids of past slots strictly where ends_at_utc <= UTC now using the past index (IMP-025).
	 *
	 * Never infers pastness from local_date (TZ §5 / TZ-26).
	 *
	 * @param int                    $batch_limit      Bounded batch size (>= 1).
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return string[] List of 16-byte binary slot_id values.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function find_past_slot_ids( int $batch_limit = 100, ?DateTimeImmutable $captured_utc_now = null ): array {
		if ( $batch_limit < 1 ) {
			throw new SlotStateException( 'Cleanup batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null === $captured_utc_now ) {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6) ORDER BY `ends_at_utc` ASC, `slot_id` ASC LIMIT ?",
				[ $batch_limit ]
			);
		} else {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `ends_at_utc` <= ? ORDER BY `ends_at_utc` ASC, `slot_id` ASC LIMIT ?",
				[ InstantCodec::format_db_utc( $captured_utc_now ), $batch_limit ]
			);
		}

		$slot_ids = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['slot_id'] ) && is_string( $row['slot_id'] ) && Uuid::is_valid_binary( $row['slot_id'] ) ) {
				$slot_ids[] = $row['slot_id'];
			}
		}

		return $slot_ids;
	}

	/**
	 * Deletes one locked past slot strictly after ends_at_utc and never while booking_in_progress (IMP-025 / TZ §5).
	 *
	 * @param DoctorSlotRecord       $locked_slot      Locked slot record.
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return bool True when exactly one past slot row was deleted.
	 * @throws SlotStateException When attempting to delete an in-progress commit lease.
	 */
	public function delete_past_slot_under_lock( DoctorSlotRecord $locked_slot, ?DateTimeImmutable $captured_utc_now = null ): bool {
		if ( SlotState::BOOKING_IN_PROGRESS === $locked_slot->state() ) {
			throw new SlotStateException( 'In-progress booking commit slots must be finalized or recovered before past-slot cleanup.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null === $captured_utc_now ) {
			$affected = $this->connection->execute(
				"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `ends_at_utc` <= UTC_TIMESTAMP(6) AND `state` <> ?",
				[ $locked_slot->slot_id_binary(), SlotState::BOOKING_IN_PROGRESS ]
			);
		} else {
			$affected = $this->connection->execute(
				"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `ends_at_utc` <= ? AND `state` <> ?",
				[ $locked_slot->slot_id_binary(), InstantCodec::format_db_utc( $captured_utc_now ), SlotState::BOOKING_IN_PROGRESS ]
			);
		}

		return 1 === $affected;
	}

	/**
	 * Hydrates DoctorSlotRecord instances from raw database rows.
	 *
	 * @param array<int, array<string, mixed>> $rows Raw query rows.
	 * @return DoctorSlotRecord[]
	 */
	private function hydrate_rows( array $rows ): array {
		$records = [];

		foreach ( $rows as $row ) {
			$records[] = DoctorSlotRecord::from_row( $row );
		}

		return $records;
	}

	/**
	 * Validates a 16-byte binary UUID.
	 *
	 * @param string $binary Binary UUID.
	 * @param string $field  Field name for exception clarity.
	 * @return void
	 * @throws SlotStateException When value is not 16 bytes.
	 */
	private function assert_binary_uuid( string $binary, string $field ): void {
		if ( ! Uuid::is_valid_binary( $binary ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field identifier in internal exception.
			throw new SlotStateException( sprintf( 'Field "%s" must be a 16-byte binary UUID.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Validates a 32-byte binary SHA-256 digest.
	 *
	 * @param string $hash Binary digest.
	 * @return void
	 * @throws SlotStateException When digest length is not 32 bytes.
	 */
	private function assert_binary_hash( string $hash ): void {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $hash ) ) {
			throw new SlotStateException( 'Commit token hash must be exactly 32 binary bytes.' );
		}
	}

	/**
	 * Verifies commit token hash presence and constant-time equality against a locked slot record.
	 *
	 * @param DoctorSlotRecord $locked_slot       Locked booking_in_progress slot.
	 * @param string           $commit_token_hash Presented 32-byte binary commit hash.
	 * @return void
	 * @throws SlotStateException When commit hash is malformed or does not match.
	 */
	private function assert_matching_commit_hash( DoctorSlotRecord $locked_slot, string $commit_token_hash ): void {
		$this->assert_binary_hash( $commit_token_hash );

		$stored = $locked_slot->commit_token_hash();
		if ( null === $stored || ! Crypto::equals( $stored, $commit_token_hash ) ) {
			throw new SlotStateException( 'Commit token hash does not match the active commit lease.' );
		}
	}
}
