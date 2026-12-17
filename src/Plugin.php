<?php
/**
 * Main plugin kernel wiring bootstrap, lifecycle, hooks, capability guards, routes, and assets.
 *
 * @package MahanClinic\Booking
 */

declare( strict_types=1 );

namespace MahanClinic\Booking;

use MahanClinic\Booking\Admin\AdminCalendarAndIncidentRoutes;
use MahanClinic\Booking\Admin\AdminCatalogSettingsRoutes;
use MahanClinic\Booking\Admin\AdminSettingsPage;
use MahanClinic\Booking\Admin\Controller\AdminAssignmentsController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminDidarController;
use MahanClinic\Booking\Admin\Controller\AdminDoctorsController;
use MahanClinic\Booking\Admin\Controller\AdminMaintenanceController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Admin\Controller\AdminSchedulingController;
use MahanClinic\Booking\Admin\Controller\AdminServicesController;
use MahanClinic\Booking\Admin\Controller\AdminTermsController;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCleanupMaintenanceJob;
use MahanClinic\Booking\Booking\Slots\CommitRecoveryMaintenanceJob;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\Http\HttpDidarAdapter;
use MahanClinic\Booking\Didar\Http\WpDidarHttpClient;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\HttpsGuard;
use MahanClinic\Booking\Http\OriginGuard;
use MahanClinic\Booking\Http\RateLimiter;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Http\WpTransientChallengeStore;
use MahanClinic\Booking\Http\WpTransientRateLimitStore;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\IncidentPurgeMaintenanceJob;
use MahanClinic\Booking\Logging\WpOptionIncidentStore;
use MahanClinic\Booking\PublicApi\BookingShortcode;
use MahanClinic\Booking\PublicApi\Controller\PublicBookingsController;
use MahanClinic\Booking\PublicApi\Controller\PublicCaptchaController;
use MahanClinic\Booking\PublicApi\Controller\PublicCatalogAndSlotsController;
use MahanClinic\Booking\PublicApi\Controller\PublicHoldsController;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\PublicBookingRoutes;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\Schema\SchemaInstallCheck;
use MahanClinic\Booking\Support\Database\Schema\SchemaIntrospector;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\Database\WpdbDatabaseConnection;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobInterface;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceOperationsService;
use MahanClinic\Booking\Support\Maintenance\MaintenanceRunResult;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use Throwable;

/**
 * Safe plugin bootstrap and lifecycle shell with zero side effects on ordinary requests.
 */
final class Plugin {

	/**
	 * Plugin semantic version.
	 *
	 * @var string
	 */
	public const VERSION = '0.1.0';

	/**
	 * Plugin text domain.
	 *
	 * @var string
	 */
	public const TEXT_DOMAIN = 'mahan-clinic-booking';

	/**
	 * Absolute path to the main plugin file.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Absolute path to the plugin root directory.
	 *
	 * @var string
	 */
	private string $plugin_dir;

	/**
	 * Plugin root URL.
	 *
	 * @var string
	 */
	private string $plugin_url;

	/**
	 * Lifecycle manager.
	 *
	 * @var LifecycleManager
	 */
	private LifecycleManager $lifecycle;

	/**
	 * Hook registry.
	 *
	 * @var HookRegistry
	 */
	private HookRegistry $hooks;

	/**
	 * Capability guard.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Route registry.
	 *
	 * @var RouteRegistry
	 */
	private RouteRegistry $routes;

	/**
	 * Asset registration skeleton.
	 *
	 * @var AssetRegistry
	 */
	private AssetRegistry $assets;

	/**
	 * Restricted settings/admin UI shell.
	 *
	 * @var AdminSettingsPage
	 */
	private AdminSettingsPage $admin_settings_page;

	/**
	 * Public [mahan_clinic_booking] shortcode renderer.
	 *
	 * @var BookingShortcode
	 */
	private BookingShortcode $booking_shortcode;

	/**
	 * Scheduled maintenance job registry.
	 *
	 * @var MaintenanceJobRegistry
	 */
	private MaintenanceJobRegistry $maintenance_registry;

	/**
	 * Scheduled/manual maintenance operations coordinator.
	 *
	 * @var MaintenanceOperationsService
	 */
	private MaintenanceOperationsService $maintenance_operations;

	/**
	 * Lazily created booking cleanup & recovery service.
	 *
	 * @var BookingCleanupAndRecoveryService|null
	 */
	private ?BookingCleanupAndRecoveryService $cleanup_recovery_service = null;

	/**
	 * Lazily created redacted incident logger.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $runtime_incident_logger = null;

	/**
	 * Lazily composed WordPress runtime services container.
	 *
	 * @var array<string, object>|null
	 */
	private ?array $runtime_services = null;

	/**
	 * Active lifecycle predicate callback.
	 *
	 * @var callable
	 */
	private $active_check;

	/**
	 * Whether WordPress lifecycle activation/deactivation hooks have been attached.
	 *
	 * @var bool
	 */
	private bool $lifecycle_hooks_registered = false;

	/**
	 * Constructor.
	 *
	 * @param string                     $plugin_file          Absolute path to main plugin entry file.
	 * @param string|null                $plugin_url           Optional plugin URL override.
	 * @param InstallCheckInterface|null $install_checker      Optional versioned install check override.
	 * @param callable|null              $reactivation_handler Optional reactivation recovery callback override.
	 */
	public function __construct(
		string $plugin_file,
		?string $plugin_url = null,
		?InstallCheckInterface $install_checker = null,
		?callable $reactivation_handler = null
	) {
		$this->plugin_file = $plugin_file;
		$this->plugin_dir  = rtrim( str_replace( '\\', '/', dirname( $plugin_file ) ), '/' );
		$this->plugin_url  = null !== $plugin_url
			? rtrim( $plugin_url, '/' )
			: ( function_exists( 'plugin_dir_url' ) ? rtrim( plugin_dir_url( $plugin_file ), '/' ) : '' );

		$this->hooks            = new HookRegistry();
		$this->capability_guard = new CapabilityGuard();
		$checker                = $install_checker ?? new VersionedInstallChecker(
			null,
			[
				$this->build_schema_and_field_map_install_check(),
			]
		);
		$recovery_callback      = $reactivation_handler ?? function (): void {
			$this->run_default_reactivation_recovery();
		};

		$active_check       = function (): bool {
			return $this->lifecycle->is_active();
		};
		$this->active_check = $active_check;

		$runtime_incident_logger = function (): ?IncidentLogger {
			return $this->resolve_runtime_incident_logger();
		};

		$this->maintenance_registry   = $this->build_maintenance_registry( $active_check, $runtime_incident_logger );
		$this->maintenance_operations = new MaintenanceOperationsService(
			$this->maintenance_registry,
			$this->capability_guard,
			$this->resolve_runtime_incident_logger()
		);
		$this->lifecycle              = new LifecycleManager( $checker, $this->hooks, $recovery_callback, $this->maintenance_registry );

		$this->routes              = new RouteRegistry(
			$this->capability_guard,
			$active_check,
			function ( RouteRegistry $routes ): bool {
				return $this->register_runtime_routes( $routes );
			}
		);
		$this->assets              = new AssetRegistry(
			$this->plugin_dir,
			$this->plugin_url,
			self::VERSION,
			$active_check
		);
		$this->admin_settings_page = new AdminSettingsPage( $this->capability_guard, $this->assets );
		$this->booking_shortcode   = new BookingShortcode(
			$this->assets,
			$active_check,
			null,
			function (): ?PublicReadinessGate {
				if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
					return null;
				}

				$services = $this->runtime_services();

				return $services['readiness_gate'] instanceof PublicReadinessGate
					? $services['readiness_gate']
					: null;
			},
			function (): void {
				$this->ensure_runtime_utc_session();
			}
		);

		$this->define_hooks();
	}

	/**
	 * Attaches WordPress runtime hooks and activation/deactivation hooks without DB writes or side effects.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_lifecycle_hooks();
		$this->hooks->register();
	}

	/**
	 * WordPress activation hook handler delegating strictly to versioned install checks.
	 *
	 * @return void
	 * @throws InstallationException When activation checks fail outside WordPress wp_die() context.
	 */
	public function handle_activation(): void {
		try {
			$this->lifecycle->activate();
		} catch ( InstallationException $exception ) {
			if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
				deactivate_plugins( plugin_basename( $this->plugin_file ) );
			}

			if ( function_exists( 'wp_die' ) ) {
				$message = function_exists( 'esc_html' )
					? esc_html( $exception->getMessage() )
					: htmlspecialchars( $exception->getMessage(), ENT_QUOTES, 'UTF-8' );
				$title   = function_exists( 'esc_html' )
					? esc_html__( 'Plugin Activation Failed', 'mahan-clinic-booking' )
					: 'Plugin Activation Failed';

				wp_die(
					$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $message is escaped above.
					$title, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $title is escaped above.
					[ 'back_link' => true ]
				);
			}

			throw $exception;
		}
	}

	/**
	 * WordPress deactivation hook handler stopping routes while preserving all scheduling data.
	 *
	 * @return void
	 */
	public function handle_deactivation(): void {
		$this->lifecycle->deactivate();
	}

	/**
	 * Loads plugin translations on init when active.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		if ( ! $this->lifecycle->is_active() || ! function_exists( 'load_plugin_textdomain' ) || ! function_exists( 'plugin_basename' ) ) {
			return;
		}

		load_plugin_textdomain(
			self::TEXT_DOMAIN,
			false,
			dirname( plugin_basename( $this->plugin_file ) ) . '/languages'
		);
	}

	/**
	 * Returns the lifecycle manager.
	 *
	 * @return LifecycleManager
	 */
	public function lifecycle(): LifecycleManager {
		return $this->lifecycle;
	}

	/**
	 * Returns the hook registry.
	 *
	 * @return HookRegistry
	 */
	public function hooks(): HookRegistry {
		return $this->hooks;
	}

	/**
	 * Returns the capability guard.
	 *
	 * @return CapabilityGuard
	 */
	public function capability_guard(): CapabilityGuard {
		return $this->capability_guard;
	}

	/**
	 * Returns the REST route registry.
	 *
	 * @return RouteRegistry
	 */
	public function routes(): RouteRegistry {
		return $this->routes;
	}

	/**
	 * Returns the asset registration skeleton.
	 *
	 * @return AssetRegistry
	 */
	public function assets(): AssetRegistry {
		return $this->assets;
	}

	/**
	 * Returns the public [mahan_clinic_booking] shortcode handler.
	 *
	 * @return BookingShortcode
	 */
	public function booking_shortcode(): BookingShortcode {
		return $this->booking_shortcode;
	}

	/**
	 * Returns the scheduled maintenance job registry.
	 *
	 * @return MaintenanceJobRegistry
	 */
	public function maintenance_registry(): MaintenanceJobRegistry {
		return $this->maintenance_registry;
	}

	/**
	 * Returns the operational maintenance service for safe manual trigger and diagnostics.
	 *
	 * @return MaintenanceOperationsService
	 */
	public function maintenance_operations(): MaintenanceOperationsService {
		return $this->maintenance_operations;
	}

	/**
	 * Lazily composes and caches WordPress runtime services on demand without querying DB during plugin construction.
	 *
	 * @return array<string, object>
	 * @throws InstallationException When WordPress $wpdb is unavailable.
	 */
	public function runtime_services(): array {
		if ( null !== $this->runtime_services ) {
			return $this->runtime_services;
		}

		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			throw new InstallationException( 'WordPress database connection is unavailable for booking runtime services.' );
		}

		$wpdb              = $GLOBALS['wpdb'];
		$connection        = new WpdbDatabaseConnection( $wpdb );
		$prefix            = ( property_exists( $wpdb, 'prefix' ) && is_string( $wpdb->prefix ) ) ? $wpdb->prefix : null;
		$config            = new NonSecretConfig( null, null, $prefix );
		$maintenance_store = new SchedulingMaintenanceStore();
		$incident_logger   = $this->resolve_runtime_incident_logger();
		$user_id_provider  = static function (): int {
			return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		};

		$domain = new BookingDomainServices(
			$connection,
			$this->capability_guard,
			$config,
			null,
			$maintenance_store,
			$user_id_provider,
			null,
			$incident_logger
		);

		$timezone_authority          = $domain->timezone_authority();
		$booking_terms               = $domain->booking_terms();
		$didar_settings              = $domain->didar_settings();
		$didar_field_maps            = $domain->didar_field_maps();
		$readiness_evaluator         = $domain->readiness_evaluator();
		$extra_field_mapping_checker = $domain->extra_field_mapping_checker();

		$rate_limit_store     = new WpTransientRateLimitStore();
		$challenge_store      = new WpTransientChallengeStore();
		$captcha_binding      = new SingleUseCaptchaBinding( $challenge_store );
		$captcha_service      = new ArithmeticCaptchaService( $captcha_binding );
		$form_context_manager = new FormContextManager();
		$https_guard          = new HttpsGuard();
		$origin_guard         = new OriginGuard();
		$rate_limiter         = new RateLimiter( $rate_limit_store );
		$utc_guard            = $domain->utc_guard();
		$session_initializer  = static function () use ( $utc_guard, $connection ): void {
			$utc_guard->ensure_utc_session( $connection );
		};
		$security_middleware  = new RequestSecurityMiddleware(
			$this->capability_guard,
			$https_guard,
			$origin_guard,
			$form_context_manager,
			$rate_limiter,
			$captcha_binding,
			$this->active_check,
			$session_initializer
		);

		$didar_http_client   = new WpDidarHttpClient();
		$didar_adapter       = new HttpDidarAdapter( $didar_settings, $didar_http_client, $config, $incident_logger );
		$person_resolver     = new PersonResolutionService( $didar_adapter );
		$deal_mapper         = new DealPayloadMapper(
			$readiness_evaluator,
			$didar_settings,
			$timezone_authority,
			$domain->didar_field_map_repository()
		);
		$details_validator   = new PublicBookingDetailsValidator(
			$captcha_service,
			$extra_field_mapping_checker,
			$booking_terms
		);
		$booking_application = new BookingApplicationService(
			$readiness_evaluator,
			$domain->doctor_repository(),
			$domain->service_repository(),
			$details_validator,
			$domain->booking_commits(),
			$person_resolver,
			$deal_mapper,
			$didar_adapter,
			$incident_logger
		);
		$readiness_gate      = new PublicReadinessGate(
			$readiness_evaluator,
			$domain->scheduling_settings_repository(),
			$maintenance_store,
			$timezone_authority
		);

		$this->runtime_services = [
			'connection'                  => $connection,
			'config'                      => $config,
			'timezone_authority'          => $timezone_authority,
			'maintenance_store'           => $maintenance_store,
			'incident_logger'             => $incident_logger,
			'domain'                      => $domain,
			'booking_terms'               => $booking_terms,
			'didar_settings'              => $didar_settings,
			'didar_field_maps'            => $didar_field_maps,
			'readiness_evaluator'         => $readiness_evaluator,
			'extra_field_mapping_checker' => $extra_field_mapping_checker,
			'rate_limit_store'            => $rate_limit_store,
			'challenge_store'             => $challenge_store,
			'captcha_binding'             => $captcha_binding,
			'captcha_service'             => $captcha_service,
			'form_context_manager'        => $form_context_manager,
			'https_guard'                 => $https_guard,
			'origin_guard'                => $origin_guard,
			'rate_limiter'                => $rate_limiter,
			'security_middleware'         => $security_middleware,
			'didar_http_client'           => $didar_http_client,
			'didar_adapter'               => $didar_adapter,
			'person_resolver'             => $person_resolver,
			'deal_mapper'                 => $deal_mapper,
			'details_validator'           => $details_validator,
			'booking_application'         => $booking_application,
			'readiness_gate'              => $readiness_gate,
		];

		return $this->runtime_services;
	}

	/**
	 * Lazily registers all admin and public REST routes onto RouteRegistry when $wpdb is present.
	 *
	 * @param RouteRegistry $routes Target plugin route registry.
	 * @return bool True when routes were attached; false when deferred due to unavailable $wpdb.
	 */
	private function register_runtime_routes( RouteRegistry $routes ): bool {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return false;
		}

		$services = $this->runtime_services();
		$domain   = $services['domain'];
		$security = $services['security_middleware'];

		( new AdminCatalogSettingsRoutes(
			$security,
			new AdminDoctorsController(
				$security,
				$domain->doctors(),
				$domain->catalog_impact()
			),
			new AdminServicesController(
				$security,
				$domain->services(),
				$domain->catalog_impact(),
				$domain->didar_field_maps(),
				$domain->extra_field_mapping_checker()
			),
			new AdminAssignmentsController(
				$security,
				$domain->assignments(),
				$domain->catalog_impact(),
				$domain->extra_field_mapping_checker()
			),
			new AdminTermsController(
				$security,
				$domain->booking_terms()
			),
			new AdminDidarController(
				$security,
				$domain->didar_settings(),
				$domain->readiness_evaluator(),
				$domain->didar_field_maps()
			),
			new AdminSchedulingController(
				$security,
				$domain->scheduling_settings(),
				$domain->timezone_migration()
			)
		) )->register_routes( $routes );

		( new AdminCalendarAndIncidentRoutes(
			$security,
			new AdminCalendarController(
				$security,
				$domain->doctor_calendar()
			),
			new AdminCalendarDraftsController(
				$security,
				$domain->calendar_drafts()
			),
			new AdminNeedsReviewController(
				$security,
				$domain->needs_review_incidents()
			),
			new AdminMaintenanceController(
				$security,
				$this->maintenance_operations
			)
		) )->register_routes( $routes );

		( new PublicBookingRoutes(
			$security,
			new PublicCatalogAndSlotsController(
				$security,
				$services['readiness_gate'],
				$domain->services(),
				$domain->assignments(),
				$services['booking_terms'],
				$domain->public_availability(),
				$services['form_context_manager']
			),
			new PublicHoldsController(
				$security,
				$services['readiness_gate'],
				$domain->slot_holds()
			),
			new PublicCaptchaController(
				$security,
				$services['readiness_gate'],
				$services['captcha_service']
			),
			null,
			null,
			null,
			new PublicBookingsController(
				$security,
				$services['readiness_gate'],
				$services['booking_application']
			)
		) )->register_routes( $routes );

		return true;
	}

	/**
	 * Executes bounded commit-lease recovery and expiry cleanup on activation/reactivation before publishing routes/availability.
	 *
	 * Skips safely when $wpdb is unavailable or custom scheduling tables have not yet been installed.
	 *
	 * @return void
	 * @throws InstallationException When recovery fails against an installed schema.
	 */
	public function run_default_reactivation_recovery(): void {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return;
		}

		try {
			$conn         = new WpdbDatabaseConnection( $GLOBALS['wpdb'] );
			$config       = new NonSecretConfig();
			$introspector = new SchemaIntrospector( $conn );
			$existing     = $introspector->list_plugin_tables_metadata( $config );

			$required_tables = [
				'mc_doctor_slots',
				'mc_slot_holds',
				'mc_hold_contexts',
				'mc_calendar_drafts',
				'mc_booked_tombstones',
				'mc_scheduling_settings',
			];

			foreach ( $required_tables as $suffix ) {
				if ( ! isset( $existing[ $suffix ] ) ) {
					return;
				}
			}

			$utc_guard    = new UtcSessionGuard();
			$transactions = new TransactionRunner( $conn, $utc_guard );
			$logger       = function_exists( 'get_option' ) && function_exists( 'update_option' )
				? new IncidentLogger( new WpOptionIncidentStore() )
				: null;

			$service = new BookingCleanupAndRecoveryService(
				$conn,
				$transactions,
				new DoctorSlotRepository( $conn, $config, $utc_guard ),
				new SlotHoldRepository( $conn, $config, $utc_guard ),
				new HoldContextRepository( $conn, $config, $utc_guard ),
				new CalendarDraftRepository( $conn, $config, $utc_guard ),
				new BookedTombstoneRepository( $conn, $config, $utc_guard ),
				new SchedulingSettingsRepository( $conn, $config, $utc_guard ),
				new TimezoneAuthority( $config ),
				$logger,
				$utc_guard
			);

			$service->run_reactivation_recovery();
		} catch ( Throwable $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static safe message; escaped at WP boundary.
			throw new InstallationException(
				'Mahan Clinic Booking could not complete reactivation commit recovery safely.',
				0,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Populates runtime action hooks without attaching them until register() runs.
	 *
	 * @return void
	 */
	private function define_hooks(): void {
		$this->hooks->add_action( 'init', [ $this, 'load_textdomain' ] );
		$this->hooks->add_action( 'init', [ $this->booking_shortcode, 'register_shortcode' ] );
		$this->hooks->add_action( 'rest_api_init', [ $this->routes, 'register_routes' ] );
		$this->hooks->add_action( 'wp_enqueue_scripts', [ $this->assets, 'register_public_assets' ] );
		$this->hooks->add_action( 'admin_enqueue_scripts', [ $this->assets, 'register_admin_assets' ] );
		$this->hooks->add_action( 'admin_menu', [ $this->admin_settings_page, 'register_menu' ] );
		$this->hooks->add_action( 'admin_enqueue_scripts', [ $this->admin_settings_page, 'enqueue_assets' ] );
		$this->maintenance_operations->register_cron_hooks( $this->hooks );
	}

	/**
	 * Builds MaintenanceJobRegistry with lazy wrappers executing zero DB queries on ordinary requests.
	 *
	 * @param callable $active_check            Lifecycle active check.
	 * @param callable $runtime_incident_logger Lazy incident logger resolver.
	 * @return MaintenanceJobRegistry
	 */
	private function build_maintenance_registry( callable $active_check, callable $runtime_incident_logger ): MaintenanceJobRegistry {
		$registry = new MaintenanceJobRegistry( $active_check, $runtime_incident_logger() );

		$resolve_service = function (): BookingCleanupAndRecoveryService {
			return $this->resolve_cleanup_recovery_service();
		};

		$registry->register_job(
			new class( $resolve_service ) implements MaintenanceJobInterface {
				/**
				 * Lazy service resolver.
				 *
				 * @var callable
				 */
				private $resolver;

				/**
				 * Constructor.
				 *
				 * @param callable $resolver Returns BookingCleanupAndRecoveryService.
				 */
				public function __construct( callable $resolver ) {
					$this->resolver = $resolver;
				}

				/**
				 * Returns hook name.
				 *
				 * @return string
				 */
				public function hook_name(): string {
					return MaintenanceJobRegistry::HOOK_CLEANUP;
				}

				/**
				 * Returns cron schedule key.
				 *
				 * @return string
				 */
				public function schedule_name(): string {
					return 'mc_five_minutes';
				}

				/**
				 * Returns interval seconds.
				 *
				 * @return int
				 */
				public function interval_seconds(): int {
					return 300;
				}

				/**
				 * Returns schedule display name.
				 *
				 * @return string
				 */
				public function schedule_display_name(): string {
					return 'Every 5 Minutes';
				}

				/**
				 * Returns bounded batch limit.
				 *
				 * @return int
				 */
				public function batch_limit(): int {
					return MaintenanceJobRegistry::DEFAULT_BATCH_LIMIT;
				}

				/**
				 * Executes bounded cleanup pass.
				 *
				 * @param int $batch_limit Batch limit.
				 * @return MaintenanceRunResult
				 */
				public function run( int $batch_limit ): MaintenanceRunResult {
					$job = new BookingCleanupMaintenanceJob( ( $this->resolver )(), $this->batch_limit() );

					return $job->run( $batch_limit );
				}
			}
		);

		$registry->register_job(
			new class( $resolve_service ) implements MaintenanceJobInterface {
				/**
				 * Lazy service resolver.
				 *
				 * @var callable
				 */
				private $resolver;

				/**
				 * Constructor.
				 *
				 * @param callable $resolver Returns BookingCleanupAndRecoveryService.
				 */
				public function __construct( callable $resolver ) {
					$this->resolver = $resolver;
				}

				/**
				 * Returns hook name.
				 *
				 * @return string
				 */
				public function hook_name(): string {
					return MaintenanceJobRegistry::HOOK_RECOVERY;
				}

				/**
				 * Returns cron schedule key.
				 *
				 * @return string
				 */
				public function schedule_name(): string {
					return 'mc_two_minutes';
				}

				/**
				 * Returns interval seconds.
				 *
				 * @return int
				 */
				public function interval_seconds(): int {
					return 120;
				}

				/**
				 * Returns schedule display name.
				 *
				 * @return string
				 */
				public function schedule_display_name(): string {
					return 'Every 2 Minutes';
				}

				/**
				 * Returns bounded batch limit.
				 *
				 * @return int
				 */
				public function batch_limit(): int {
					return MaintenanceJobRegistry::DEFAULT_BATCH_LIMIT;
				}

				/**
				 * Executes bounded commit recovery pass.
				 *
				 * @param int $batch_limit Batch limit.
				 * @return MaintenanceRunResult
				 */
				public function run( int $batch_limit ): MaintenanceRunResult {
					$job = new CommitRecoveryMaintenanceJob( ( $this->resolver )(), $this->batch_limit() );

					return $job->run( $batch_limit );
				}
			}
		);

		$incident_logger = $runtime_incident_logger();
		if ( null !== $incident_logger ) {
			$registry->register_job( new IncidentPurgeMaintenanceJob( $incident_logger ) );
		}

		return $registry;
	}

	/**
	 * Establishes and verifies UTC (+00:00) on the active runtime database connection before repository queries run.
	 *
	 * @return void
	 */
	private function ensure_runtime_utc_session(): void {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return;
		}

		$services = $this->runtime_services();
		$domain   = $services['domain'] ?? null;
		$conn     = $services['connection'] ?? null;

		if ( $domain instanceof BookingDomainServices && $conn instanceof DatabaseConnectionInterface ) {
			$domain->utc_guard()->ensure_utc_session( $conn );
		}
	}

	/**
	 * Lazily instantiates BookingCleanupAndRecoveryService from active global $wpdb when cron/recovery runs.
	 *
	 * @return BookingCleanupAndRecoveryService
	 * @throws InstallationException When $wpdb is unavailable.
	 */
	private function resolve_cleanup_recovery_service(): BookingCleanupAndRecoveryService {
		if ( null !== $this->cleanup_recovery_service ) {
			return $this->cleanup_recovery_service;
		}

		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			throw new InstallationException( 'WordPress database connection is unavailable for booking maintenance.' );
		}

		$conn      = new WpdbDatabaseConnection( $GLOBALS['wpdb'] );
		$config    = new NonSecretConfig();
		$utc_guard = new UtcSessionGuard();

		$this->cleanup_recovery_service = new BookingCleanupAndRecoveryService(
			$conn,
			new TransactionRunner( $conn, $utc_guard ),
			new DoctorSlotRepository( $conn, $config, $utc_guard ),
			new SlotHoldRepository( $conn, $config, $utc_guard ),
			new HoldContextRepository( $conn, $config, $utc_guard ),
			new CalendarDraftRepository( $conn, $config, $utc_guard ),
			new BookedTombstoneRepository( $conn, $config, $utc_guard ),
			new SchedulingSettingsRepository( $conn, $config, $utc_guard ),
			new TimezoneAuthority( $config ),
			$this->resolve_runtime_incident_logger(),
			$utc_guard
		);

		return $this->cleanup_recovery_service;
	}

	/**
	 * Resolves WordPress-option-backed IncidentLogger cleanly without reading options during construction.
	 *
	 * @return IncidentLogger
	 */
	private function resolve_runtime_incident_logger(): IncidentLogger {
		if ( null !== $this->runtime_incident_logger ) {
			return $this->runtime_incident_logger;
		}

		$this->runtime_incident_logger = new IncidentLogger( new WpOptionIncidentStore() );

		return $this->runtime_incident_logger;
	}

	/**
	 * Registers WordPress activation and deactivation callbacks once.
	 *
	 * @return void
	 */
	private function register_lifecycle_hooks(): void {
		if ( $this->lifecycle_hooks_registered ) {
			return;
		}

		if ( function_exists( 'register_activation_hook' ) ) {
			register_activation_hook( $this->plugin_file, [ $this, 'handle_activation' ] );
		}

		if ( function_exists( 'register_deactivation_hook' ) ) {
			register_deactivation_hook( $this->plugin_file, [ $this, 'handle_deactivation' ] );
		}

		$this->lifecycle_hooks_registered = true;
	}

	/**
	 * Builds a lazy activation check running schema migrations and seeding fixed Release 1 field mappings when $wpdb is present.
	 *
	 * Performs zero database queries during Plugin construction or ordinary non-activation requests.
	 *
	 * @return InstallCheckInterface
	 */
	private function build_schema_and_field_map_install_check(): InstallCheckInterface {
		$capability_guard = $this->capability_guard;

		return new class( $capability_guard ) implements InstallCheckInterface {
			/**
			 * Capability guard passed to DidarFieldMapService.
			 *
			 * @var CapabilityGuard
			 */
			private CapabilityGuard $capability_guard;

			/**
			 * Constructor.
			 *
			 * @param CapabilityGuard $capability_guard Capability guard.
			 */
			public function __construct( CapabilityGuard $capability_guard ) {
				$this->capability_guard = $capability_guard;
			}

			/**
			 * Returns the install check identifier.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'schema_and_field_map_installer';
			}

			/**
			 * Runs idempotent schema migrations and seeds fixed Release 1 field mappings when $wpdb is available.
			 *
			 * @return void
			 * @throws InstallationException When schema migration or field-map seeding fails.
			 */
			public function check(): void {
				if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
					return;
				}

				$wpdb = $GLOBALS['wpdb'];
				if ( ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'get_var' ) ) {
					return;
				}

				( new SchemaInstallCheck( SchemaMigrator::from_wpdb( $wpdb ) ) )->check();

				try {
					$conn      = new WpdbDatabaseConnection( $wpdb );
					$prefix    = ( property_exists( $wpdb, 'prefix' ) && is_string( $wpdb->prefix ) ) ? $wpdb->prefix : null;
					$config    = new NonSecretConfig( null, null, $prefix );
					$utc_guard = new UtcSessionGuard();
					$service   = new DidarFieldMapService(
						new DidarFieldMapRepository( $conn, $config, $utc_guard ),
						new TransactionRunner( $conn, $utc_guard ),
						$this->capability_guard
					);

					$service->seed_approved_mappings();
				} catch ( Throwable $exception ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static safe message; escaped at WP boundary.
					throw new InstallationException(
						'Mahan Clinic Booking could not initialize approved Didar field mappings.',
						0,
						$exception
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
			}
		};
	}
}
