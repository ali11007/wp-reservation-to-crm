<?php
/**
 * Local public availability query service for a single eligible doctor across today+29 local dates (IMP-021).
 *
 * @package MahanClinic\Booking\Booking\Availability
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Availability;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SlotGridGenerator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Uuid;

/**
 * Queries one selected eligible doctor's indexed local availability without ever contacting Didar or leaking reasons/drafts.
 */
final class PublicAvailabilityService {

	/**
	 * Queryable connection used only for single-request UTC_TIMESTAMP(6) capture.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Service-doctor assignment repository.
	 *
	 * @var ServiceDoctorAssignmentRepository
	 */
	private ServiceDoctorAssignmentRepository $assignments;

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
	 * Slot hold repository for unexpired hold presence checks without context or token exposure.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Local Didar integration readiness evaluator (never queries Didar HTTP).
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $integration_readiness;

	/**
	 * WordPress IANA timezone mirror authority.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Scheduling maintenance mode option store.
	 *
	 * @var SchedulingMaintenanceStore
	 */
	private SchedulingMaintenanceStore $maintenance_store;

	/**
	 * Optional deterministic UTC now provider for testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection            Active queryable DB connection.
	 * @param DoctorRepository                     $doctors               Doctor repository.
	 * @param ServiceDoctorAssignmentRepository    $assignments           Service-doctor assignment repository.
	 * @param SchedulingSettingsRepository         $settings              Scheduling settings repository.
	 * @param DoctorSlotRepository                 $slots                 Doctor slot repository.
	 * @param SlotHoldRepository                   $holds                 Slot hold repository.
	 * @param IntegrationReadinessEvaluator        $integration_readiness Local integration readiness evaluator.
	 * @param TimezoneAuthority                    $timezone_authority    WordPress IANA timezone authority.
	 * @param SchedulingMaintenanceStore|null      $maintenance_store     Optional maintenance mode store.
	 * @param callable|null                        $utc_now_provider      Optional UTC now DateTimeImmutable provider.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		DoctorRepository $doctors,
		ServiceDoctorAssignmentRepository $assignments,
		SchedulingSettingsRepository $settings,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		IntegrationReadinessEvaluator $integration_readiness,
		TimezoneAuthority $timezone_authority,
		?SchedulingMaintenanceStore $maintenance_store = null,
		?callable $utc_now_provider = null
	) {
		$this->connection            = $connection;
		$this->doctors               = $doctors;
		$this->assignments           = $assignments;
		$this->settings              = $settings;
		$this->slots                 = $slots;
		$this->holds                 = $holds;
		$this->integration_readiness = $integration_readiness;
		$this->timezone_authority    = $timezone_authority;
		$this->maintenance_store     = $maintenance_store ?? new SchedulingMaintenanceStore();
		$this->utc_now_provider      = $utc_now_provider;
	}

	/**
	 * Returns one selected eligible doctor's full 30-local-date normalized grid from local storage only.
	 *
	 * Never queries Didar, never exposes calendar drafts, and normalizes all nonselectable states to disabled.
	 *
	 * @param string      $doctor_uuid  Canonical doctor UUID string.
	 * @param string|null $service_uuid Optional canonical active service UUID string to validate assignment eligibility.
	 * @return PublicAvailabilityGrid
	 * @throws PublicAvailabilityException When integration/scheduling/maintenance gates fail, UUIDs are invalid, or doctor is ineligible.
	 */
	public function get_doctor_availability( string $doctor_uuid, ?string $service_uuid = null ): PublicAvailabilityGrid {
		// 1. Gate unhealthy configuration before disclosing doctor or slot availability.
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw PublicAvailabilityException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw PublicAvailabilityException::maintenance_mode();
		}

		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw PublicAvailabilityException::scheduling_uninitialized();
		}

		$wp_tz = $this->timezone_authority->require_matching_mirror( $settings->site_timezone() );

		// 2. Validate selected doctor (and optional selected service) server-side.
		$doctor_binary = $this->parse_uuid_or_throw( $doctor_uuid, true );

		if ( null !== $service_uuid ) {
			$service_binary = $this->parse_uuid_or_throw( $service_uuid, false );
			if ( ! $this->assignments->is_pair_eligible_for_public_booking( $service_binary, $doctor_binary ) ) {
				throw PublicAvailabilityException::doctor_not_eligible();
			}
		}

		$doctor = $this->doctors->find_by_id( $doctor_binary );
		$rev    = $this->doctors->find_calendar_revision( $doctor_binary );
		if ( null === $doctor || ! $doctor->is_active() || null === $rev ) {
			throw PublicAvailabilityException::doctor_not_eligible();
		}

		// 3. Capture authoritative UTC instant once per request and compute exact 30-local-date grid.
		$utc_now   = $this->capture_utc_now();
		$generated = SlotGridGenerator::generate_horizon_grid( $settings->grid(), $utc_now, $wp_tz );
		$horizon   = $generated->horizon();

		// 4. Query only the selected doctor's indexed local projection within [today, today + 29].
		$available_slots = $this->slots->find_public_available_slots_in_horizon(
			$doctor_binary,
			$horizon->start_date(),
			$horizon->end_date(),
			$utc_now
		);

		$available_by_coord = [];
		$slot_ids_binary    = [];
		foreach ( $available_slots as $slot ) {
			$coord                        = $slot->local_date() . '|' . substr( $slot->local_start_time(), 0, 5 );
			$available_by_coord[ $coord ] = $slot;
			$slot_ids_binary[]            = $slot->slot_id_binary();
		}

		$held_set = $this->holds->find_active_held_slot_id_set( $slot_ids_binary, $utc_now );

		// 5. Normalize every valid in-horizon grid position strictly to 'selectable' or 'disabled'.
		$items = [];
		foreach ( $generated->candidates() as $candidate ) {
			$coord = $candidate->local_date() . '|' . $candidate->local_time_hm();
			$slot  = $available_by_coord[ $coord ] ?? null;

			if ( null !== $slot && $this->is_candidate_selectable( $slot, $doctor_binary, $candidate->db_starts_at_utc(), $candidate->db_ends_at_utc(), $utc_now, $held_set ) ) {
				$items[] = PublicAvailabilitySlotItem::selectable( $slot->slot_id(), $candidate );
				continue;
			}

			$items[] = PublicAvailabilitySlotItem::disabled( $candidate );
		}

		return new PublicAvailabilityGrid(
			$doctor->doctor_id(),
			$rev['revision'],
			$settings->revision(),
			$horizon->site_timezone(),
			$generated->configuration()->duration_minutes(),
			$horizon->dates(),
			$items
		);
	}

	/**
	 * Evaluates whether a persisted slot matches the grid candidate, is future/enabled/available, and has no unexpired hold.
	 *
	 * @param DoctorSlotRecord|null $slot                 Matched persisted slot or null.
	 * @param string                $doctor_binary        16-byte binary selected doctor UUID.
	 * @param string                $expected_start_db    Candidate UTC start formatted as DB DATETIME(6).
	 * @param string                $expected_end_db      Candidate UTC end formatted as DB DATETIME(6).
	 * @param DateTimeImmutable     $utc_now              Single request-captured UTC instant.
	 * @param array<string, bool>   $held_set             Binary slot_id set of unexpired active holds.
	 * @return bool
	 */
	private function is_candidate_selectable(
		?DoctorSlotRecord $slot,
		string $doctor_binary,
		string $expected_start_db,
		string $expected_end_db,
		DateTimeImmutable $utc_now,
		array $held_set
	): bool {
		if ( null === $slot ) {
			return false;
		}

		if ( $slot->doctor_id_binary() !== $doctor_binary ) {
			return false;
		}

		if ( ! $slot->is_selectable_without_hold( $utc_now ) ) {
			return false;
		}

		if ( isset( $held_set[ $slot->slot_id_binary() ] ) ) {
			return false;
		}

		if ( InstantCodec::format_db_utc( $slot->starts_at_utc() ) !== $expected_start_db ) {
			return false;
		}

		return InstantCodec::format_db_utc( $slot->ends_at_utc() ) === $expected_end_db;
	}

	/**
	 * Parses a canonical UUID string into 16-byte binary form or throws a safe PublicAvailabilityException.
	 *
	 * @param string $uuid      Raw UUID input.
	 * @param bool   $is_doctor True for doctor UUID, false for service UUID.
	 * @return string 16-byte binary UUID.
	 * @throws PublicAvailabilityException When UUID format is invalid.
	 */
	private function parse_uuid_or_throw( string $uuid, bool $is_doctor ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed domain error factory.
			throw $is_doctor ? PublicAvailabilityException::invalid_doctor_id() : PublicAvailabilityException::invalid_service_id();
		}
	}

	/**
	 * Captures authoritative database UTC instant once per request.
	 *
	 * @return DateTimeImmutable
	 * @throws PublicAvailabilityException When database UTC clock cannot be read.
	 */
	private function capture_utc_now(): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw PublicAvailabilityException::internal_error();
			}

			return $provided;
		}

		$raw = $this->connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw PublicAvailabilityException::internal_error();
		}

		try {
			return InstantCodec::parse_db_utc( trim( $raw ) );
		} catch ( TimeException $exception ) {
			unset( $exception );
			throw PublicAvailabilityException::internal_error();
		}
	}
}
