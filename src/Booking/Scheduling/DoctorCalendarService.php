<?php
/**
 * Complete-grid per-doctor calendar load and atomic CAS save service (CAL / STATE / BR-033 / IMP-016).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;

/**
 * Loads and atomically saves a doctor's normalized 30-day grid with revision CAS, hold invalidation, and terminal protection.
 */
final class DoctorCalendarService {

	/**
	 * Queryable connection for non-locking reads and DB UTC clock capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Doctor repository managing mc_doctors and mc_calendar_revisions.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Global scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Doctor slot repository.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Slot hold repository for privacy-safe hold presence reads.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Shared administrative slot invalidator (IMP-019).
	 *
	 * @var AdministrativeSlotInvalidator
	 */
	private AdministrativeSlotInvalidator $invalidator;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * WordPress IANA timezone mirror authority.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional acting WordPress admin user ID provider.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Optional authoritative UTC now provider for deterministic unit/TZ testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Calendar draft repository for atomic owner+tab draft deletion on save.
	 *
	 * @var CalendarDraftRepository
	 */
	private CalendarDraftRepository $drafts;

	/**
	 * Optional concurrency-barrier hook invoked inside a save transaction before locking settings/revisions.
	 *
	 * @var callable|null
	 */
	private $before_lock_hook;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection               Active connection.
	 * @param DoctorRepository                     $doctors                  Doctor repository.
	 * @param SchedulingSettingsRepository         $settings                 Scheduling settings repository.
	 * @param DoctorSlotRepository                 $slots                    Doctor slot repository.
	 * @param SlotHoldRepository                   $holds                    Slot hold repository.
	 * @param AdministrativeSlotInvalidator        $invalidator              Shared invalidator primitive.
	 * @param TransactionRunner                    $transactions             Transaction runner.
	 * @param CapabilityGuard                      $capability_guard         Capability guard.
	 * @param TimezoneAuthority                    $timezone_authority       WordPress timezone guard.
	 * @param callable|null                        $current_user_id_provider Optional current WP user ID provider.
	 * @param callable|null                        $utc_now_provider         Optional UTC now DateTimeImmutable provider.
	 * @param CalendarDraftRepository|null         $drafts                   Optional draft repository.
	 * @param callable|null                        $before_lock_hook         Optional pre-lock barrier hook for integration tests.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		DoctorRepository $doctors,
		SchedulingSettingsRepository $settings,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		AdministrativeSlotInvalidator $invalidator,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		TimezoneAuthority $timezone_authority,
		?callable $current_user_id_provider = null,
		?callable $utc_now_provider = null,
		?CalendarDraftRepository $drafts = null,
		?callable $before_lock_hook = null
	) {
		$this->connection               = $connection;
		$this->doctors                  = $doctors;
		$this->settings                 = $settings;
		$this->slots                    = $slots;
		$this->holds                    = $holds;
		$this->invalidator              = $invalidator;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->timezone_authority       = $timezone_authority;
		$this->current_user_id_provider = $current_user_id_provider;
		$this->utc_now_provider         = $utc_now_provider;
		$this->drafts                   = $drafts ?? new CalendarDraftRepository( $connection );
		$this->before_lock_hook         = $before_lock_hook;
	}

	/**
	 * Loads a doctor's normalized 30-day saved calendar grid and revision tokens for authorized administrators.
	 *
	 * Never returns drafts or hold-owner/customer details.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return DoctorCalendarGridView
	 * @throws DoctorCalendarException When unauthorized, UUID is invalid, doctor/revisions missing, or settings uninitialized.
	 */
	public function load_calendar( string $doctor_uuid ): DoctorCalendarGridView {
		$this->assert_admin_authorized();
		$doctor_binary = $this->parse_doctor_uuid( $doctor_uuid );

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw DoctorCalendarException::scheduling_uninitialized();
		}

		$wp_tz  = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
		$doctor = $this->doctors->find_by_id( $doctor_binary );
		$rev    = $this->doctors->find_calendar_revision( $doctor_binary );
		if ( null === $doctor || null === $rev ) {
			throw DoctorCalendarException::not_found();
		}

		$utc_now   = $this->capture_utc_now( $this->connection );
		$generated = SlotGridGenerator::generate_horizon_grid( $settings->grid(), $utc_now, $wp_tz );
		$horizon   = $generated->horizon();
		$persisted = $this->slots->find_doctor_slots_in_horizon( $doctor_binary, $horizon->start_date(), $horizon->end_date() );

		return $this->build_grid_view(
			$doctor->doctor_id(),
			$rev['revision'],
			$settings->revision(),
			$generated,
			$persisted
		);
	}

	/**
	 * Loads a doctor's normalized 30-day saved calendar grid and canonical on-grid draft selection inside a caller transaction or read.
	 *
	 * @param string $doctor_uuid     Canonical doctor UUID string.
	 * @param bool   $lock_for_update Whether to lock settings, doctor, and calendar revision FOR UPDATE.
	 * @return array{
	 *     grid:DoctorCalendarGridView,
	 *     initial_selection:array<int, array{local_date:string,local_time:string,enabled:bool}>
	 * }
	 * @throws DoctorCalendarException When unauthorized, UUID is invalid, doctor/revisions missing, or settings uninitialized.
	 */
	public function load_calendar_snapshot( string $doctor_uuid, bool $lock_for_update = false ): array {
		$this->assert_admin_authorized();
		$doctor_binary = $this->parse_doctor_uuid( $doctor_uuid );

		$settings = $lock_for_update ? $this->settings->lock_for_update() : $this->settings->get();
		if ( null === $settings ) {
			throw DoctorCalendarException::scheduling_uninitialized();
		}

		$wp_tz  = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
		$doctor = $lock_for_update ? $this->doctors->lock_by_id( $doctor_binary ) : $this->doctors->find_by_id( $doctor_binary );
		$rev    = $lock_for_update ? $this->doctors->lock_calendar_revision( $doctor_binary ) : $this->doctors->find_calendar_revision( $doctor_binary );
		if ( null === $doctor || null === $rev ) {
			throw DoctorCalendarException::not_found();
		}

		$utc_now   = $this->capture_utc_now( $this->connection );
		$generated = SlotGridGenerator::generate_horizon_grid( $settings->grid(), $utc_now, $wp_tz );
		$horizon   = $generated->horizon();
		$persisted = $this->slots->find_doctor_slots_in_horizon( $doctor_binary, $horizon->start_date(), $horizon->end_date() );

		$grid_view         = $this->build_grid_view(
			$doctor->doctor_id(),
			$rev['revision'],
			$settings->revision(),
			$generated,
			$persisted
		);
		$initial_selection = $this->extract_initial_selection( $generated, $persisted );

		return [
			'grid'              => $grid_view,
			'initial_selection' => $initial_selection,
		];
	}

	/**
	 * Atomically saves a doctor's complete desired grid selection with global and doctor revision CAS.
	 *
	 * Lock order inside transaction: mc_scheduling_settings -> mc_calendar_revisions (doctor) ->
	 * mc_doctor_slots (ascending slot_id) -> mc_slot_holds (ascending slot_id) -> mc_calendar_drafts. Never locks mc_hold_contexts.
	 *
	 * @param string                           $doctor_uuid              Canonical doctor UUID string.
	 * @param array<int, array<string, mixed>> $desired_selections       Complete desired grid entries ({local_date, local_time, [enabled]}).
	 * @param int                              $base_revision            Loaded doctor calendar revision.
	 * @param int                              $base_scheduling_revision Loaded global scheduling revision.
	 * @param string|null                      $draft_uuid               Optional private draft UUID to delete only on success.
	 * @param string|null                      $tab_nonce                Optional raw tab secret paired with owner when deleting draft.
	 * @return DoctorCalendarSaveResult
	 * @throws DoctorCalendarException When unauthorized, invalid, missing, or 409 CAS conflicts.
	 */
	public function save_calendar(
		string $doctor_uuid,
		array $desired_selections,
		int $base_revision,
		int $base_scheduling_revision,
		?string $draft_uuid = null,
		?string $tab_nonce = null
	): DoctorCalendarSaveResult {
		$this->assert_admin_authorized();
		$doctor_binary  = $this->parse_doctor_uuid( $doctor_uuid );
		$parsed_entries = $this->parse_desired_selections_shape( $desired_selections );
		$actor_id       = $this->resolve_actor_user_id();

		$draft_binary   = null;
		$tab_nonce_hash = null;

		if ( null !== $draft_uuid && ( null === $tab_nonce || '' === $tab_nonce ) ) {
			throw DoctorCalendarException::invalid_input( 'Tab secret is required when saving with a calendar draft.' );
		}

		if ( null !== $draft_uuid ) {
			$draft_binary = $this->parse_uuid_or_throw( $draft_uuid, 'Invalid draft UUID.' );
		}

		if ( null !== $tab_nonce ) {
			if ( null === $actor_id ) {
				throw DoctorCalendarException::forbidden();
			}

			$tab_nonce_hash = $this->validate_and_hash_tab_nonce( $tab_nonce );
		}

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use (
				$doctor_binary,
				$parsed_entries,
				$base_revision,
				$base_scheduling_revision,
				$actor_id,
				$draft_binary,
				$tab_nonce_hash
			): DoctorCalendarSaveResult {
				return $this->execute_save_in_transaction(
					$conn,
					$doctor_binary,
					$parsed_entries,
					$base_revision,
					$base_scheduling_revision,
					$actor_id,
					$draft_binary,
					$tab_nonce_hash,
					false
				);
			}
		);
	}

	/**
	 * Atomically saves a doctor's calendar from a private owner+tab draft, deleting only that draft on success and preserving it on 409 conflict.
	 *
	 * @param string $draft_uuid    Canonical draft UUID string.
	 * @param string $raw_tab_nonce Raw per-tab secret.
	 * @return DoctorCalendarSaveResult
	 * @throws CalendarDraftException When draft is missing, expired, or belongs to another owner/tab.
	 * @throws DoctorCalendarException When unauthorized, invalid, or 409 calendar_conflict occurs.
	 */
	public function save_calendar_from_draft( string $draft_uuid, string $raw_tab_nonce ): DoctorCalendarSaveResult {
		$this->assert_admin_authorized();
		$actor_id = $this->resolve_actor_user_id();
		if ( null === $actor_id || ! $this->capability_guard->can_manage( $actor_id ) ) {
			throw DoctorCalendarException::forbidden();
		}

		$draft_binary   = $this->parse_uuid_or_throw( $draft_uuid, 'Invalid draft UUID.' );
		$tab_nonce_hash = $this->validate_and_hash_tab_nonce( $raw_tab_nonce );

		$pre_draft = $this->drafts->find_unexpired_by_id_for_owner_tab( $draft_binary, $actor_id, $tab_nonce_hash );
		if ( null === $pre_draft ) {
			throw CalendarDraftException::not_found();
		}

		$doctor_binary = $pre_draft->doctor_id_binary();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use (
				$doctor_binary,
				$actor_id,
				$draft_binary,
				$tab_nonce_hash
			): DoctorCalendarSaveResult {
				return $this->execute_save_in_transaction(
					$conn,
					$doctor_binary,
					[],
					0,
					0,
					$actor_id,
					$draft_binary,
					$tab_nonce_hash,
					true
				);
			}
		);
	}

	/**
	 * Executes complete-grid CAS validation, slot mutations, hold invalidation, and optional draft deletion inside an active transaction.
	 *
	 * @param DatabaseConnectionInterface                                            $conn                     Active transaction connection.
	 * @param string                                                                 $doctor_binary            16-byte binary doctor UUID.
	 * @param array<string, array{local_date:string,local_time:string,enabled:bool}> $parsed_entries  Normalized entries (when not loading locked draft).
	 * @param int                                                                    $base_revision            Base doctor revision.
	 * @param int                                                                    $base_scheduling_revision Base scheduling revision.
	 * @param int|null                                                               $actor_id                 Acting admin user ID.
	 * @param string|null                                                            $draft_binary             Optional 16-byte binary draft UUID.
	 * @param string|null                                                            $tab_nonce_hash           Optional 32-byte binary tab secret digest.
	 * @param bool                                                                   $require_existing_draft   Whether to lock and read selections/bases from draft.
	 * @return DoctorCalendarSaveResult
	 * @throws CalendarDraftException  When required draft disappeared or expired concurrently.
	 * @throws DoctorCalendarException When settings/doctor missing or 409 CAS conflict occurs.
	 */
	private function execute_save_in_transaction(
		DatabaseConnectionInterface $conn,
		string $doctor_binary,
		array $parsed_entries,
		int $base_revision,
		int $base_scheduling_revision,
		?int $actor_id,
		?string $draft_binary,
		?string $tab_nonce_hash,
		bool $require_existing_draft
	): DoctorCalendarSaveResult {
		if ( is_callable( $this->before_lock_hook ) ) {
			call_user_func( $this->before_lock_hook, $doctor_binary, $base_revision, $base_scheduling_revision );
		}

		// 1. Lock global scheduling settings first.
		$settings = $this->settings->lock_for_update();
		if ( null === $settings ) {
			throw DoctorCalendarException::scheduling_uninitialized();
		}

		if ( $this->timezone_authority->is_maintenance_mode() ) {
			throw DoctorCalendarException::maintenance_mode();
		}

		$wp_tz = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );

		// 2. Lock doctor and target calendar revision second.
		$doctor = $this->doctors->lock_by_id( $doctor_binary );
		$rev    = $this->doctors->lock_calendar_revision( $doctor_binary );
		if ( null === $doctor || null === $rev ) {
			throw DoctorCalendarException::not_found();
		}

		if ( $require_existing_draft ) {
			$locked_draft = $this->drafts->lock_unexpired_by_id_for_owner_tab(
				(string) $draft_binary,
				(int) $actor_id,
				(string) $tab_nonce_hash
			);
			if ( null === $locked_draft ) {
				throw CalendarDraftException::not_found();
			}

			$parsed_entries           = $this->parse_desired_selections_shape( $locked_draft->selection() );
			$base_revision            = $locked_draft->base_revision();
			$base_scheduling_revision = $locked_draft->base_scheduling_revision();
		}

		// 3. Reject stale global or doctor revision with 409 and zero writes (draft remains intact).
		if ( $rev['revision'] !== $base_revision || $settings->revision() !== $base_scheduling_revision ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer conflict revisions only.
			throw DoctorCalendarException::conflict( $rev['revision'], $settings->revision() );
		}

		// 4. Validate every requested slot position against current horizon, grid, and DST rules.
		$utc_now   = $this->capture_utc_now( $conn );
		$generated = SlotGridGenerator::generate_horizon_grid( $settings->grid(), $utc_now, $wp_tz );
		$horizon   = $generated->horizon();

		$desired_enabled_candidates = [];
		foreach ( $parsed_entries as $coord => $entry ) {
			$candidate = SlotGridGenerator::validate_slot_position(
				$settings->grid(),
				$horizon,
				$entry['local_date'],
				$entry['local_time'],
				$wp_tz
			);
			if ( $entry['enabled'] ) {
				$desired_enabled_candidates[ $coord ] = $candidate;
			}
		}

		// 5. Lock existing horizon slots in ascending slot_id order.
		$locked_slots      = $this->slots->lock_doctor_slots_in_date_range(
			$doctor_binary,
			$horizon->start_date(),
			$horizon->end_date()
		);
		$existing_by_coord = [];
		foreach ( $locked_slots as $slot ) {
			$coord                       = $this->coord_from_slot( $slot );
			$existing_by_coord[ $coord ] = $slot;
		}

		$disable_slot_ids      = [];
		$enable_existing_slots = [];
		$protected_coords      = [];

		foreach ( $locked_slots as $slot ) {
			$coord = $this->coord_from_slot( $slot );

			// Preserve booked, needs_review_locked, and booking_in_progress rows untouched.
			if ( $slot->is_terminal_or_locked() ) {
				$protected_coords[ $coord ] = true;
				continue;
			}

			if ( SlotState::AVAILABLE === $slot->state() ) {
				if ( ! isset( $desired_enabled_candidates[ $coord ] ) ) {
					$disable_slot_ids[] = $slot->slot_id_binary();
				}
			} elseif ( isset( $desired_enabled_candidates[ $coord ] ) ) {
				$enable_existing_slots[] = $slot;
			}
		}

		$create_candidates = [];
		foreach ( $desired_enabled_candidates as $coord => $candidate ) {
			if ( ! isset( $existing_by_coord[ $coord ] ) && ! isset( $protected_coords[ $coord ] ) ) {
				$create_candidates[] = $candidate;
			}
		}

		// 6. No-op detection: equal configurable configuration writes nothing to slots/revisions and deletes only matching draft.
		if ( [] === $disable_slot_ids && [] === $enable_existing_slots && [] === $create_candidates ) {
			$draft_deleted = $this->delete_matching_draft_in_tx( $actor_id, $doctor_binary, $tab_nonce_hash, $draft_binary );
			$view          = $this->build_grid_view(
				$doctor->doctor_id(),
				$rev['revision'],
				$settings->revision(),
				$generated,
				$locked_slots
			);

			return new DoctorCalendarSaveResult(
				false,
				$rev['revision'],
				$rev['revision'],
				$settings->revision(),
				null,
				$view,
				$draft_deleted
			);
		}

		// 7. Apply atomic holds invalidation, disables, enables, creations, single revision bump, and draft deletion.
		$invalidation_result = null;
		if ( [] !== $disable_slot_ids ) {
			$invalidation_result = $this->invalidator->invalidate_prelocked_slots(
				$locked_slots,
				InvalidationPlan::disable_slots( $disable_slot_ids )
			);
		}

		foreach ( $enable_existing_slots as $slot ) {
			$this->slots->set_admin_availability( $slot, SlotState::AVAILABLE );
		}

		foreach ( $create_candidates as $candidate ) {
			$this->slots->create_configured_slot(
				Uuid::generate_v4_binary(),
				$doctor_binary,
				$candidate->local_date(),
				$candidate->local_start_time(),
				$candidate->starts_at_utc(),
				$candidate->ends_at_utc(),
				SlotState::AVAILABLE,
				true
			);
		}

		$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
		$new_revision  = $rev['revision'] + 1;
		$draft_deleted = $this->delete_matching_draft_in_tx( $actor_id, $doctor_binary, $tab_nonce_hash, $draft_binary );
		$reloaded      = $this->slots->find_doctor_slots_in_horizon(
			$doctor_binary,
			$horizon->start_date(),
			$horizon->end_date()
		);

		$view = $this->build_grid_view(
			$doctor->doctor_id(),
			$new_revision,
			$settings->revision(),
			$generated,
			$reloaded
		);

		return new DoctorCalendarSaveResult(
			true,
			$rev['revision'],
			$new_revision,
			$settings->revision(),
			$invalidation_result,
			$view,
			$draft_deleted
		);
	}

	/**
	 * Deletes only the caller's matching owner+doctor+tab draft inside the active save transaction.
	 *
	 * @param int|null    $actor_id       Authenticated admin user ID.
	 * @param string      $doctor_binary  16-byte binary doctor UUID.
	 * @param string|null $tab_nonce_hash 32-byte binary SHA-256 tab digest, or null when not saving a draft.
	 * @param string|null $draft_binary   Optional 16-byte binary draft UUID.
	 * @return bool
	 */
	private function delete_matching_draft_in_tx(
		?int $actor_id,
		string $doctor_binary,
		?string $tab_nonce_hash,
		?string $draft_binary
	): bool {
		if ( null === $tab_nonce_hash || null === $actor_id ) {
			return false;
		}

		return $this->drafts->delete_for_owner_doctor_tab(
			$actor_id,
			$doctor_binary,
			$tab_nonce_hash,
			$draft_binary
		) > 0;
	}

	/**
	 * Extracts canonical on-grid selection entries from generated candidates and persisted slots (excluding off-grid preserved rows).
	 *
	 * @param GeneratedGrid      $generated Generated horizon grid.
	 * @param DoctorSlotRecord[] $persisted Persisted horizon slots.
	 * @return array<int, array{local_date:string,local_time:string,enabled:bool}>
	 */
	private function extract_initial_selection( GeneratedGrid $generated, array $persisted ): array {
		$persisted_by_coord = [];
		foreach ( $persisted as $slot ) {
			$persisted_by_coord[ $this->coord_from_slot( $slot ) ] = $slot;
		}

		$entries = [];
		foreach ( $generated->candidates() as $candidate ) {
			$coord     = $candidate->local_date() . '|' . $candidate->local_time_hm();
			$slot      = $persisted_by_coord[ $coord ] ?? null;
			$entries[] = [
				'local_date' => $candidate->local_date(),
				'local_time' => $candidate->local_time_hm(),
				'enabled'    => null !== $slot && $slot->enabled(),
			];
		}

		return $entries;
	}

	/**
	 * Builds normalized admin grid view merging generated horizon slots with persisted rows and active hold flags.
	 *
	 * @param string             $doctor_uuid Canonical doctor UUID.
	 * @param int                $revision    Calendar revision.
	 * @param int                $sched_rev   Global scheduling revision.
	 * @param GeneratedGrid      $generated   Generated horizon grid candidates.
	 * @param DoctorSlotRecord[] $persisted   Persisted horizon slots.
	 * @return DoctorCalendarGridView
	 */
	private function build_grid_view(
		string $doctor_uuid,
		int $revision,
		int $sched_rev,
		GeneratedGrid $generated,
		array $persisted
	): DoctorCalendarGridView {
		$persisted_by_coord = [];
		$slot_ids_binary    = [];

		foreach ( $persisted as $slot ) {
			$coord                        = $this->coord_from_slot( $slot );
			$persisted_by_coord[ $coord ] = $slot;
			$slot_ids_binary[]            = $slot->slot_id_binary();
		}

		$held_set = $this->holds->find_active_held_slot_id_set( $slot_ids_binary );
		$items    = [];
		$seen     = [];

		foreach ( $generated->candidates() as $candidate ) {
			$coord          = $candidate->local_date() . '|' . $candidate->local_time_hm();
			$seen[ $coord ] = true;
			$slot           = $persisted_by_coord[ $coord ] ?? null;

			if ( null === $slot ) {
				$items[] = new DoctorCalendarSlotItem(
					null,
					$candidate->local_date(),
					$candidate->local_time_hm(),
					InstantCodec::format_api_utc( $candidate->starts_at_utc() ),
					InstantCodec::format_api_utc( $candidate->ends_at_utc() ),
					SlotState::DERIVED_UNCONFIGURED,
					SlotState::DERIVED_UNCONFIGURED,
					false,
					false,
					false
				);
				continue;
			}

			$items[] = $this->slot_record_to_item( $slot, isset( $held_set[ $slot->slot_id_binary() ] ) );
		}

		// Also include any off-grid preserved rows (for example booked/locked rows from a prior grid).
		foreach ( $persisted as $slot ) {
			$coord = $this->coord_from_slot( $slot );
			if ( isset( $seen[ $coord ] ) ) {
				continue;
			}

			$items[] = $this->slot_record_to_item( $slot, isset( $held_set[ $slot->slot_id_binary() ] ) );
		}

		return new DoctorCalendarGridView(
			$doctor_uuid,
			$revision,
			$sched_rev,
			$generated->horizon()->site_timezone(),
			$generated->configuration()->duration_minutes(),
			$generated->horizon()->dates(),
			$items,
			$generated->omitted_dst_positions()
		);
	}

	/**
	 * Converts one persisted DoctorSlotRecord into a safe DoctorCalendarSlotItem.
	 *
	 * @param DoctorSlotRecord $slot    Persisted slot record.
	 * @param bool             $is_held Whether an unexpired SlotHold exists.
	 * @return DoctorCalendarSlotItem
	 */
	private function slot_record_to_item( DoctorSlotRecord $slot, bool $is_held ): DoctorCalendarSlotItem {
		$effective_state = ( SlotState::AVAILABLE === $slot->state() && $slot->enabled() && $is_held )
			? SlotState::DERIVED_HELD
			: $slot->state();

		return new DoctorCalendarSlotItem(
			$slot->slot_id(),
			$slot->local_date(),
			substr( $slot->local_start_time(), 0, 5 ),
			InstantCodec::format_api_utc( $slot->starts_at_utc() ),
			InstantCodec::format_api_utc( $slot->ends_at_utc() ),
			$effective_state,
			$slot->state(),
			$slot->enabled(),
			$is_held,
			$slot->is_terminal_or_locked()
		);
	}

	/**
	 * Normalizes desired selection structure before transaction locks are acquired.
	 *
	 * @param array<int, array<string, mixed>> $desired_selections Desired selection entries.
	 * @return array<string, array{local_date:string,local_time:string,enabled:bool}>
	 * @throws DoctorCalendarException When entry format or conflicting duplicates occur.
	 */
	private function parse_desired_selections_shape( array $desired_selections ): array {
		$normalized = [];

		foreach ( $desired_selections as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['local_date'], $entry['local_time'] ) ) {
				throw DoctorCalendarException::invalid_input( 'Each calendar selection entry must provide local_date and local_time.' );
			}

			if ( ! is_string( $entry['local_date'] ) || ! is_string( $entry['local_time'] ) ) {
				throw DoctorCalendarException::invalid_input( 'Calendar local_date and local_time values must be strings.' );
			}

			try {
				$norm_date = LocalDateTimeProjector::parse_local_date( trim( $entry['local_date'] ) )['formatted'];
				$norm_hm   = LocalDateTimeProjector::parse_local_time( trim( $entry['local_time'] ), true )['formatted_hm'];
			} catch ( TimeException $exception ) {
				unset( $exception );
				throw DoctorCalendarException::invalid_input( 'Calendar selection contains an invalid local_date or local_time format.' );
			}

			$enabled = array_key_exists( 'enabled', $entry ) ? (bool) $entry['enabled'] : true;
			$coord   = $norm_date . '|' . $norm_hm;

			if ( isset( $normalized[ $coord ] ) && $normalized[ $coord ]['enabled'] !== $enabled ) {
				throw DoctorCalendarException::invalid_input( 'Duplicate calendar slot position specifies conflicting enabled states.' );
			}

			$normalized[ $coord ] = [
				'local_date' => $norm_date,
				'local_time' => $norm_hm,
				'enabled'    => $enabled,
			];
		}

		return $normalized;
	}

	/**
	 * Builds canonical YYYY-MM-DD|HH:mm coordinate key from a DoctorSlotRecord.
	 *
	 * @param DoctorSlotRecord $slot Persisted slot record.
	 * @return string
	 */
	private function coord_from_slot( DoctorSlotRecord $slot ): string {
		return $slot->local_date() . '|' . substr( $slot->local_start_time(), 0, 5 );
	}

	/**
	 * Captures authoritative UTC instant once per operation from provider or database clock.
	 *
	 * @param DatabaseConnectionInterface $connection Active connection.
	 * @return DateTimeImmutable
	 * @throws DoctorCalendarException When database UTC clock cannot be read.
	 */
	private function capture_utc_now( DatabaseConnectionInterface $connection ): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw DoctorCalendarException::invalid_input( 'Custom UTC clock provider must return a DateTimeImmutable.' );
			}

			return $provided;
		}

		$raw = $connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw DoctorCalendarException::invalid_input( 'Unable to read authoritative database UTC_TIMESTAMP(6).' );
		}

		return InstantCodec::parse_db_utc( trim( $raw ) );
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws DoctorCalendarException When unauthorized.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw DoctorCalendarException::forbidden();
		}
	}

	/**
	 * Validates and converts a canonical doctor UUID string to 16-byte binary.
	 *
	 * @param string $doctor_uuid Canonical UUID string.
	 * @return string 16-byte binary UUID.
	 * @throws DoctorCalendarException When UUID is malformed.
	 */
	private function parse_doctor_uuid( string $doctor_uuid ): string {
		return $this->parse_uuid_or_throw( $doctor_uuid, 'Invalid doctor UUID.' );
	}

	/**
	 * Validates and converts a canonical UUID string to 16-byte binary.
	 *
	 * @param string $uuid    Canonical UUID string.
	 * @param string $message Error message on failure.
	 * @return string 16-byte binary UUID.
	 * @throws DoctorCalendarException When UUID is malformed.
	 */
	private function parse_uuid_or_throw( string $uuid, string $message ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller error literal.
			throw DoctorCalendarException::invalid_input( $message );
		}
	}

	/**
	 * Validates a raw per-tab secret and hashes it into a 32-byte binary SHA-256 digest.
	 *
	 * @param string $raw_tab_nonce Raw per-tab editor secret.
	 * @return string 32-byte binary digest.
	 * @throws DoctorCalendarException When tab nonce format is invalid.
	 */
	private function validate_and_hash_tab_nonce( string $raw_tab_nonce ): string {
		try {
			return CalendarDraftRepository::hash_valid_tab_nonce( $raw_tab_nonce );
		} catch ( CalendarDraftException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed domain validation message.
			throw DoctorCalendarException::invalid_input( $exception->getMessage() );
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
}
