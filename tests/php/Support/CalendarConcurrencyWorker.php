<?php
/**
 * Out-of-process worker for real two-connection InnoDB calendar/draft barrier tests (TEST C1-C4, D3 / IMP-040).
 *
 * Reads a JSON task from STDIN, signals readiness on STDOUT at the pre-lock barrier,
 * waits for a GO line on STDIN, and emits a JSON result line.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Support;

use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftException;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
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

$tx           = new TransactionRunner( $conn );
$tz_authority = new TimezoneAuthority( $config );
$actor_id     = (int) ( $task['actor_id'] ?? 1 );
$cap_guard    = new CapabilityGuard(
	static fn ( string $cap ): bool => CapabilityGuard::ADMIN_CAPABILITY === $cap,
	static fn (): bool => true
);
$doctors      = new DoctorRepository( $conn, $config );
$settings     = new SchedulingSettingsRepository( $conn, $config );
$slots        = new DoctorSlotRepository( $conn, $config );
$holds        = new SlotHoldRepository( $conn, $config );
$drafts       = new CalendarDraftRepository( $conn, $config );
$invalidator  = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

$barrier_hook = static function (): void {
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	fgets( STDIN );
};

$calendar_service = new DoctorCalendarService(
	$conn,
	$doctors,
	$settings,
	$slots,
	$holds,
	$invalidator,
	$tx,
	$cap_guard,
	$tz_authority,
	static fn (): int => $actor_id,
	null,
	$drafts,
	$barrier_hook
);

$draft_service = new CalendarDraftService(
	$conn,
	$drafts,
	$calendar_service,
	$settings,
	$tx,
	$cap_guard,
	$tz_authority,
	static fn (): int => $actor_id
);

try {
	$operation = (string) ( $task['operation'] ?? 'save_calendar' );
	if ( 'update_draft' === $operation ) {
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		fgets( STDIN );

		$updated = $draft_service->update_draft(
			(string) $task['draft_uuid'],
			(string) $task['tab_nonce'],
			is_array( $task['selection'] ?? null ) ? $task['selection'] : [],
			$task['if_match'],
			isset( $task['base_revision'] ) ? (int) $task['base_revision'] : null,
			isset( $task['base_scheduling_revision'] ) ? (int) $task['base_scheduling_revision'] : null
		);

		$output = [
			'status'         => 'ok',
			'draft_revision' => $updated->draft_revision(),
			'selection'      => $updated->selection(),
		];
	} else {
		$result = $calendar_service->save_calendar(
			(string) $task['doctor_uuid'],
			is_array( $task['selections'] ?? null ) ? $task['selections'] : [],
			(int) $task['base_revision'],
			(int) $task['base_scheduling_revision'],
			isset( $task['draft_uuid'] ) ? (string) $task['draft_uuid'] : null,
			isset( $task['tab_nonce'] ) ? (string) $task['tab_nonce'] : null
		);

		$output = [
			'status'                      => 'ok',
			'changed'                     => $result->changed(),
			'previous_revision'           => $result->previous_revision(),
			'current_revision'            => $result->current_revision(),
			'current_scheduling_revision' => $result->scheduling_revision(),
			'draft_deleted'               => $result->draft_deleted(),
		];
	}
} catch ( DoctorCalendarException $exception ) {
	$output = [
		'status'                      => 'calendar_error',
		'code'                        => $exception->error_code(),
		'http'                        => $exception->status_code(),
		'current_revision'            => $exception->current_revision(),
		'current_scheduling_revision' => $exception->current_scheduling_revision(),
	];
} catch ( CalendarDraftException $exception ) {
	$output = [
		'status'                 => 'draft_error',
		'code'                   => $exception->error_code(),
		'http'                   => $exception->status_code(),
		'current_draft_revision' => $exception->current_draft_revision(),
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
