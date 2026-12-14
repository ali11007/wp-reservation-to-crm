<?php
/**
 * Real MySQL/InnoDB integration tests for IMP-041 (TEST TZ-01, TZ-02, TZ-09, TZ-17..25, and BR-011 persistence inspection).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\BookingApplicationResult;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationException;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\WpOptionIncidentStore;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Automates real-DB DATETIME(6) microsecond fidelity, controlled InnoDB migration, and strict zero-customer-persistence inspection.
 */
final class TimezoneAndRetentionIntegrationTest extends TestCase {

	/**
	 * Isolated integration table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mctzit_';

	/**
	 * Deterministic cipher master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'imp-041-timezone-and-retention-master-key';

	/**
	 * Deterministic HMAC secret for hold/context hashing.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'imp-041-timezone-and-retention-hmac-secret';

	/**
	 * First independent mysqli connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_a = null;

	/**
	 * Second independent mysqli connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_b = null;

	/**
	 * Opens connections and creates fresh schema on isolated prefix.
	 */
	protected function set_up(): void {
		parent::set_up();

		[ $this->conn_a, $this->conn_b ] = DatabaseTestConnectionFactory::open_pair();
		$this->drop_test_tables();

		$db       = new MysqliDatabaseConnection( $this->conn_a );
		$config   = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$migrator = new SchemaMigrator( $db, $config, new InMemorySchemaVersionStore( 0 ) );
		$migrator->migrate();
	}

	/**
	 * Cleans open transactions, drops isolated tables, and closes connections.
	 */
	protected function tear_down(): void {
		if ( $this->conn_a instanceof mysqli ) {
			try {
				$this->conn_a->rollback();
			} catch ( mysqli_sql_exception $e ) {
				unset( $e );
			}
			$this->drop_test_tables();
			$this->conn_a->close();
			$this->conn_a = null;
		}

		if ( $this->conn_b instanceof mysqli ) {
			try {
				$this->conn_b->rollback();
			} catch ( mysqli_sql_exception $e ) {
				unset( $e );
			}
			$this->conn_b->close();
			$this->conn_b = null;
		}

		parent::tear_down();
	}

	/**
	 * Verifies TZ-01, TZ-02, and TZ-09 across real MySQL DATETIME(6) columns under mismatched PHP and SQL session timezones.
	 */
	public function test_tz01_tz02_tz09_real_mysql_microsecond_roundtrip_across_representative_columns(): void {
		$prev_php_tz = date_default_timezone_get();
		// Deliberately set PHP runtime timezone different from WordPress site timezone (America/New_York / Asia/Tehran) per TZ-02.
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberate TZ-02 runtime isolation check.
		date_default_timezone_set( 'Pacific/Auckland' );

		try {
			$target_api = '2030-01-15T14:00:00.123456Z';
			$target_dt  = InstantCodec::parse_api_rfc3339( $target_api );
			$target_db  = InstantCodec::format_db_utc( $target_dt );
			$end_db     = InstantCodec::format_db_utc( $target_dt->modify( '+30 minutes' ) );

			// Intentionally poison conn_a session timezone before TransactionRunner resets and verifies +00:00.
			$this->conn_a->query( "SET time_zone = '+05:45'" );
			$db_a   = new MysqliDatabaseConnection( $this->conn_a );
			$config = new NonSecretConfig(
				static fn ( string $name, $default_val ) => $default_val,
				static fn (): string => 'America/New_York',
				self::TEST_PREFIX
			);
			$tx     = new TransactionRunner( $db_a );

			$doctor_id    = Uuid::generate_v4_binary();
			$service_id   = Uuid::generate_v4_binary();
			$slot_id      = Uuid::generate_v4_binary();
			$draft_id     = Uuid::generate_v4_binary();
			$tombstone_id = Uuid::generate_v4_binary();
			$ctx_hash     = Crypto::hash_token( 'tz01-context' );

			$tx->run(
				static function ( DatabaseConnectionInterface $conn ) use (
					$config,
					$doctor_id,
					$service_id,
					$slot_id,
					$draft_id,
					$tombstone_id,
					$ctx_hash,
					$target_db,
					$end_db
				): void {
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_scheduling_settings' ) . "` (`settings_id`, `duration_minutes`, `day_start`, `day_end`, `site_timezone`, `revision`, `created_at`, `updated_at`) VALUES (1, 30, '09:00:00', '12:00:00', 'America/New_York', 1, ?, ?)",
						[ $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_didar_settings' ) . "` (`settings_id`, `is_enabled`, `base_url`, `api_key_ciphertext`, `key_version`, `owner_id`, `pipeline_id`, `stage_id`, `created_at`, `updated_at`) VALUES (1, 1, 'https://app.didar.me', 'v1:test', 1, 'o1', 'p1', 's1', ?, ?)",
						[ $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_didar_field_map' ) . "` (`local_key`, `didar_key`, `expected_type`, `is_required`, `verified_at`, `created_at`, `updated_at`) VALUES ('first_name', 'Field_1', 'Text', 1, ?, ?, ?)",
						[ $target_db, $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_booking_terms_settings' ) . "` (`settings_id`, `terms_fa`, `terms_ar`, `terms_en`, `created_at`, `updated_at`) VALUES (1, 'قوانین', 'الشروط', 'Terms', ?, ?)",
						[ $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_doctors' ) . "` (`doctor_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `created_at`, `updated_at`) VALUES (?, 'دکتر', 'طبيب', 'Doctor', 1, ?, ?)",
						[ $doctor_id, $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_calendar_revisions' ) . '` (`doctor_id`, `revision`, `scheduling_revision`, `updated_at`) VALUES (?, 1, 1, ?)',
						[ $doctor_id, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_services' ) . "` (`service_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `gender_rule`, `fields_json`, `created_at`, `updated_at`) VALUES (?, 'ویزیت', 'استشارة', 'Visit', 1, 'any', '[]', ?, ?)",
						[ $service_id, $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_doctor_slots' ) . "` (`slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `state`, `enabled`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at`) VALUES (?, ?, '2030-01-15', '09:00:00', ?, ?, 'booking_in_progress', 1, ?, ?, ?, ?, ?)",
						[ $slot_id, $doctor_id, $target_db, $end_db, Crypto::hash_token( 'tz01-commit' ), $target_db, $end_db, $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_hold_contexts' ) . '` (`context_hash`, `current_slot_id`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?)',
						[ $ctx_hash, $slot_id, $target_db, $target_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_slot_holds' ) . '` (`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`) VALUES (?, ?, ?, ?, ?)',
						[ $slot_id, $ctx_hash, Crypto::hash_token( 'tz01-tok' ), $target_db, $end_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_calendar_drafts' ) . "` (`draft_id`, `doctor_id`, `owner_user_id`, `tab_nonce_hash`, `base_revision`, `base_scheduling_revision`, `draft_revision`, `selection_json`, `created_at`, `updated_at`, `expires_at`) VALUES (?, ?, 7, ?, 1, 1, 1, '[]', ?, ?, ?)",
						[ $draft_id, $doctor_id, Crypto::hash_token( 'tz01-tab' ), $target_db, $target_db, $end_db ]
					);
					$conn->execute(
						'INSERT INTO `' . $config->table_name( 'mc_booked_tombstones' ) . "` (`tombstone_id`, `slot_id`, `doctor_id`, `service_id`, `doctor_name_fa`, `doctor_name_ar`, `doctor_name_en`, `starts_at_utc`, `ends_at_utc`, `terminal_state`, `created_at`) VALUES (?, ?, ?, ?, 'دکتر', 'طبيب', 'Doctor', ?, ?, 'booked', ?)",
						[ $tombstone_id, $slot_id, $doctor_id, $service_id, $target_db, $end_db, $target_db ]
					);
				}
			);

			// Read back from independent conn_b under UTC session and verify exact 6-digit microsecond fidelity across all tables.
			$columns_to_verify = [
				'mc_scheduling_settings'    => [ 'created_at', 'updated_at' ],
				'mc_didar_settings'         => [ 'created_at', 'updated_at' ],
				'mc_didar_field_map'        => [ 'verified_at', 'created_at', 'updated_at' ],
				'mc_booking_terms_settings' => [ 'created_at', 'updated_at' ],
				'mc_doctors'                => [ 'created_at', 'updated_at' ],
				'mc_calendar_revisions'     => [ 'updated_at' ],
				'mc_services'               => [ 'created_at', 'updated_at' ],
				'mc_doctor_slots'           => [ 'starts_at_utc', 'commit_started_at', 'created_at', 'updated_at' ],
				'mc_hold_contexts'          => [ 'created_at', 'updated_at' ],
				'mc_slot_holds'             => [ 'issued_at' ],
				'mc_calendar_drafts'        => [ 'created_at', 'updated_at' ],
				'mc_booked_tombstones'      => [ 'starts_at_utc', 'created_at' ],
			];

			foreach ( $columns_to_verify as $suffix => $cols ) {
				$table = self::TEST_PREFIX . $suffix;
				$row   = $this->conn_b->query( 'SELECT * FROM `' . $table . '` LIMIT 1' )->fetch_assoc();
				$this->assertIsArray( $row );
				foreach ( $cols as $col ) {
					$this->assertSame( $target_db, $row[ $col ], "DB column {$suffix}.{$col} lost microsecond UTC precision." );
					$this->assertSame(
						$target_api,
						InstantCodec::format_api_utc( InstantCodec::parse_db_utc( (string) $row[ $col ] ) ),
						"API RFC3339 round-trip mismatch for {$suffix}.{$col}."
					);
				}
			}

			// TZ-09: Confirm repository reads back exact UTC instant and projection reflects New York (-05:00), not Pacific/Auckland (+13:00).
			$slot_repo = new DoctorSlotRepository( new MysqliDatabaseConnection( $this->conn_b ), $config );
			$loaded    = $slot_repo->find_by_id( $slot_id );
			$this->assertNotNull( $loaded );
			$this->assertSame( '2030-01-15', $loaded->local_date() );
			$this->assertSame( '09:00:00', $loaded->local_start_time() );
			$this->assertSame( $target_api, InstantCodec::format_api_utc( $loaded->starts_at_utc() ) );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restore runtime timezone.
			date_default_timezone_set( $prev_php_tz );
		}
	}

	/**
	 * Verifies TZ-17 through TZ-23 controlled UTC-preserving timezone migration, booking_in_progress blocking, and real InnoDB rollback on failure.
	 */
	public function test_tz17_to_tz23_controlled_migration_blocking_rollback_and_utc_preservation_real_innodb(): void {
		$db_a = new MysqliDatabaseConnection( $this->conn_a );
		$db_b = new MysqliDatabaseConnection( $this->conn_b );

		$wp_timezone = 'Asia/Tehran';
		$maintenance = false;

		$make_config = static function () use ( &$wp_timezone, &$maintenance ): NonSecretConfig {
			return new NonSecretConfig(
				static function ( string $name, $default_val = null ) use ( &$maintenance ) {
					return NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ? $maintenance : $default_val;
				},
				static function () use ( &$wp_timezone ): string {
					return $wp_timezone;
				},
				self::TEST_PREFIX
			);
		};

		$config_a     = $make_config();
		$tx_a         = new TransactionRunner( $db_a );
		$slots_a      = new DoctorSlotRepository( $db_a, $config_a );
		$holds_a      = new SlotHoldRepository( $db_a, $config_a );
		$drafts_a     = new CalendarDraftRepository( $db_a, $config_a );
		$settings_a   = new SchedulingSettingsRepository( $db_a, $config_a );
		$docs_a       = new DoctorRepository( $db_a, $config_a );
		$invalidator  = new AdministrativeSlotInvalidator( $slots_a, $holds_a, $tx_a, $docs_a );
		$cap_guard    = new CapabilityGuard( static fn ( string $c ): bool => 'manage_options' === $c, static fn (): bool => true );
		$maint_store  = new SchedulingMaintenanceStore(
			static function ( string $opt, $default_val = false ) use ( &$maintenance ) {
				unset( $opt, $default_val );

				return $maintenance;
			},
			static function ( string $opt, $val ) use ( &$maintenance ): bool {
				unset( $opt );
				$maintenance = (bool) $val;

				return true;
			}
		);
		$tz_authority = new TimezoneAuthority( $config_a );

		$doctor_id  = Uuid::generate_v4_binary();
		$s_avail    = Uuid::generate_v4_binary();
		$s_booked   = Uuid::generate_v4_binary();
		$s_locked   = Uuid::generate_v4_binary();
		$s_progress = Uuid::generate_v4_binary();
		$draft_id   = Uuid::generate_v4_binary();

		$tx_a->run(
			static function ( DatabaseConnectionInterface $conn ) use (
				$config_a,
				$settings_a,
				$docs_a,
				$slots_a,
				$drafts_a,
				$doctor_id,
				$s_avail,
				$s_booked,
				$s_locked,
				$s_progress,
				$draft_id
			): void {
				$now_utc = InstantCodec::parse_db_utc( (string) $conn->get_var( 'SELECT UTC_TIMESTAMP(6)' ) );
				$fut_day = $now_utc->modify( '+5 days' )->format( 'Y-m-d' );
				$tehran  = new DateTimeZone( 'Asia/Tehran' );

				$settings_a->insert_initial( new GridConfiguration( 30, '09:00', '13:00' ), 'Asia/Tehran' );
				$docs_a->insert_with_calendar_revision( $doctor_id, new LocalizedNameSet( 'دکتر', 'طبيب', 'Dr. TZ' ), true );

				$p1 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '09:00:00', $tehran );
				$slots_a->create_configured_slot( $s_avail, $doctor_id, $p1->local_date(), $p1->local_start_time(), $p1->utc_instant(), $p1->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );

				$p2 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '10:00:00', $tehran );
				$slots_a->create_configured_slot( $s_booked, $doctor_id, $p2->local_date(), $p2->local_start_time(), $p2->utc_instant(), $p2->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );

				$p3 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '11:00:00', $tehran );
				$slots_a->create_configured_slot( $s_locked, $doctor_id, $p3->local_date(), $p3->local_start_time(), $p3->utc_instant(), $p3->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );

				$p4 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '12:00:00', $tehran );
				$slots_a->create_configured_slot( $s_progress, $doctor_id, $p4->local_date(), $p4->local_start_time(), $p4->utc_instant(), $p4->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );

				// Seed active hold on s_avail and private calendar draft.
				$ctx_hash = Crypto::hash_token( 'tz-mig-ctx' );
				$conn->execute(
					'INSERT INTO `' . $config_a->table_name( 'mc_hold_contexts' ) . '` (`context_hash`, `current_slot_id`, `created_at`, `updated_at`) VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
					[ $ctx_hash, $s_avail ]
				);
				$conn->execute(
					'INSERT INTO `' . $config_a->table_name( 'mc_slot_holds' ) . '` (`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`) VALUES (?, ?, ?, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 10 MINUTE))',
					[ $s_avail, $ctx_hash, Crypto::hash_token( 'tz-mig-tok' ) ]
				);
				$drafts_a->create_draft( $draft_id, $doctor_id, 1, Crypto::hash_token( 'tz-mig-tab' ), 1, 1, '[]' );
			}
		);

		$slots_tbl = self::TEST_PREFIX . 'mc_doctor_slots';
		$this->conn_a->query( "UPDATE `{$slots_tbl}` SET `state` = 'booked', `enabled` = 0 WHERE `slot_id` = UNHEX('" . bin2hex( $s_booked ) . "')" );
		$this->conn_a->query( "UPDATE `{$slots_tbl}` SET `state` = 'needs_review_locked', `enabled` = 0 WHERE `slot_id` = UNHEX('" . bin2hex( $s_locked ) . "')" );
		$this->conn_a->query( "UPDATE `{$slots_tbl}` SET `state` = 'booking_in_progress', `enabled` = 1, `commit_token_hash` = UNHEX('" . bin2hex( Crypto::hash_token( 'mig-commit' ) ) . "'), `commit_started_at` = UTC_TIMESTAMP(6), `commit_expires_at` = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 120 SECOND) WHERE `slot_id` = UNHEX('" . bin2hex( $s_progress ) . "')" );

		// Switch WordPress timezone to America/New_York -> mirror mismatch gate activates.
		$wp_timezone = 'America/New_York';
		$mig_svc     = new TimezoneMigrationService( $db_a, $settings_a, $slots_a, $holds_a, $drafts_a, $invalidator, $tx_a, $cap_guard, $tz_authority, $maint_store, static fn (): int => 42 );

		// TZ-20: booking_in_progress blocks preview & migration without mutating holds, slots, drafts, or mirror.
		$preview_blocked = $mig_svc->preview_migration();
		$this->assertFalse( $preview_blocked->can_migrate() );
		$this->assertTrue( $preview_blocked->blocked_by_in_progress() );

		try {
			$mig_svc->migrate_timezone( true, 1 );
			$this->fail( 'Expected TZ-20 migration_blocked_booking_in_progress.' );
		} catch ( TimezoneMigrationException $exception ) {
			$this->assertSame( TimezoneMigrationException::CODE_BLOCKED_IN_PROGRESS, $exception->error_code() );
		}

		// Clear booking_in_progress -> unavailable.
		$this->conn_a->query( "UPDATE `{$slots_tbl}` SET `state` = 'unavailable', `enabled` = 0, `commit_token_hash` = NULL, `commit_started_at` = NULL, `commit_expires_at` = NULL WHERE `slot_id` = UNHEX('" . bin2hex( $s_progress ) . "')" );

		// Record original UTC instants + local dates before TZ-23 failure injection.
		$orig_s_avail = ( new DoctorSlotRepository( $db_b, $config_a ) )->find_by_id( $s_avail );
		$this->assertNotNull( $orig_s_avail );

		// TZ-23: Inject real SQL failure at final settings mirror update -> real InnoDB ROLLBACK preserves slots, holds, drafts, and mismatch gate.
		$failing_conn = new class( $db_a ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Underlying real mysqli connection adapter.
			 *
			 * @var MysqliDatabaseConnection
			 */
			private MysqliDatabaseConnection $inner;

			/**
			 * Constructor.
			 *
			 * @param MysqliDatabaseConnection $inner Underlying real connection.
			 */
			public function __construct( MysqliDatabaseConnection $inner ) {
				$this->inner = $inner;
			}

			/**
			 * Delegates non-parameterized queries.
			 *
			 * @param string $sql SQL string.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				return $this->inner->query( $sql );
			}

			/**
			 * Delegates scalar queries.
			 *
			 * @param string $sql SQL string.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				return $this->inner->get_var( $sql );
			}

			/**
			 * Delegates error suppression toggle.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $this->inner->suppress_errors( $suppress );
			}

			/**
			 * Delegates parameterized SELECTs.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Bound params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				return $this->inner->get_rows( $sql, $params );
			}

			/**
			 * Throws simulated DB failure specifically on the mirror update step to force real InnoDB rollback.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Bound params.
			 * @return int
			 * @throws DatabaseQueryException When settings update runs.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'UPDATE `' . TimezoneAndRetentionIntegrationTest::TEST_PREFIX_REF . 'mc_scheduling_settings`' ) ) {
					throw new DatabaseQueryException( 'Simulated DB failure during TZ-23 migration mirror write', 2006, 'HY000' );
				}

				return $this->inner->execute( $sql, $params );
			}
		};

		$tx_fail    = new TransactionRunner( $failing_conn );
		$slots_f    = new DoctorSlotRepository( $failing_conn, $config_a );
		$holds_f    = new SlotHoldRepository( $failing_conn, $config_a );
		$drafts_f   = new CalendarDraftRepository( $failing_conn, $config_a );
		$settings_f = new SchedulingSettingsRepository( $failing_conn, $config_a );
		$docs_f     = new DoctorRepository( $failing_conn, $config_a );
		$mig_fail   = new TimezoneMigrationService( $failing_conn, $settings_f, $slots_f, $holds_f, $drafts_f, new AdministrativeSlotInvalidator( $slots_f, $holds_f, $tx_fail, $docs_f ), $tx_fail, $cap_guard, $tz_authority, $maint_store, static fn (): int => 42 );

		try {
			$mig_fail->migrate_timezone( true, 1 );
			$this->fail( 'Expected DatabaseQueryException during TZ-23 simulated failure.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertStringContainsString( 'Simulated DB failure', $exception->getMessage() );
		}

		// Verify real InnoDB rollback left holds, drafts, local_date, local_start_time, and Asia/Tehran mirror completely unchanged.
		$after_rb = ( new DoctorSlotRepository( $db_b, $config_a ) )->find_by_id( $s_avail );
		$this->assertSame( $orig_s_avail->local_date(), $after_rb->local_date() );
		$this->assertSame( $orig_s_avail->local_start_time(), $after_rb->local_start_time() );
		$this->assertSame( 1, (int) $this->conn_b->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_slot_holds`' )->fetch_assoc()['c'] );
		$this->assertSame( 1, (int) $this->conn_b->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_calendar_drafts`' )->fetch_assoc()['c'] );
		$this->assertSame( 'Asia/Tehran', ( new SchedulingSettingsRepository( $db_b, $config_a ) )->get()->site_timezone() );

		// TZ-18, TZ-19, TZ-21, TZ-22: Confirmed migration commits atomically preserving UTC bytes & terminal states while clearing holds/drafts.
		$migrated = $mig_svc->migrate_timezone( true, 1 );
		$this->assertSame( 'America/New_York', $migrated->new_timezone() );
		$this->assertSame( 2, $migrated->new_scheduling_revision() );
		$this->assertSame( 1, $migrated->invalidated_hold_count() );
		$this->assertSame( 1, $migrated->deleted_draft_count() );
		$this->assertFalse( $maintenance );

		$this->assertSame( 0, (int) $this->conn_b->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_slot_holds`' )->fetch_assoc()['c'] );
		$this->assertSame( 0, (int) $this->conn_b->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_calendar_drafts`' )->fetch_assoc()['c'] );

		$slots_repo_b = new DoctorSlotRepository( $db_b, $config_a );
		$ny_tz        = new DateTimeZone( 'America/New_York' );
		foreach ( [ $s_avail, $s_booked, $s_locked ] as $id ) {
			$reloaded = $slots_repo_b->find_by_id( $id );
			$this->assertNotNull( $reloaded );
			$expected_ny = LocalDateTimeProjector::project_utc_to_local( $reloaded->starts_at_utc(), $ny_tz );
			$this->assertSame( $expected_ny->local_date(), $reloaded->local_date() );
			$this->assertSame( $expected_ny->local_start_time(), $reloaded->local_start_time() );
		}
		$this->assertSame( InstantCodec::format_db_utc( $orig_s_avail->starts_at_utc() ), InstantCodec::format_db_utc( $slots_repo_b->find_by_id( $s_avail )->starts_at_utc() ) );
		$this->assertSame( SlotState::BOOKED, $slots_repo_b->find_by_id( $s_booked )->state() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $slots_repo_b->find_by_id( $s_locked )->state() );
	}

	/**
	 * Prefix constant accessible from anonymous DB decorator.
	 *
	 * @var string
	 */
	public const TEST_PREFIX_REF = self::TEST_PREFIX;

	/**
	 * Verifies TZ-02, TZ-24, TZ-25, and BR-011 end-to-end against real MySQL/InnoDB with full table & option persistence inspection.
	 */
	public function test_tz02_tz24_tz25_br011_real_innodb_booking_didar_formatting_and_zero_customer_persistence(): void {
		$prev_php_tz = date_default_timezone_get();
		// Deliberately set PHP timezone to Honolulu (-10:00) while WP is Asia/Tehran (+03:30) per TZ-02.
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberate TZ-02 isolation check.
		date_default_timezone_set( 'Pacific/Honolulu' );

		try {
			$db_a   = new MysqliDatabaseConnection( $this->conn_a );
			$config = new NonSecretConfig(
				static fn ( string $name, $default_val = null ) => $default_val,
				static fn (): string => 'Asia/Tehran',
				self::TEST_PREFIX
			);
			$tx     = new TransactionRunner( $db_a );
			$guard  = new CapabilityGuard( static fn ( string $c ): bool => 'manage_options' === $c, static fn (): bool => true );

			$options         = [];
			$incident_store  = new WpOptionIncidentStore(
				WpOptionIncidentStore::OPTION_NAME,
				WpOptionIncidentStore::DEFAULT_MAX_ENTRIES,
				static function ( string $k, $default_val = [] ) use ( &$options ) {
					return $options[ $k ] ?? $default_val;
				},
				static function ( string $k, $value ) use ( &$options ): bool {
					$options[ $k ] = $value;

					return true;
				}
			);
			$incident_logger = new IncidentLogger( $incident_store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );

			$doctors     = new DoctorRepository( $db_a, $config );
			$services    = new ServiceRepository( $db_a, $config );
			$assignments = new ServiceDoctorAssignmentRepository( $db_a, $config );
			$settings    = new SchedulingSettingsRepository( $db_a, $config );
			$slots       = new DoctorSlotRepository( $db_a, $config );
			$holds       = new SlotHoldRepository( $db_a, $config );
			$contexts    = new HoldContextRepository( $db_a, $config );
			$terms_repo  = new BookingTermsRepository( $db_a, $config );

			$didar_settings_repo = new DidarSettingsRepository( $db_a, $config );
			$cipher              = new DidarSecretCipher( self::TEST_MASTER_KEY );
			$map_repo            = new DidarFieldMapRepository( $db_a, $config );

			$doctor_id  = Uuid::generate_v4_binary();
			$service_id = Uuid::generate_v4_binary();
			$slot_ok_id = Uuid::generate_v4_binary();
			$slot_er_id = Uuid::generate_v4_binary();

			$tx->run(
				static function ( DatabaseConnectionInterface $conn ) use (
					$doctors,
					$services,
					$assignments,
					$settings,
					$slots,
					$terms_repo,
					$didar_settings_repo,
					$map_repo,
					$cipher,
					$doctor_id,
					$service_id,
					$slot_ok_id,
					$slot_er_id
				): void {
					$now_utc = InstantCodec::parse_db_utc( (string) $conn->get_var( 'SELECT UTC_TIMESTAMP(6)' ) );
					$tehran  = new DateTimeZone( 'Asia/Tehran' );
					$fut_day = $now_utc->setTimezone( $tehran )->modify( '+2 days' )->format( 'Y-m-d' );

					$settings->insert_initial( new GridConfiguration( 30, '09:00', '12:00' ), 'Asia/Tehran' );
					$didar_settings_repo->save(
						new DidarSettingsRecord(
							true,
							'https://app.didar.me',
							$cipher->encrypt( 'super-secret-didar-api-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
							DidarSecretCipher::CURRENT_KEY_VERSION,
							'owner-1',
							'pipe-1',
							'stage-1',
							$now_utc,
							$now_utc
						)
					);
					$registry = new ApprovedFixedFieldRegistry();
					foreach ( $registry->fixed_definitions() as $def ) {
						$map_repo->upsert_map( $def->local_key(), $def->didar_key(), $def->expected_type(), true, $now_utc );
					}
					$terms_repo->save( 'قوانین کلینیک', 'شروط العيادة', 'Clinic Terms' );

					$doctors->insert_with_calendar_revision( $doctor_id, new LocalizedNameSet( 'دکتر مریم نوری', 'د. مريم نوري', 'Dr. Nouri' ), true );
					$services->insert( $service_id, new LocalizedNameSet( 'مشاوره عمومی', 'استشارة عامة', 'General Consult' ), true, 'any', null, null, [] );
					$assignments->insert_assignment( $service_id, $doctor_id );

					$p1 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '09:30:00', $tehran );
					$slots->create_configured_slot( $slot_ok_id, $doctor_id, $p1->local_date(), $p1->local_start_time(), $p1->utc_instant(), $p1->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );

					$p2 = LocalDateTimeProjector::resolve_local_to_utc( $fut_day, '10:30:00', $tehran );
					$slots->create_configured_slot( $slot_er_id, $doctor_id, $p2->local_date(), $p2->local_start_time(), $p2->utc_instant(), $p2->utc_instant()->modify( '+30 minutes' ), SlotState::AVAILABLE, true );
				}
			);

			$didar_settings_svc = new DidarSettingsService( $didar_settings_repo, $cipher, $tx, $guard );
			$readiness          = new IntegrationReadinessEvaluator( $didar_settings_svc, $map_repo, $guard );
			$tz_auth            = new TimezoneAuthority( $config );
			$maint_store        = new SchedulingMaintenanceStore( static fn (): bool => false );

			$availability_svc = new PublicAvailabilityService( $db_a, $doctors, $assignments, $settings, $slots, $holds, $readiness, $tz_auth, $maint_store );
			$hold_svc         = new SlotHoldService( $db_a, $tx, $contexts, $slots, $holds, $doctors, $assignments, $settings, $readiness, $tz_auth, $maint_store );
			$commit_svc       = new BookingCommitService( $db_a, $tx, $contexts, $slots, $holds, $doctors, $assignments, $settings, $readiness, $tz_auth, $maint_store );
			$challenge_store  = new InMemoryChallengeStore();
			$captcha_svc      = new ArithmeticCaptchaService(
				new SingleUseCaptchaBinding( $challenge_store, self::TEST_HMAC_SECRET ),
				static fn (): array => [
					'left'  => 4,
					'op'    => '+',
					'right' => 5,
				]
			);
			$validator        = new PublicBookingDetailsValidator( $captcha_svc, new DidarExtraFieldMappingChecker( $map_repo ), new BookingTermsService( $terms_repo, $tx, $guard ) );
			$adapter          = new MockDidarAdapter( true );
			$app_svc          = new BookingApplicationService(
				$readiness,
				$doctors,
				$services,
				$validator,
				$commit_svc,
				new PersonResolutionService( $adapter ),
				new DealPayloadMapper( $readiness, $didar_settings_svc, $tz_auth, $map_repo ),
				$adapter,
				$incident_logger
			);

			$doctor_uuid  = Uuid::from_binary( $doctor_id );
			$service_uuid = Uuid::from_binary( $service_id );
			$slot_ok_uuid = Uuid::from_binary( $slot_ok_id );
			$slot_er_uuid = Uuid::from_binary( $slot_er_id );
			$ctx          = new FormContext( Crypto::derive_context_hash( 'retention-visitor', self::TEST_HMAC_SECRET ), false );

			// TZ-25: Availability API & hold API emit explicit UTC Z instants.
			$grid = $availability_svc->get_doctor_availability( $doctor_uuid, $service_uuid )->to_rest_array();
			foreach ( $grid['slots'] as $cell ) {
				$this->assertStringEndsWith( 'Z', $cell['startsAt'] );
				$this->assertStringEndsWith( 'Z', $cell['endsAt'] );
			}

			$hold = $hold_svc->acquire_hold( $slot_ok_uuid, $doctor_uuid, $ctx, null, $service_uuid, 1 );
			$this->assertStringEndsWith( 'Z', $hold->to_rest_array()['issuedAt'] );
			$this->assertStringEndsWith( 'Z', $hold->to_rest_array()['expiresAt'] );

			// Queue confirmed Person + Deal and submit booking under Honolulu PHP timezone.
			$adapter
				->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none() )
				->queue_create_person_result( CreatePersonResult::created( 'didar-person-9876' ) )
				->queue_create_deal_result( CreateDealResult::created( 'didar-deal-5432' ) );

			$captcha = $captcha_svc->create_challenge( $ctx, 'fa' );
			$booked  = $app_svc->submit_booking(
				[
					'slot_id'              => $slot_ok_uuid,
					'doctor_id'            => $doctor_uuid,
					'service_id'           => $service_uuid,
					'hold_token'           => $hold->hold_token(),
					'scheduling_revision'  => 1,
					'locale'               => 'fa',
					'customer'             => [
						'firstName' => 'سارا',
						'lastName'  => 'کاظمی',
						'mobile'    => '09123456789',
						'age'       => 31,
						'gender'    => 'زن',
					],
					'terms_accepted'       => true,
					'captcha_challenge_id' => $captcha->challenge_id(),
					'captcha_answer'       => '9',
				],
				$ctx
			);
			$this->assertTrue( $booked->is_booked() );

			// TZ-24: Single UTC instant rendered to Asia/Tehran Jalali Persian numerals date & independent 24h time in Deal payload.
			$fixed_reg   = new ApprovedFixedFieldRegistry();
			$date_key    = $fixed_reg->find( ApprovedFixedFieldRegistry::KEY_APPOINTMENT_DATE )->didar_key();
			$time_key    = $fixed_reg->find( ApprovedFixedFieldRegistry::KEY_APPOINTMENT_TIME )->didar_key();
			$deal_req    = $adapter->recorded_calls()[3]['request']->to_didar_payload();
			$deal_fields = $deal_req['Deal']['Fields'];
			$this->assertSame( '۰۹:۳۰', $deal_fields[ $time_key ] );
			$this->assertMatchesRegularExpression( '/^[۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2}$/u', $deal_fields[ $date_key ] );
			$this->assertSame(
				'رزرو نوبت — سارا کاظمی — مشاوره عمومی — ' . $deal_fields[ $date_key ] . ' ' . $deal_fields[ $time_key ],
				$deal_req['Deal']['Title']
			);

			// BR-011: Full persistence inspection across ALL custom DB tables & incident option -> zero customer/CRM leakage on normal booking.
			$forbidden = [
				'سارا',
				'کاظمی',
				'9123456789',
				'didar-person-9876',
				'didar-deal-5432',
				'super-secret-didar-api-key',
			];
			$this->assertZeroSensitivePersistenceAcrossAllTables( $forbidden, $options );
			$this->assertSame( 0, $incident_logger->count_active_incidents() );

			// Failure path retention check: Person lookup error -> slot returns to available, and mc_incidents retains ONLY 30-day encrypted v1: mobile.
			$hold2    = $hold_svc->acquire_hold( $slot_er_uuid, $doctor_uuid, $ctx, null, $service_uuid, 1 );
			$captcha2 = $captcha_svc->create_challenge( $ctx, 'en' );
			$adapter->queue_find_person_result(
				FindPersonResult::failure( DidarOutcomeReason::REQUEST_FAILED )
			);

			$failed = $app_svc->submit_booking(
				[
					'slot_id'              => $slot_er_uuid,
					'doctor_id'            => $doctor_uuid,
					'service_id'           => $service_uuid,
					'hold_token'           => $hold2->hold_token(),
					'scheduling_revision'  => 1,
					'locale'               => 'en',
					'customer'             => [
						'firstName' => 'Ali',
						'lastName'  => 'Rezai',
						'mobile'    => '+989198765432',
						'age'       => 40,
						'gender'    => 'male',
					],
					'terms_accepted'       => true,
					'captcha_challenge_id' => $captcha2->challenge_id(),
					'captcha_answer'       => '9',
				],
				$ctx
			);
			$this->assertFalse( $failed->is_booked() );
			$this->assertSame(
				BookingApplicationResult::OUTCOME_DIDAR_UNAVAILABLE,
				$failed->outcome(),
				'Unexpected outcome: ' . (string) json_encode( $failed->to_public_array() ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic test failure output.
			);
			$this->assertSame( 5, $adapter->call_count() );
			$this->assertSame( SlotState::AVAILABLE, $slots->find_by_id( $slot_er_id )->state() );

			$this->assertZeroSensitivePersistenceAcrossAllTables( [ 'Ali', 'Rezai', '9198765432' ], [] );
			$this->assertSame( 1, $incident_logger->count_active_incidents() );
			$incident_blob = (string) json_encode( $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic option inspection outside WP.
			$this->assertStringNotContainsString( '9198765432', $incident_blob );
			$this->assertStringNotContainsString( 'Ali', $incident_blob );
			$this->assertStringContainsString( '"v1:', $incident_blob );

			$recent = $incident_logger->recent_incidents( 10 );
			$this->assertCount( 1, $recent );
			$this->assertStringStartsWith( 'v1:', (string) $recent[0]->encrypted_mobile() );
			$this->assertSame(
				$recent[0]->occurred_at_utc()->modify( '+' . DataRetentionPolicy::INCIDENT_RETENTION_DAYS . ' days' )->format( 'Y-m-d H:i:s' ),
				$recent[0]->expires_at_utc()->format( 'Y-m-d H:i:s' )
			);
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restore runtime timezone.
			date_default_timezone_set( $prev_php_tz );
		}
	}

	/**
	 * Scans every custom DB table and incident option snapshot to assert zero customer PII or raw CRM payload persistence.
	 *
	 * @param string[]             $forbidden Substrings prohibited from DB and options.
	 * @param array<string, mixed> $options   WP options map.
	 * @return void
	 */
	private function assertZeroSensitivePersistenceAcrossAllTables( array $forbidden, array $options ): void {
		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table = self::TEST_PREFIX . $suffix;
			$res   = $this->conn_b->query( "SELECT * FROM `{$table}`" );
			$rows  = $res ? $res->fetch_all( MYSQLI_ASSOC ) : [];
			$blob  = (string) json_encode( $rows ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Table row dump check outside WP.
			foreach ( $forbidden as $needle ) {
				$this->assertStringNotContainsString( $needle, $blob, "Forbidden value '{$needle}' found in table {$suffix}." );
			}
		}

		if ( [] !== $options ) {
			$opt_blob = (string) json_encode( $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Option dump check outside WP.
			foreach ( $forbidden as $needle ) {
				$this->assertStringNotContainsString( $needle, $opt_blob, "Forbidden value '{$needle}' found in WP options." );
			}
		}
	}

	/**
	 * Drops isolated test tables cleanly.
	 */
	private function drop_test_tables(): void {
		if ( ! $this->conn_a instanceof mysqli ) {
			return;
		}

		$this->conn_a->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table = self::TEST_PREFIX . $suffix;
			$this->conn_a->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$this->conn_a->query( 'SET FOREIGN_KEY_CHECKS = 1' );
	}
}
