<?php
/**
 * Shared domain composition connecting public holds/availability and all admin mutation services to AdministrativeSlotInvalidator (IMP-023).
 *
 * @package MahanClinic\Booking\Booking
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking;

use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\CatalogSlotInvalidationHook;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;

/**
 * Wires global-grid, calendar-save, timezone-migration, and catalog-impact services to one shared invalidator without Null*Hooks.
 */
final class BookingDomainServices {

	/**
	 * Shared administrative slot invalidator.
	 *
	 * @var AdministrativeSlotInvalidator
	 */
	private AdministrativeSlotInvalidator $invalidator;

	/**
	 * Shared catalog invalidation hook.
	 *
	 * @var CatalogSlotInvalidationHook
	 */
	private CatalogSlotInvalidationHook $catalog_hook;

	/**
	 * Global scheduling settings service.
	 *
	 * @var SchedulingSettingsService
	 */
	private SchedulingSettingsService $scheduling_settings;

	/**
	 * Doctor calendar load/save service.
	 *
	 * @var DoctorCalendarService
	 */
	private DoctorCalendarService $doctor_calendar;

	/**
	 * Calendar draft service.
	 *
	 * @var CalendarDraftService
	 */
	private CalendarDraftService $calendar_drafts;

	/**
	 * Controlled timezone migration service.
	 *
	 * @var TimezoneMigrationService
	 */
	private TimezoneMigrationService $timezone_migration;

	/**
	 * Doctors domain service wired to catalog invalidation hook.
	 *
	 * @var DoctorService
	 */
	private DoctorService $doctors;

	/**
	 * Services domain service wired to catalog invalidation hook.
	 *
	 * @var ServiceDomainService
	 */
	private ServiceDomainService $services;

	/**
	 * Service-doctor assignment service wired to catalog invalidation hook.
	 *
	 * @var ServiceDoctorAssignmentService
	 */
	private ServiceDoctorAssignmentService $assignments;

	/**
	 * Catalog impact preview/confirmation service.
	 *
	 * @var CatalogImpactService
	 */
	private CatalogImpactService $catalog_impact;

	/**
	 * Local public availability query service.
	 *
	 * @var PublicAvailabilityService
	 */
	private PublicAvailabilityService $public_availability;

	/**
	 * Atomic slot hold acquire/reuse/replace/release service.
	 *
	 * @var SlotHoldService
	 */
	private SlotHoldService $slot_holds;

	/**
	 * Atomic booking commit lease and local outcome service.
	 *
	 * @var BookingCommitService
	 */
	private BookingCommitService $booking_commits;

	/**
	 * Bounded cleanup and commit-lease recovery service.
	 *
	 * @var BookingCleanupAndRecoveryService
	 */
	private BookingCleanupAndRecoveryService $cleanup_and_recovery;

	/**
	 * Restricted administrator needs-review incident finalization and diagnostics service.
	 *
	 * @var NeedsReviewIncidentService
	 */
	private NeedsReviewIncidentService $needs_review_incidents;

	/**
	 * UTC session guard.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Non-secret plugin configuration.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * Authoritative WordPress timezone guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Scheduling maintenance mode store.
	 *
	 * @var SchedulingMaintenanceStore
	 */
	private SchedulingMaintenanceStore $maintenance_store;

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctor_repository;

	/**
	 * Service repository.
	 *
	 * @var ServiceRepository
	 */
	private ServiceRepository $service_repository;

	/**
	 * Scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $scheduling_settings_repository;

	/**
	 * Localized plain-text booking terms service.
	 *
	 * @var BookingTermsService
	 */
	private BookingTermsService $booking_terms;

	/**
	 * Restricted Didar settings domain service.
	 *
	 * @var DidarSettingsService
	 */
	private DidarSettingsService $didar_settings;

	/**
	 * Didar field-map repository.
	 *
	 * @var DidarFieldMapRepository
	 */
	private DidarFieldMapRepository $didar_field_map_repository;

	/**
	 * Didar field-map review and seeding service.
	 *
	 * @var DidarFieldMapService
	 */
	private DidarFieldMapService $didar_field_maps;

	/**
	 * Local integration readiness evaluator.
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $readiness_evaluator;

	/**
	 * Didar extra-field mapping gate checker.
	 *
	 * @var DidarExtraFieldMappingChecker
	 */
	private DidarExtraFieldMappingChecker $extra_field_mapping_checker;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection               Active queryable connection.
	 * @param CapabilityGuard                      $capability_guard         Admin capability guard.
	 * @param NonSecretConfig|null                 $config                   Optional non-secret config override.
	 * @param DidarSecretCipher|null               $secret_cipher            Optional Didar secret cipher override.
	 * @param SchedulingMaintenanceStore|null      $maintenance_store        Optional maintenance mode store override.
	 * @param callable|null                        $current_user_id_provider Optional acting WP user ID provider.
	 * @param callable|null                        $utc_now_provider         Optional deterministic UTC now provider.
	 * @param IncidentLogger|null                  $incident_logger          Optional redacted incident logger.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		CapabilityGuard $capability_guard,
		?NonSecretConfig $config = null,
		?DidarSecretCipher $secret_cipher = null,
		?SchedulingMaintenanceStore $maintenance_store = null,
		?callable $current_user_id_provider = null,
		?callable $utc_now_provider = null,
		?IncidentLogger $incident_logger = null
	) {
		$resolved_config      = $config ?? new NonSecretConfig();
		$utc_guard            = new UtcSessionGuard();
		$transactions         = new TransactionRunner( $connection, $utc_guard );
		$timezone_authority   = new TimezoneAuthority( $resolved_config );
		$resolved_maintenance = $maintenance_store ?? new SchedulingMaintenanceStore();

		$doctor_repo     = new DoctorRepository( $connection, $resolved_config, $utc_guard );
		$service_repo    = new ServiceRepository( $connection, $resolved_config, $utc_guard );
		$assignment_repo = new ServiceDoctorAssignmentRepository( $connection, $resolved_config, $utc_guard );
		$settings_repo   = new SchedulingSettingsRepository( $connection, $resolved_config, $utc_guard );
		$slot_repo       = new DoctorSlotRepository( $connection, $resolved_config, $utc_guard );
		$hold_repo       = new SlotHoldRepository( $connection, $resolved_config, $utc_guard );
		$context_repo    = new HoldContextRepository( $connection, $resolved_config, $utc_guard );
		$draft_repo      = new CalendarDraftRepository( $connection, $resolved_config, $utc_guard );
		$tombstone_repo  = new BookedTombstoneRepository( $connection, $resolved_config, $utc_guard );
		$terms_repo      = new BookingTermsRepository( $connection, $resolved_config, $utc_guard );

		$didar_settings_repo = new DidarSettingsRepository( $connection, $resolved_config, $utc_guard );
		$didar_field_repo    = new DidarFieldMapRepository( $connection, $resolved_config, $utc_guard );
		$didar_settings      = new DidarSettingsService(
			$didar_settings_repo,
			$secret_cipher ?? new DidarSecretCipher(),
			$transactions,
			$capability_guard
		);
		$didar_field_maps    = new DidarFieldMapService(
			$didar_field_repo,
			$transactions,
			$capability_guard
		);
		$readiness_eval      = new IntegrationReadinessEvaluator(
			$didar_settings,
			$didar_field_repo,
			$capability_guard
		);
		$mapping_checker     = new DidarExtraFieldMappingChecker( $didar_field_repo );
		$booking_terms       = new BookingTermsService(
			$terms_repo,
			$transactions,
			$capability_guard
		);

		$this->utc_guard                      = $utc_guard;
		$this->config                         = $resolved_config;
		$this->timezone_authority             = $timezone_authority;
		$this->maintenance_store              = $resolved_maintenance;
		$this->doctor_repository              = $doctor_repo;
		$this->service_repository             = $service_repo;
		$this->scheduling_settings_repository = $settings_repo;
		$this->booking_terms                  = $booking_terms;
		$this->didar_settings                 = $didar_settings;
		$this->didar_field_map_repository     = $didar_field_repo;
		$this->didar_field_maps               = $didar_field_maps;
		$this->readiness_evaluator            = $readiness_eval;
		$this->extra_field_mapping_checker    = $mapping_checker;

		$this->invalidator = new AdministrativeSlotInvalidator(
			$slot_repo,
			$hold_repo,
			$transactions,
			$doctor_repo
		);

		$this->catalog_hook = new CatalogSlotInvalidationHook(
			$assignment_repo,
			$doctor_repo,
			$slot_repo,
			$this->invalidator,
			$current_user_id_provider
		);

		$this->scheduling_settings = new SchedulingSettingsService(
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$this->invalidator,
			$transactions,
			$capability_guard,
			$timezone_authority,
			$current_user_id_provider
		);

		$this->doctor_calendar = new DoctorCalendarService(
			$connection,
			$doctor_repo,
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$this->invalidator,
			$transactions,
			$capability_guard,
			$timezone_authority,
			$current_user_id_provider,
			$utc_now_provider,
			$draft_repo
		);

		$this->calendar_drafts = new CalendarDraftService(
			$connection,
			$draft_repo,
			$this->doctor_calendar,
			$settings_repo,
			$transactions,
			$capability_guard,
			$timezone_authority,
			$current_user_id_provider,
			$utc_now_provider
		);

		$this->timezone_migration = new TimezoneMigrationService(
			$connection,
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$draft_repo,
			$this->invalidator,
			$transactions,
			$capability_guard,
			$timezone_authority,
			$resolved_maintenance,
			$current_user_id_provider,
			$utc_now_provider
		);

		$this->doctors = new DoctorService(
			$doctor_repo,
			$slot_repo,
			$transactions,
			$capability_guard,
			$this->catalog_hook,
			$current_user_id_provider
		);

		$this->services = new ServiceDomainService(
			$service_repo,
			$transactions,
			$capability_guard,
			$mapping_checker,
			$this->catalog_hook
		);

		$this->assignments = new ServiceDoctorAssignmentService(
			$assignment_repo,
			$service_repo,
			$doctor_repo,
			$transactions,
			$capability_guard,
			$this->catalog_hook,
			$current_user_id_provider
		);

		$this->catalog_impact = new CatalogImpactService(
			$this->doctors,
			$this->services,
			$this->assignments,
			$doctor_repo,
			$service_repo,
			$assignment_repo,
			$slot_repo,
			$hold_repo,
			$tombstone_repo,
			$capability_guard,
			$this->catalog_hook
		);

		$this->public_availability = new PublicAvailabilityService(
			$connection,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$readiness_eval,
			$timezone_authority,
			$resolved_maintenance,
			$utc_now_provider
		);

		$this->slot_holds = new SlotHoldService(
			$connection,
			$transactions,
			$context_repo,
			$slot_repo,
			$hold_repo,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$readiness_eval,
			$timezone_authority,
			$resolved_maintenance,
			$utc_now_provider
		);

		$this->booking_commits = new BookingCommitService(
			$connection,
			$transactions,
			$context_repo,
			$slot_repo,
			$hold_repo,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$readiness_eval,
			$timezone_authority,
			$resolved_maintenance,
			$utc_now_provider
		);

		$this->cleanup_and_recovery = new BookingCleanupAndRecoveryService(
			$connection,
			$transactions,
			$slot_repo,
			$hold_repo,
			$context_repo,
			$draft_repo,
			$tombstone_repo,
			$settings_repo,
			$timezone_authority,
			$incident_logger,
			$utc_guard,
			$utc_now_provider
		);

		$this->needs_review_incidents = new NeedsReviewIncidentService(
			$connection,
			$transactions,
			$slot_repo,
			$doctor_repo,
			$settings_repo,
			$capability_guard,
			$timezone_authority,
			$incident_logger,
			$current_user_id_provider,
			$utc_now_provider
		);
	}

	/**
	 * Returns shared administrative slot invalidator.
	 *
	 * @return AdministrativeSlotInvalidator
	 */
	public function invalidator(): AdministrativeSlotInvalidator {
		return $this->invalidator;
	}

	/**
	 * Returns shared catalog invalidation hook.
	 *
	 * @return CatalogSlotInvalidationHook
	 */
	public function catalog_hook(): CatalogSlotInvalidationHook {
		return $this->catalog_hook;
	}

	/**
	 * Returns global scheduling settings service.
	 *
	 * @return SchedulingSettingsService
	 */
	public function scheduling_settings(): SchedulingSettingsService {
		return $this->scheduling_settings;
	}

	/**
	 * Returns doctor calendar load/save service.
	 *
	 * @return DoctorCalendarService
	 */
	public function doctor_calendar(): DoctorCalendarService {
		return $this->doctor_calendar;
	}

	/**
	 * Returns calendar draft service.
	 *
	 * @return CalendarDraftService
	 */
	public function calendar_drafts(): CalendarDraftService {
		return $this->calendar_drafts;
	}

	/**
	 * Returns controlled timezone migration service.
	 *
	 * @return TimezoneMigrationService
	 */
	public function timezone_migration(): TimezoneMigrationService {
		return $this->timezone_migration;
	}

	/**
	 * Returns wired doctors domain service.
	 *
	 * @return DoctorService
	 */
	public function doctors(): DoctorService {
		return $this->doctors;
	}

	/**
	 * Returns wired services domain service.
	 *
	 * @return ServiceDomainService
	 */
	public function services(): ServiceDomainService {
		return $this->services;
	}

	/**
	 * Returns wired service-doctor assignment service.
	 *
	 * @return ServiceDoctorAssignmentService
	 */
	public function assignments(): ServiceDoctorAssignmentService {
		return $this->assignments;
	}

	/**
	 * Returns catalog impact preview/confirmation service.
	 *
	 * @return CatalogImpactService
	 */
	public function catalog_impact(): CatalogImpactService {
		return $this->catalog_impact;
	}

	/**
	 * Returns local public availability service.
	 *
	 * @return PublicAvailabilityService
	 */
	public function public_availability(): PublicAvailabilityService {
		return $this->public_availability;
	}

	/**
	 * Returns atomic slot hold acquire/reuse/replace/release service.
	 *
	 * @return SlotHoldService
	 */
	public function slot_holds(): SlotHoldService {
		return $this->slot_holds;
	}

	/**
	 * Returns atomic booking commit lease and local outcome service.
	 *
	 * @return BookingCommitService
	 */
	public function booking_commits(): BookingCommitService {
		return $this->booking_commits;
	}

	/**
	 * Returns bounded cleanup and commit-lease recovery service.
	 *
	 * @return BookingCleanupAndRecoveryService
	 */
	public function cleanup_and_recovery(): BookingCleanupAndRecoveryService {
		return $this->cleanup_and_recovery;
	}

	/**
	 * Returns restricted administrator needs-review incident finalization and diagnostics service.
	 *
	 * @return NeedsReviewIncidentService
	 */
	public function needs_review_incidents(): NeedsReviewIncidentService {
		return $this->needs_review_incidents;
	}

	/**
	 * Returns shared UTC database session guard.
	 *
	 * @return UtcSessionGuard
	 */
	public function utc_guard(): UtcSessionGuard {
		return $this->utc_guard;
	}

	/**
	 * Returns shared non-secret plugin configuration.
	 *
	 * @return NonSecretConfig
	 */
	public function config(): NonSecretConfig {
		return $this->config;
	}

	/**
	 * Returns authoritative WordPress timezone guard.
	 *
	 * @return TimezoneAuthority
	 */
	public function timezone_authority(): TimezoneAuthority {
		return $this->timezone_authority;
	}

	/**
	 * Returns scheduling maintenance mode store.
	 *
	 * @return SchedulingMaintenanceStore
	 */
	public function maintenance_store(): SchedulingMaintenanceStore {
		return $this->maintenance_store;
	}

	/**
	 * Returns doctor repository.
	 *
	 * @return DoctorRepository
	 */
	public function doctor_repository(): DoctorRepository {
		return $this->doctor_repository;
	}

	/**
	 * Returns service repository.
	 *
	 * @return ServiceRepository
	 */
	public function service_repository(): ServiceRepository {
		return $this->service_repository;
	}

	/**
	 * Returns global scheduling settings repository.
	 *
	 * @return SchedulingSettingsRepository
	 */
	public function scheduling_settings_repository(): SchedulingSettingsRepository {
		return $this->scheduling_settings_repository;
	}

	/**
	 * Returns localized plain-text booking terms service.
	 *
	 * @return BookingTermsService
	 */
	public function booking_terms(): BookingTermsService {
		return $this->booking_terms;
	}

	/**
	 * Returns restricted Didar settings domain service.
	 *
	 * @return DidarSettingsService
	 */
	public function didar_settings(): DidarSettingsService {
		return $this->didar_settings;
	}

	/**
	 * Returns Didar field-map repository.
	 *
	 * @return DidarFieldMapRepository
	 */
	public function didar_field_map_repository(): DidarFieldMapRepository {
		return $this->didar_field_map_repository;
	}

	/**
	 * Returns Didar field-map review and seeding service.
	 *
	 * @return DidarFieldMapService
	 */
	public function didar_field_maps(): DidarFieldMapService {
		return $this->didar_field_maps;
	}

	/**
	 * Returns local Didar integration readiness evaluator.
	 *
	 * @return IntegrationReadinessEvaluator
	 */
	public function readiness_evaluator(): IntegrationReadinessEvaluator {
		return $this->readiness_evaluator;
	}

	/**
	 * Returns Didar extra-field mapping gate checker.
	 *
	 * @return DidarExtraFieldMappingChecker
	 */
	public function extra_field_mapping_checker(): DidarExtraFieldMappingChecker {
		return $this->extra_field_mapping_checker;
	}
}
