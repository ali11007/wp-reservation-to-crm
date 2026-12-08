<?php
/**
 * Restricted administrator needs-review incident finalization and diagnostics domain service (BR-028 / STATE / HOLD / IMP-026).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockRetryExhaustedException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionException;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Throwable;

/**
 * Enforces manage_options authorization, allows solely `needs_review_locked -> booked|unavailable`,
 * prohibits releasing/enabling/deleting early, and emits redacted audit logs with zero CRM/customer payload.
 */
final class NeedsReviewIncidentService {

	/**
	 * Incident categories included in needs-review diagnostic audit feeds.
	 *
	 * @var string[]
	 */
	private const DIAGNOSTIC_INCIDENT_TYPES = [
		'commit_lease_recovery',
		'needs_review_finalization',
	];

	/**
	 * Queryable connection for non-locking diagnostic reads and DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Doctor slot repository.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Doctor repository for canonical revision locking and increments.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Global scheduling settings repository for non-blocking timezone diagnostic context.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Capability guard enforcing manage_options.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Authoritative WordPress IANA timezone mirror guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional redacted incident logger for finalization audit events and recovery history.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * Optional acting WordPress admin user ID provider.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Optional deterministic UTC now provider for unit testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection               Active queryable connection.
	 * @param TransactionRunner                    $transactions             Explicit UTC transaction runner.
	 * @param DoctorSlotRepository                 $slots                    Doctor slot repository.
	 * @param DoctorRepository                     $doctors                  Doctor repository.
	 * @param SchedulingSettingsRepository         $settings                 Scheduling settings repository.
	 * @param CapabilityGuard                      $capability_guard         Admin capability guard.
	 * @param TimezoneAuthority                    $timezone_authority       WordPress timezone authority.
	 * @param IncidentLogger|null                  $incident_logger          Optional redacted incident logger.
	 * @param callable|null                        $current_user_id_provider Optional current WP user ID provider.
	 * @param callable|null                        $utc_now_provider         Optional UTC DateTimeImmutable provider.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		TransactionRunner $transactions,
		DoctorSlotRepository $slots,
		DoctorRepository $doctors,
		SchedulingSettingsRepository $settings,
		CapabilityGuard $capability_guard,
		TimezoneAuthority $timezone_authority,
		?IncidentLogger $incident_logger = null,
		?callable $current_user_id_provider = null,
		?callable $utc_now_provider = null
	) {
		$this->connection               = $connection;
		$this->transactions             = $transactions;
		$this->slots                    = $slots;
		$this->doctors                  = $doctors;
		$this->settings                 = $settings;
		$this->capability_guard         = $capability_guard;
		$this->timezone_authority       = $timezone_authority;
		$this->incident_logger          = $incident_logger;
		$this->current_user_id_provider = $current_user_id_provider;
		$this->utc_now_provider         = $utc_now_provider;
	}

	/**
	 * Lists needs_review_locked slots for authorized administrators without customer, CRM, or hold-secret data.
	 *
	 * @param string|null $doctor_uuid  Optional canonical doctor UUID filter.
	 * @param bool        $include_past Whether to include past uncleaned needs_review_locked rows.
	 * @return NeedsReviewSlotItem[]
	 * @throws NeedsReviewFinalizationException When unauthorized, UUID is invalid, or DB read fails.
	 */
	public function list_needs_review_slots( ?string $doctor_uuid = null, bool $include_past = true ): array {
		$this->assert_admin_authorized();
		$doctor_binary = null !== $doctor_uuid ? $this->parse_uuid_or_throw( $doctor_uuid, 'doctor_id' ) : null;

		try {
			$utc_now = $this->capture_utc_now();
			$records = $this->slots->find_needs_review_locked_slots(
				$doctor_binary,
				$include_past,
				is_callable( $this->utc_now_provider ) ? $utc_now : null
			);
		} catch ( NeedsReviewFinalizationException $exception ) {
			throw $exception;
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as internal cause.
			throw NeedsReviewFinalizationException::internal_error( $exception );
		}

		$items = [];
		foreach ( $records as $record ) {
			$items[] = NeedsReviewSlotItem::from_slot_record( $record, $utc_now );
		}

		return $items;
	}

	/**
	 * Returns safe diagnostics for unresolved needs_review_locked slots and redacted recovery/finalization audit events.
	 *
	 * Never exposes customer data, encrypted mobiles, CRM Deal IDs/payloads, or hold tokens.
	 *
	 * @param string|null $doctor_uuid           Optional canonical doctor UUID filter.
	 * @param int         $recent_incident_limit Maximum redacted audit events to include (1-100).
	 * @return NeedsReviewDiagnostics
	 * @throws NeedsReviewFinalizationException When unauthorized, inputs are invalid, or DB read fails.
	 */
	public function get_diagnostics( ?string $doctor_uuid = null, int $recent_incident_limit = 20 ): NeedsReviewDiagnostics {
		$this->assert_admin_authorized();

		if ( $recent_incident_limit < 1 || $recent_incident_limit > 100 ) {
			throw NeedsReviewFinalizationException::invalid_input( 'Diagnostic audit limit must be between 1 and 100.' );
		}

		$doctor_binary = null !== $doctor_uuid ? $this->parse_uuid_or_throw( $doctor_uuid, 'doctor_id' ) : null;

		try {
			$utc_now = $this->capture_utc_now();
			$records = $this->slots->find_needs_review_locked_slots( $doctor_binary, true );
			$tz_diag = $this->read_timezone_diagnostic();
		} catch ( NeedsReviewFinalizationException $exception ) {
			throw $exception;
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as internal cause.
			throw NeedsReviewFinalizationException::internal_error( $exception );
		}

		$items        = [];
		$future_count = 0;
		$past_count   = 0;

		foreach ( $records as $record ) {
			$item    = NeedsReviewSlotItem::from_slot_record( $record, $utc_now );
			$items[] = $item;

			if ( $item->is_past() ) {
				++$past_count;
			} else {
				++$future_count;
			}
		}

		$audit_events = $this->collect_redacted_audit_events( $doctor_uuid, $recent_incident_limit );

		return new NeedsReviewDiagnostics(
			count( $items ),
			$future_count,
			$past_count,
			$items,
			$audit_events,
			$tz_diag['site_timezone'],
			$tz_diag['code'],
			$utc_now
		);
	}

	/**
	 * Finalizes a `needs_review_locked` slot solely to `booked` or `unavailable` after out-of-band CRM verification.
	 *
	 * Prohibits reopening to `available`, releasing, enabling, or deleting early before ends_at_utc.
	 * Emits a redacted audit entry with zero CRM/customer payload after transaction commit.
	 *
	 * @param string      $slot_uuid            Canonical slot UUID string.
	 * @param string      $target_state         Solely 'booked' or 'unavailable'.
	 * @param string|null $expected_doctor_uuid Optional doctor UUID guard.
	 * @return NeedsReviewFinalizationResult
	 * @throws NeedsReviewFinalizationException When unauthorized, target state is invalid, slot missing, or slot not locked.
	 */
	public function finalize_slot(
		string $slot_uuid,
		string $target_state,
		?string $expected_doctor_uuid = null
	): NeedsReviewFinalizationResult {
		$this->assert_admin_authorized();

		$slot_id_binary         = $this->parse_uuid_or_throw( $slot_uuid, 'slot_id' );
		$expected_doctor_binary = null !== $expected_doctor_uuid
			? $this->parse_uuid_or_throw( $expected_doctor_uuid, 'doctor_id' )
			: null;

		$normalized_target = trim( $target_state );
		if ( ! SlotState::can_transition( SlotState::NEEDS_REVIEW_LOCKED, $normalized_target, SlotState::ACTOR_INCIDENT_FINALIZATION ) ) {
			throw NeedsReviewFinalizationException::invalid_target_state();
		}

		$actor_user_id = $this->resolve_actor_user_id();
		$tz_diag       = $this->read_timezone_diagnostic();

		try {
			$result = $this->transactions->run(
				function ( DatabaseConnectionInterface $conn ) use (
					$slot_id_binary,
					$normalized_target,
					$expected_doctor_binary,
					$actor_user_id
				): NeedsReviewFinalizationResult {
					unset( $conn );

					return $this->execute_finalize_in_transaction(
						$slot_id_binary,
						$normalized_target,
						$expected_doctor_binary,
						$actor_user_id
					);
				}
			);
		} catch ( NeedsReviewFinalizationException $exception ) {
			throw $exception;
		} catch ( DeadlockRetryExhaustedException | TransactionException | DatabaseQueryException | SlotStateException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as internal cause.
			throw NeedsReviewFinalizationException::internal_error( $exception );
		}

		$this->record_finalization_audit_log( $result, $actor_user_id, $tz_diag['site_timezone'] );

		return $result;
	}

	/**
	 * Executes canonical revision -> slot locking and one-way needs_review_locked finalization inside an active transaction.
	 *
	 * @param string      $slot_id_binary         16-byte binary slot UUID.
	 * @param string      $target_state           Validated 'booked' or 'unavailable'.
	 * @param string|null $expected_doctor_binary Optional expected 16-byte binary doctor UUID.
	 * @param int|null    $actor_user_id          Acting WordPress admin user ID.
	 * @return NeedsReviewFinalizationResult
	 * @throws NeedsReviewFinalizationException When slot is missing, doctor mismatches, or state is not needs_review_locked.
	 */
	private function execute_finalize_in_transaction(
		string $slot_id_binary,
		string $target_state,
		?string $expected_doctor_binary,
		?int $actor_user_id
	): NeedsReviewFinalizationResult {
		$hint_slot = $this->slots->find_by_id( $slot_id_binary );
		if ( null === $hint_slot ) {
			throw NeedsReviewFinalizationException::not_found();
		}

		// Canonical lock order: mc_calendar_revisions -> mc_doctor_slots.
		$locked_revision = $this->doctors->lock_calendar_revision( $hint_slot->doctor_id_binary() );
		$locked_slot     = $this->slots->lock_slot_by_id( $slot_id_binary );

		if ( null === $locked_slot ) {
			throw NeedsReviewFinalizationException::not_found();
		}

		if ( null !== $expected_doctor_binary && $locked_slot->doctor_id_binary() !== $expected_doctor_binary ) {
			throw NeedsReviewFinalizationException::not_found();
		}

		if ( SlotState::NEEDS_REVIEW_LOCKED !== $locked_slot->state() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed domain state enum passed into safe internal exception.
			throw NeedsReviewFinalizationException::slot_not_needs_review( $locked_slot->state() );
		}

		$finalized = $this->slots->finalize_needs_review( $locked_slot, $target_state );
		if ( ! $finalized ) {
			throw NeedsReviewFinalizationException::internal_error();
		}

		$new_revision = null;
		if ( null !== $locked_revision ) {
			$this->doctors->increment_calendar_revision( $locked_slot->doctor_id_binary(), $actor_user_id );
			$new_revision = $locked_revision['revision'] + 1;
		}

		$reloaded_slot = $this->slots->find_by_id( $slot_id_binary );
		$enabled       = null !== $reloaded_slot
			? $reloaded_slot->enabled()
			: ( SlotState::UNAVAILABLE === $target_state ? false : $locked_slot->enabled() );
		$finalized_at  = null !== $reloaded_slot
			? $reloaded_slot->updated_at()
			: $this->capture_utc_now();

		return new NeedsReviewFinalizationResult(
			$locked_slot->slot_id(),
			$locked_slot->doctor_id(),
			SlotState::NEEDS_REVIEW_LOCKED,
			$target_state,
			$enabled,
			$new_revision,
			$locked_slot->starts_at_utc(),
			$locked_slot->ends_at_utc(),
			$finalized_at
		);
	}

	/**
	 * Records a redacted audit incident entry after successful finalization with zero CRM/customer payload.
	 *
	 * @param NeedsReviewFinalizationResult $result        Committed finalization result.
	 * @param int|null                      $actor_user_id Acting WP admin user ID.
	 * @param string|null                   $site_timezone Validated site IANA timezone if healthy.
	 * @return void
	 */
	private function record_finalization_audit_log(
		NeedsReviewFinalizationResult $result,
		?int $actor_user_id,
		?string $site_timezone
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log(
				'needs_review_finalization',
				'incident_finalized_' . $result->final_state(),
				'Administrator finalized needs_review_locked slot to ' . $result->final_state() . '.',
				[
					'slot_id'         => $result->slot_id(),
					'doctor_id'       => $result->doctor_id(),
					'previous_state'  => $result->previous_state(),
					'final_state'     => $result->final_state(),
					'doctor_revision' => $result->doctor_revision(),
					'starts_at_utc'   => InstantCodec::format_api_utc( $result->starts_at_utc() ),
					'ends_at_utc'     => InstantCodec::format_api_utc( $result->ends_at_utc() ),
					'actor_user_id'   => $actor_user_id,
				],
				IncidentEntry::SEVERITY_INFO,
				null,
				$site_timezone
			);
		} catch ( Throwable $exception ) {
			unset( $exception );
		}
	}

	/**
	 * Filters recent incident entries to redacted recovery/finalization events and strips any encrypted_mobile key.
	 *
	 * @param string|null $doctor_uuid Optional canonical doctor UUID filter.
	 * @param int         $limit       Maximum events to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function collect_redacted_audit_events( ?string $doctor_uuid, int $limit ): array {
		if ( null === $this->incident_logger ) {
			return [];
		}

		$normalized_doctor = null !== $doctor_uuid ? Uuid::normalize( trim( $doctor_uuid ) ) : null;
		$entries           = $this->incident_logger->recent_incidents( max( 50, $limit * 3 ) );
		$events            = [];

		foreach ( $entries as $entry ) {
			if ( ! in_array( $entry->incident_type(), self::DIAGNOSTIC_INCIDENT_TYPES, true ) ) {
				continue;
			}

			$context = $entry->context();
			if ( null !== $normalized_doctor && ( $context['doctor_id'] ?? null ) !== $normalized_doctor ) {
				continue;
			}

			$serialized = $entry->to_array();
			unset( $serialized['encrypted_mobile'] );
			$events[] = $serialized;

			if ( count( $events ) >= $limit ) {
				break;
			}
		}

		return $events;
	}

	/**
	 * Reads non-sensitive timezone diagnostic metadata without blocking incident inspection/finalization.
	 *
	 * @return array{site_timezone:?string,code:string}
	 */
	private function read_timezone_diagnostic(): array {
		try {
			$settings = $this->settings->get();
		} catch ( Throwable $exception ) {
			unset( $exception );

			return [
				'site_timezone' => null,
				'code'          => 'scheduling_uninitialized',
			];
		}

		if ( null === $settings ) {
			return [
				'site_timezone' => null,
				'code'          => 'scheduling_uninitialized',
			];
		}

		$gate = $this->timezone_authority->evaluate_gate( $settings->site_timezone() );

		return [
			'site_timezone' => $gate->is_healthy() ? $gate->wp_timezone() : null,
			'code'          => $gate->status_code(),
		];
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws NeedsReviewFinalizationException When caller lacks manage_options.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw NeedsReviewFinalizationException::forbidden();
		}
	}

	/**
	 * Parses a canonical UUID string into 16-byte binary form.
	 *
	 * @param string $uuid  Raw UUID input.
	 * @param string $field Field name for error context.
	 * @return string 16-byte binary UUID.
	 * @throws NeedsReviewFinalizationException When UUID is malformed.
	 */
	private function parse_uuid_or_throw( string $uuid, string $field ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field identifier.
			throw NeedsReviewFinalizationException::invalid_input( sprintf( 'Invalid "%s" UUID format.', $field ) );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Resolves acting WordPress admin user ID if available.
	 *
	 * @return int|null
	 */
	private function resolve_actor_user_id(): ?int {
		if ( is_callable( $this->current_user_id_provider ) ) {
			$user_id = (int) call_user_func( $this->current_user_id_provider );

			return $user_id > 0 ? $user_id : null;
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();

			return $user_id > 0 ? $user_id : null;
		}

		return null;
	}

	/**
	 * Captures authoritative database UTC instant.
	 *
	 * @return DateTimeImmutable
	 * @throws NeedsReviewFinalizationException When database UTC clock cannot be read.
	 */
	private function capture_utc_now(): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw NeedsReviewFinalizationException::internal_error();
			}

			return $provided;
		}

		$raw = $this->connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw NeedsReviewFinalizationException::internal_error();
		}

		try {
			return InstantCodec::parse_db_utc( trim( $raw ) );
		} catch ( TimeException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Throwable linked only as internal cause.
			throw NeedsReviewFinalizationException::internal_error( $exception );
		}
	}
}
