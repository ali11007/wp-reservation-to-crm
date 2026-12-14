<?php
/**
 * Out-of-process worker for real two-connection InnoDB commit-lease barrier tests (TEST F4 / IMP-040).
 *
 * Reads a JSON task from STDIN, signals readiness on STDOUT at the pre-slot-lock barrier inside BookingCommitService,
 * waits for a GO line on STDIN, and emits a JSON result line.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Support;

use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCommitException;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use Throwable;

require_once dirname( __DIR__, 3 ) . '/vendor/autoload.php';

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI stdio IPC for two-connection integration barrier worker.
$payload_line = fgets( STDIN );
if ( false === $payload_line ) {
	fwrite( STDERR, "Missing worker JSON payload.\n" );
	exit( 1 );
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- CLI test worker outside WP core.
$task = json_decode( trim( $payload_line ), true );
if ( ! is_array( $task ) ) {
	fwrite( STDERR, "Invalid worker JSON payload.\n" );
	exit( 1 );
}

$mysqli = DatabaseTestConnectionFactory::open_connection();
$mysqli->query( 'SET SESSION innodb_lock_wait_timeout = 10' );

$conn   = new MysqliDatabaseConnection( $mysqli );
$config = new NonSecretConfig(
	static fn ( string $name, $default_value ) => $default_value,
	static fn (): string => (string) $task['wp_timezone'],
	(string) $task['table_prefix']
);

$tx                = new TransactionRunner( $conn );
$tz_authority      = new TimezoneAuthority( $config );
$maintenance_store = new SchedulingMaintenanceStore( static fn ( string $name, $default_value ) => $default_value );
$admin_guard       = new CapabilityGuard( static fn (): bool => false );

$didar_settings = new DidarSettingsService(
	new DidarSettingsRepository( $conn, $config ),
	new DidarSecretCipher( (string) $task['master_key'] ),
	$tx,
	$admin_guard
);
$readiness      = new IntegrationReadinessEvaluator(
	$didar_settings,
	new DidarFieldMapRepository( $conn, $config ),
	$admin_guard
);

$barrier_hook = static function (): void {
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	fgets( STDIN );
};

$service = new BookingCommitService(
	$conn,
	$tx,
	new HoldContextRepository( $conn, $config ),
	new DoctorSlotRepository( $conn, $config ),
	new SlotHoldRepository( $conn, $config ),
	new DoctorRepository( $conn, $config ),
	new ServiceDoctorAssignmentRepository( $conn, $config ),
	new SchedulingSettingsRepository( $conn, $config ),
	$readiness,
	$tz_authority,
	$maintenance_store,
	null,
	$barrier_hook
);

try {
	$context = new FormContext( hex2bin( (string) $task['context_hash_hex'] ) );
	$lease   = $service->start_commit_lease(
		(string) $task['slot_uuid'],
		(string) $task['doctor_uuid'],
		(string) $task['service_uuid'],
		$context,
		(string) $task['hold_token'],
		isset( $task['expected_scheduling_revision'] ) ? (int) $task['expected_scheduling_revision'] : null
	);

	$output = [
		'status'            => 'ok',
		'slot_id_hex'       => bin2hex( $lease->slot_id_binary() ),
		'doctor_id'         => $lease->doctor_id(),
		'service_id'        => $lease->service_id(),
		'local_date'        => $lease->local_date(),
		'local_start_time'  => $lease->local_start_time(),
		'site_timezone'     => $lease->site_timezone(),
		'starts_at_utc'     => InstantCodec::format_db_utc( $lease->starts_at_utc() ),
		'ends_at_utc'       => InstantCodec::format_db_utc( $lease->ends_at_utc() ),
		'commit_token'      => $lease->commit_token(),
		'commit_started_at' => InstantCodec::format_db_utc( $lease->commit_started_at() ),
		'commit_expires_at' => InstantCodec::format_db_utc( $lease->commit_expires_at() ),
	];
} catch ( BookingCommitException $exception ) {
	$output = [
		'status' => 'commit_error',
		'code'   => $exception->error_code(),
		'http'   => $exception->status_code(),
	];
} catch ( Throwable $exception ) {
	$output = [
		'status'  => 'unexpected_error',
		'class'   => get_class( $exception ),
		'message' => $exception->getMessage(),
	];
} finally {
	$mysqli->close();
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- CLI test worker outside WP core.
fwrite( STDOUT, json_encode( $output ) . "\n" );
fflush( STDOUT );
