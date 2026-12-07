<?php
/**
 * Global scheduling-settings and atomic impact-reset service (BR-006/018/019 / Rule 9 / CAL / STATE / IMP-015).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\InvalidationResult;
use MahanClinic\Booking\Booking\Slots\RevisionUpdateCoordinatorInterface;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;

/**
 * Validates global grid configuration, requires prominent impact confirmation, and applies atomic booked-day/reset rules.
 */
final class SchedulingSettingsService {

	/**
	 * Scheduling settings repository.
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
	 * Slot hold repository for impact previews without locking contexts.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Shared administrative slot invalidation primitive (IMP-019).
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
	 * Authoritative WordPress IANA timezone mirror guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional provider returning acting WordPress admin user ID.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Constructor.
	 *
	 * @param SchedulingSettingsRepository  $settings                 Settings repository.
	 * @param DoctorSlotRepository          $slots                    Slot repository.
	 * @param SlotHoldRepository            $holds                    Hold repository.
	 * @param AdministrativeSlotInvalidator $invalidator              Shared invalidator primitive.
	 * @param TransactionRunner             $transactions             Transaction runner.
	 * @param CapabilityGuard               $capability_guard         Capability guard.
	 * @param TimezoneAuthority             $timezone_authority       WordPress IANA timezone guard.
	 * @param callable|null                 $current_user_id_provider Optional current user ID provider.
	 */
	public function __construct(
		SchedulingSettingsRepository $settings,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		AdministrativeSlotInvalidator $invalidator,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		TimezoneAuthority $timezone_authority,
		?callable $current_user_id_provider = null
	) {
		$this->settings                 = $settings;
		$this->slots                    = $slots;
		$this->holds                    = $holds;
		$this->invalidator              = $invalidator;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->timezone_authority       = $timezone_authority;
		$this->current_user_id_provider = $current_user_id_provider;
	}

	/**
	 * Loads current global scheduling settings for authorized administrators.
	 *
	 * @return SchedulingSettingsRecord|null
	 * @throws SchedulingSettingsException When caller lacks manage_options.
	 */
	public function get_for_admin(): ?SchedulingSettingsRecord {
		$this->assert_admin_authorized();

		return $this->settings->get();
	}

	/**
	 * Validates candidate global grid parameters and returns a non-mutating impact preview/warning.
	 *
	 * @param int    $duration_minutes Slot length (30..90 in 15-minute increments).
	 * @param string $day_start        24-hour HH:mm day start.
	 * @param string $day_end          24-hour HH:mm day end.
	 * @return GlobalSchedulingImpactWarning
	 * @throws SchedulingSettingsException When unauthorized.
	 * @throws GridValidationException     When grid parameters violate rules.
	 */
	public function preview_global_grid_change(
		int $duration_minutes,
		string $day_start,
		string $day_end
	): GlobalSchedulingImpactWarning {
		$this->assert_admin_authorized();
		$candidate_grid = new GridConfiguration( $duration_minutes, $day_start, $day_end );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $candidate_grid ): GlobalSchedulingImpactWarning {
				unset( $conn );

				$existing = $this->settings->lock_for_update();
				if ( null === $existing ) {
					$this->timezone_authority->require_configured_timezone();

					return new GlobalSchedulingImpactWarning( false, true, true, 0, 0, 0, 0, 0, 0, 0, 0 );
				}

				$this->timezone_authority->require_matching_mirror( $existing->site_timezone() );

				if ( $existing->equals_grid( $candidate_grid ) ) {
					return new GlobalSchedulingImpactWarning(
						false,
						false,
						false,
						$existing->revision(),
						0,
						0,
						0,
						0,
						0,
						0,
						0
					);
				}

				$this->settings->lock_all_calendar_revisions();
				$future_slots = $this->slots->lock_all_future_slots();
				$analysis     = $this->analyze_future_slots( $future_slots );

				return $this->build_impact_warning( $existing, $analysis );
			}
		);
	}

	/**
	 * Validates and persists global grid configuration, requiring confirmation before resetting future availability.
	 *
	 * Lock order inside transaction: mc_scheduling_settings -> mc_calendar_revisions (asc doctor_id) ->
	 * mc_doctor_slots (asc slot_id) -> mc_slot_holds (asc slot_id). Never locks mc_hold_contexts.
	 *
	 * @param int      $duration_minutes  Slot duration in minutes (30..90, 15-min steps).
	 * @param string   $day_start         24-hour HH:mm day start.
	 * @param string   $day_end           24-hour HH:mm day end.
	 * @param bool     $confirm_impact    Must be true to apply a change to existing global settings.
	 * @param int|null $expected_revision Optional CAS check against current mc_scheduling_settings.revision.
	 * @return GlobalSchedulingSaveResult
	 * @throws SchedulingSettingsException When unauthorized, CAS conflicts, or confirmation is missing.
	 * @throws GridValidationException     When grid parameters violate rules.
	 */
	public function save_global_grid(
		int $duration_minutes,
		string $day_start,
		string $day_end,
		bool $confirm_impact = false,
		?int $expected_revision = null
	): GlobalSchedulingSaveResult {
		$this->assert_admin_authorized();
		$this->assert_not_in_maintenance_mode();
		$candidate_grid = new GridConfiguration( $duration_minutes, $day_start, $day_end );
		$actor_id       = $this->resolve_actor_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use (
				$candidate_grid,
				$confirm_impact,
				$expected_revision,
				$actor_id
			): GlobalSchedulingSaveResult {
				unset( $conn );

				$existing = $this->settings->lock_for_update();

				if ( null === $existing ) {
					$wp_tz   = $this->timezone_authority->require_configured_timezone();
					$initial = $this->settings->insert_initial( $candidate_grid, $wp_tz->getName() );
					$warning = new GlobalSchedulingImpactWarning( false, true, true, 0, 0, 0, 0, 0, 0, 0, 0 );

					return new GlobalSchedulingSaveResult( $initial, true, $warning, null );
				}

				$this->timezone_authority->require_matching_mirror( $existing->site_timezone() );

				if ( null !== $expected_revision && $existing->revision() !== $expected_revision ) {
					throw SchedulingSettingsException::conflict(
						'Global scheduling settings changed concurrently. Reload current settings before saving.'
					);
				}

				if ( $existing->equals_grid( $candidate_grid ) ) {
					$warning = new GlobalSchedulingImpactWarning(
						false,
						false,
						false,
						$existing->revision(),
						0,
						0,
						0,
						0,
						0,
						0,
						0
					);

					return new GlobalSchedulingSaveResult( $existing, false, $warning, null );
				}

				$locked_revisions = $this->settings->lock_all_calendar_revisions();
				$future_slots     = $this->slots->lock_all_future_slots();
				$analysis         = $this->analyze_future_slots( $future_slots );
				$warning          = $this->build_impact_warning( $existing, $analysis );

				if ( ! $confirm_impact ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact count summary object.
					throw SchedulingSettingsException::confirmation_required( $warning );
				}

				$updated_settings = $this->settings->update_grid_and_increment_revision( $candidate_grid );
				$plan             = new InvalidationPlan( $analysis['slot_actions'] );
				$all_doctor_ids   = array_keys( $locked_revisions );

				$coordinator = new class( $this->settings, $updated_settings->revision(), $all_doctor_ids, $actor_id ) implements RevisionUpdateCoordinatorInterface {
					/**
					 * Settings repository.
					 *
					 * @var SchedulingSettingsRepository
					 */
					private SchedulingSettingsRepository $settings;

					/**
					 * Newly committed global scheduling revision.
					 *
					 * @var int
					 */
					private int $new_scheduling_revision;

					/**
					 * All live locked binary doctor UUIDs.
					 *
					 * @var string[]
					 */
					private array $all_doctor_ids;

					/**
					 * Optional acting admin user ID.
					 *
					 * @var int|null
					 */
					private ?int $actor_id;

					/**
					 * Constructor.
					 *
					 * @param SchedulingSettingsRepository $settings                Settings repo.
					 * @param int                          $new_scheduling_revision New global revision.
					 * @param string[]                     $all_doctor_ids          All locked doctor IDs.
					 * @param int|null                     $actor_id                Acting WP user ID.
					 */
					public function __construct(
						SchedulingSettingsRepository $settings,
						int $new_scheduling_revision,
						array $all_doctor_ids,
						?int $actor_id
					) {
						$this->settings                = $settings;
						$this->new_scheduling_revision = $new_scheduling_revision;
						$this->all_doctor_ids          = $all_doctor_ids;
						$this->actor_id                = $actor_id;
					}

					/**
					 * Increments each affected doctor's calendar revision once and syncs global scheduling_revision atomically.
					 *
					 * @param InvalidationResult $result Shared invalidation outcome.
					 * @return void
					 */
					public function coordinate_revisions( InvalidationResult $result ): void {
						$affected     = $result->affected_doctor_ids();
						$affected_map = array_fill_keys( $affected, true );
						$unaffected   = [];

						foreach ( $this->all_doctor_ids as $doctor_id_binary ) {
							if ( ! isset( $affected_map[ $doctor_id_binary ] ) ) {
								$unaffected[] = $doctor_id_binary;
							}
						}

						$this->settings->apply_global_revision_to_calendar_revisions(
							$this->new_scheduling_revision,
							$affected,
							$unaffected,
							$this->actor_id
						);
					}
				};

				$invalidation = $this->invalidator->invalidate_prelocked_slots(
					$future_slots,
					$plan,
					$coordinator
				);

				return new GlobalSchedulingSaveResult( $updated_settings, true, $warning, $invalidation );
			}
		);
	}

	/**
	 * Classifies future slots into per-(doctor, local_date) booked/locked days vs clearable days.
	 *
	 * @param DoctorSlotRecord[] $future_slots Locked future slot records.
	 * @return array{
	 *     slot_actions:array<string, string>,
	 *     configurable_slot_ids:string[],
	 *     booked_count:int,
	 *     locked_count:int,
	 *     booked_days_count:int,
	 *     disable_count:int,
	 *     unconfigure_count:int,
	 *     affected_doctor_ids:string[]
	 * }
	 */
	private function analyze_future_slots( array $future_slots ): array {
		$booked_or_locked_days = [];
		$booked_count          = 0;
		$locked_count          = 0;

		foreach ( $future_slots as $slot ) {
			if ( ! $slot->is_terminal_or_locked() ) {
				continue;
			}

			$day_key                           = $slot->doctor_id_binary() . '|' . $slot->local_date();
			$booked_or_locked_days[ $day_key ] = true;

			if ( SlotState::BOOKED === $slot->state() ) {
				++$booked_count;
			} else {
				++$locked_count;
			}
		}

		$slot_actions          = [];
		$configurable_slot_ids = [];
		$disable_count         = 0;
		$unconfigure_count     = 0;
		$affected_doctors      = [];

		foreach ( $future_slots as $slot ) {
			$slot_id = $slot->slot_id_binary();
			$day_key = $slot->doctor_id_binary() . '|' . $slot->local_date();
			$action  = isset( $booked_or_locked_days[ $day_key ] )
				? InvalidationPlan::ACTION_DISABLE
				: InvalidationPlan::ACTION_UNCONFIGURE;

			$slot_actions[ $slot_id ] = $action;

			if ( $slot->is_terminal_or_locked() ) {
				continue;
			}

			$configurable_slot_ids[]                       = $slot_id;
			$affected_doctors[ $slot->doctor_id_binary() ] = true;

			if ( InvalidationPlan::ACTION_DISABLE === $action ) {
				if ( SlotState::AVAILABLE === $slot->state() || $slot->enabled() ) {
					++$disable_count;
				}
			} else {
				++$unconfigure_count;
			}
		}

		return [
			'slot_actions'          => $slot_actions,
			'configurable_slot_ids' => $configurable_slot_ids,
			'booked_count'          => $booked_count,
			'locked_count'          => $locked_count,
			'booked_days_count'     => count( $booked_or_locked_days ),
			'disable_count'         => $disable_count,
			'unconfigure_count'     => $unconfigure_count,
			'affected_doctor_ids'   => array_keys( $affected_doctors ),
		];
	}

	/**
	 * Builds non-sensitive GlobalSchedulingImpactWarning including locked active hold count.
	 *
	 * @param SchedulingSettingsRecord $existing Current global settings record.
	 * @param array<string, mixed>     $analysis Result from analyze_future_slots().
	 * @return GlobalSchedulingImpactWarning
	 */
	private function build_impact_warning( SchedulingSettingsRecord $existing, array $analysis ): GlobalSchedulingImpactWarning {
		$configurable_slot_ids = $analysis['configurable_slot_ids'];
		$locked_holds          = [] === $configurable_slot_ids
			? []
			: $this->holds->lock_holds_by_slot_ids( $configurable_slot_ids );

		return new GlobalSchedulingImpactWarning(
			true,
			false,
			true,
			$existing->revision(),
			count( $locked_holds ),
			$analysis['booked_count'],
			$analysis['locked_count'],
			$analysis['booked_days_count'],
			$analysis['disable_count'],
			$analysis['unconfigure_count'],
			count( $analysis['affected_doctor_ids'] )
		);
	}

	/**
	 * Ensures scheduling maintenance mode is not active before saving global settings.
	 *
	 * @return void
	 * @throws SchedulingSettingsException When maintenance mode is active.
	 */
	private function assert_not_in_maintenance_mode(): void {
		if ( $this->timezone_authority->is_maintenance_mode() ) {
			throw SchedulingSettingsException::maintenance_mode();
		}
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws SchedulingSettingsException When unauthorized.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw SchedulingSettingsException::forbidden();
		}
	}

	/**
	 * Resolves optional acting WordPress admin user ID.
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
