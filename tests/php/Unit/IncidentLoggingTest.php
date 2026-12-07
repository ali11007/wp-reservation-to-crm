<?php
/**
 * Unit tests for structured redacted incident logging, redaction snapshots, and 30-day retention selection (IMP-005).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Logging\RedactionPolicy;
use MahanClinic\Booking\Logging\WpOptionIncidentStore;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-005 structured incident logging, redaction snapshots, 30-day retention selection, and non-autoloaded option storage.
 */
final class IncidentLoggingTest extends TestCase {

	/**
	 * Deterministic test master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-005-logging-suite';

	/**
	 * Deterministic canonical UUID for snapshot verification.
	 *
	 * @var string
	 */
	private const FIXED_UUID = '11111111-2222-4333-8444-555555555555';

	/**
	 * Snapshot test proving logs never contain API key, URL query, raw response/error, customer fields, Deal ID, payload, or hold tokens.
	 */
	public function test_redaction_snapshot_for_deal_failure_and_exception_logging(): void {
		$now   = new DateTimeImmutable( '2026-12-07T06:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$clock = static function () use ( &$now ): DateTimeImmutable {
			return $now;
		};

		$store     = new InMemoryIncidentStore();
		$retention = new DataRetentionPolicy( self::TEST_MASTER_KEY );
		$seq       = 0;
		$ids       = [
			'11111111-2222-4333-8444-555555555555',
			'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
		];

		$logger = new IncidentLogger(
			$store,
			$retention,
			$clock,
			static function () use ( &$seq, $ids ): string {
				$id = $ids[ $seq ];
				++$seq;

				return $id;
			}
		);

		$deal_entry = $logger->log_deal_failure(
			'didar_unavailable',
			'Deal save failed at https://app.didar.me/api/deal/save_v2?apikey=prod_secret_key_999&debug=1 for +989121234567 with Bearer token_xyz',
			'+989121234567',
			[
				'slot_id'      => '550e8400-e29b-41d4-a716-446655440000',
				'doctor_id'    => '660e8400-e29b-41d4-a716-446655440000',
				'url'          => 'https://app.didar.me/api/deal/save_v2?apikey=prod_secret_key_999',
				'api_key'      => 'prod_secret_key_999',
				'raw_response' => '{"Response":{"Id":"deal-555"}}',
				'raw_error'    => 'HTTP 500 internal Didar stack trace',
				'response'     => [ 'Id' => 'deal-555' ],
				'deal_id'      => 'deal-555',
				'person_id'    => 'person-777',
				'payload'      => [ 'Title' => 'رزرو نوبت — سارا' ],
				'first_name'   => 'Sara',
				'last_name'    => 'Ahmadi',
				'mobile'       => '+989121234567',
				'age'          => 30,
				'gender'       => 'female',
				'extras'       => [ 'note' => 'secret' ],
				'hold_token'   => 'raw-hold-token-123456',
				'commit_token' => 'raw-commit-token-654321',
				'http_status'  => 502,
			],
			'Asia/Tehran'
		);

		$deal_snapshot = $deal_entry->to_array();

		// Encrypted mobile must be present and decryptable back to normalized E.164, then omitted for exact snapshot comparison.
		$this->assertIsString( $deal_snapshot['encrypted_mobile'] );
		$this->assertSame(
			'+989121234567',
			$retention->decrypt_incident_mobile( $deal_snapshot['encrypted_mobile'], DataRetentionPolicy::INCIDENT_DEAL_FAILURE )
		);
		$deal_snapshot_without_iv = $deal_snapshot;
		unset( $deal_snapshot_without_iv['encrypted_mobile'] );

		$this->assertSame(
			[
				'incident_id'     => '11111111-2222-4333-8444-555555555555',
				'incident_type'   => DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
				'severity'        => IncidentEntry::SEVERITY_ERROR,
				'error_code'      => 'didar_unavailable',
				'message'         => 'Deal save failed at https://app.didar.me/api/deal/save_v2?[REDACTED_QUERY] for [REDACTED_MOBILE] with Bearer [REDACTED]',
				'occurred_at_utc' => '2026-12-07T06:00:00.000000Z',
				'expires_at_utc'  => '2027-01-06T06:00:00.000000Z',
				'site_timezone'   => 'Asia/Tehran',
				'context'         => [
					'slot_id'     => '550e8400-e29b-41d4-a716-446655440000',
					'doctor_id'   => '660e8400-e29b-41d4-a716-446655440000',
					'url'         => 'https://app.didar.me/api/deal/save_v2?' . RedactionPolicy::REDACTED_QUERY,
					'http_status' => 502,
				],
			],
			$deal_snapshot_without_iv
		);

		// Verify serialized JSON contains zero forbidden raw values.
		$json = $deal_entry->to_json();
		foreach ( [ 'prod_secret_key_999', 'deal-555', 'person-777', 'Sara', 'Ahmadi', '+989121234567', 'raw-hold-token', 'raw-commit-token', 'HTTP 500 internal Didar', 'token_xyz' ] as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $json );
		}

		// Exception logging snapshot discards raw exception message/trace/SQL.
		$ex_entry = $logger->log_exception(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			'didar_transport_error',
			new RuntimeException( 'cURL error 28 on https://app.didar.me/api/contact/save?apikey=leak777 body={"Message":"raw"}', 28 ),
			[
				'hold_token' => 'secret-hold-tok',
				'attempt'    => 1,
			],
			IncidentEntry::SEVERITY_CRITICAL,
			'+989129998877',
			'Asia/Tehran'
		);

		$ex_snapshot = $ex_entry->to_array();
		$this->assertIsString( $ex_snapshot['encrypted_mobile'] );
		$this->assertSame(
			'+989129998877',
			$retention->decrypt_incident_mobile( $ex_snapshot['encrypted_mobile'], DataRetentionPolicy::INCIDENT_PERSON_FAILURE )
		);
		unset( $ex_snapshot['encrypted_mobile'] );

		$this->assertSame(
			[
				'incident_id'     => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
				'incident_type'   => DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'severity'        => IncidentEntry::SEVERITY_CRITICAL,
				'error_code'      => 'didar_transport_error',
				'message'         => 'Operation failed with internal exception.',
				'occurred_at_utc' => '2026-12-07T06:00:00.000000Z',
				'expires_at_utc'  => '2027-01-06T06:00:00.000000Z',
				'site_timezone'   => 'Asia/Tehran',
				'context'         => [
					'attempt'         => 1,
					'exception_class' => RuntimeException::class,
					'code'            => 28,
				],
			],
			$ex_snapshot
		);
	}

	/**
	 * Verifies 30-day retention selection separates active vs expired incidents and purges in bounded batches.
	 */
	public function test_thirty_day_retention_selection_and_bounded_purge(): void {
		$now   = new DateTimeImmutable( '2026-12-01T00:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$clock = static function () use ( &$now ): DateTimeImmutable {
			return $now;
		};

		$store  = new InMemoryIncidentStore();
		$logger = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ), $clock );

		// Day 0 incident (expires 2026-12-31T00:00:00Z).
		$day0 = $logger->log_person_failure( 'didar_timeout', 'Timeout #1', '+989121111111' );

		// Day 0 second incident (expires 2026-12-31T00:00:00Z).
		$now       = new DateTimeImmutable( '2026-12-01T01:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$day0_late = $logger->log_deal_failure( 'didar_timeout', 'Timeout #2', '+989122222222' );

		// Day 15 incident (expires 2027-01-15T00:00:00Z).
		$now   = new DateTimeImmutable( '2026-12-16T00:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$day15 = $logger->log( 'timezone_mismatch', 'timezone_configuration_required', 'TZ changed' );

		// 1 microsecond before day-0 first incident reaches 30 days: all 3 remain active.
		$now = new DateTimeImmutable( '2026-12-30T23:59:59.999999Z', new DateTimeZone( 'UTC' ) );
		$this->assertSame( 3, $logger->count_active_incidents() );
		$this->assertCount( 0, $logger->expired_incidents() );
		$this->assertCount( 3, $logger->recent_incidents( 10 ) );

		// At exact 30-day mark for first incident: 1 expired, 2 active.
		$now     = new DateTimeImmutable( '2026-12-31T00:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$expired = $logger->expired_incidents( 100 );
		$recent  = $logger->recent_incidents( 100 );

		$this->assertCount( 1, $expired );
		$this->assertSame( $day0->incident_id(), $expired[0]->incident_id() );
		$this->assertCount( 2, $recent );
		$this->assertSame( $day15->incident_id(), $recent[0]->incident_id() );
		$this->assertSame( $day0_late->incident_id(), $recent[1]->incident_id() );

		// Advance past second day-0 incident expiry; test bounded batch=1 purge.
		$now = new DateTimeImmutable( '2026-12-31T02:00:00.000000Z', new DateTimeZone( 'UTC' ) );
		$this->assertCount( 2, $logger->expired_incidents( 100 ) );

		$this->assertSame( 1, $logger->purge_expired_incidents( 1 ) );
		$this->assertCount( 1, $logger->expired_incidents( 100 ) );
		$this->assertSame( 1, $logger->purge_expired_incidents( 1 ) );
		$this->assertCount( 0, $logger->expired_incidents( 100 ) );

		// Idempotent repeat purge returns 0 and preserves active day-15 incident.
		$this->assertSame( 0, $logger->purge_expired_incidents( 100 ) );
		$this->assertSame( 1, $logger->count_active_incidents() );
		$this->assertSame( $day15->incident_id(), $logger->recent_incidents( 10 )[0]->incident_id() );
	}

	/**
	 * Verifies WpOptionIncidentStore writes with autoload=false, bounds buffer size, and purges expired entries.
	 */
	public function test_wp_option_incident_store_persists_non_autoloaded_and_purges_expired(): void {
		$options        = [];
		$autoload_flags = [];

		$store = new WpOptionIncidentStore(
			WpOptionIncidentStore::OPTION_NAME,
			2,
			static function ( string $name, $default_value ) use ( &$options ) {
				return $options[ $name ] ?? $default_value;
			},
			static function ( string $name, $value, bool $autoload ) use ( &$options, &$autoload_flags ): bool {
				$options[ $name ]        = $value;
				$autoload_flags[ $name ] = $autoload;

				return true;
			}
		);

		$now   = new DateTimeImmutable( '2026-12-01T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$clock = static function () use ( &$now ): DateTimeImmutable {
			return $now;
		};

		$logger = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ), $clock );

		$first = $logger->log_person_failure( 'err_1', 'First', '+989121111111' );
		$this->assertFalse( $autoload_flags[ WpOptionIncidentStore::OPTION_NAME ] );

		$now    = new DateTimeImmutable( '2026-12-10T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$second = $logger->log_deal_failure( 'err_2', 'Second', '+989122222222' );

		$now   = new DateTimeImmutable( '2026-12-20T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$third = $logger->log( 'system_notice', 'ok', 'Third' );

		// Max capacity of 2 evicts the oldest entry ($first), keeping $second and $third.
		$recent = $logger->recent_incidents( 10 );
		$this->assertCount( 2, $recent );
		$this->assertSame( $third->incident_id(), $recent[0]->incident_id() );
		$this->assertSame( $second->incident_id(), $recent[1]->incident_id() );
		$this->assertNotSame( $first->incident_id(), $recent[1]->incident_id() );

		// Advance past $second's 30-day expiry (2027-01-09) and purge.
		$now = new DateTimeImmutable( '2027-01-10T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$this->assertSame( 1, $logger->purge_expired_incidents( 100 ) );
		$this->assertSame( 1, $logger->count_active_incidents() );
		$this->assertSame( $third->incident_id(), $logger->recent_incidents( 10 )[0]->incident_id() );
	}

	/**
	 * Verifies IncidentEntry refuses plaintext mobiles and non-Person/Deal mobile retention.
	 */
	public function test_incident_entry_rejects_plaintext_mobile_and_disallowed_mobile_category(): void {
		$occurred = new DateTimeImmutable( '2026-12-07T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$expires  = DataRetentionPolicy::compute_incident_expiry_utc( $occurred );

		try {
			new IncidentEntry(
				self::FIXED_UUID,
				'maintenance_failure',
				IncidentEntry::SEVERITY_ERROR,
				'job_failed',
				'Maintenance failed',
				$occurred,
				$expires,
				null,
				'v1:abcdef'
			);
			$this->fail( 'Expected InvalidArgumentException when attaching encrypted_mobile to maintenance_failure.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		new IncidentEntry(
			self::FIXED_UUID,
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			IncidentEntry::SEVERITY_ERROR,
			'didar_unavailable',
			'Deal failed',
			$occurred,
			$expires,
			null,
			'+989121234567'
		);
	}
}
