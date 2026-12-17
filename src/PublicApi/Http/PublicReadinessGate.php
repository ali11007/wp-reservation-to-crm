<?php
/**
 * Fail-closed readiness, maintenance, and timezone gate for public booking endpoints (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use MahanClinic\Booking\Booking\Availability\PublicAvailabilityException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;

/**
 * Ensures disabled/incomplete Didar integration, maintenance mode, uninitialized schedule, or timezone drift blocks all public booking routes.
 */
final class PublicReadinessGate {

	/**
	 * Integration readiness evaluator.
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $integration_readiness;

	/**
	 * Global scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $scheduling_settings;

	/**
	 * Maintenance mode store.
	 *
	 * @var SchedulingMaintenanceStore
	 */
	private SchedulingMaintenanceStore $maintenance_store;

	/**
	 * Authoritative WordPress timezone guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Constructor.
	 *
	 * @param IntegrationReadinessEvaluator $integration_readiness Readiness evaluator.
	 * @param SchedulingSettingsRepository  $scheduling_settings   Scheduling settings repo.
	 * @param SchedulingMaintenanceStore    $maintenance_store     Maintenance mode option store.
	 * @param TimezoneAuthority             $timezone_authority    Timezone authority guard.
	 */
	public function __construct(
		IntegrationReadinessEvaluator $integration_readiness,
		SchedulingSettingsRepository $scheduling_settings,
		SchedulingMaintenanceStore $maintenance_store,
		TimezoneAuthority $timezone_authority
	) {
		$this->integration_readiness = $integration_readiness;
		$this->scheduling_settings   = $scheduling_settings;
		$this->maintenance_store     = $maintenance_store;
		$this->timezone_authority    = $timezone_authority;
	}

	/**
	 * Verifies all public booking gates and returns the validated site IANA timezone.
	 *
	 * May also propagate TimezoneConfigurationException from TimezoneAuthority::require_matching_mirror().
	 *
	 * @return string Validated site IANA timezone.
	 * @throws PublicAvailabilityException When integration is disabled/incomplete, in maintenance, or uninitialized.
	 */
	public function require_ready_timezone(): string {
		if ( ! $this->integration_readiness->is_booking_enabled() ) {
			throw PublicAvailabilityException::booking_unavailable();
		}

		if ( $this->timezone_authority->is_maintenance_mode() || $this->maintenance_store->is_maintenance_mode() ) {
			throw PublicAvailabilityException::maintenance_mode();
		}

		$settings = $this->scheduling_settings->get();
		if ( null === $settings ) {
			throw PublicAvailabilityException::scheduling_uninitialized();
		}

		$this->timezone_authority->require_matching_mirror( $settings->site_timezone() );

		return $settings->site_timezone();
	}

	/**
	 * Evaluates all public operational gates and returns null when ready or a safe 503 envelope otherwise.
	 *
	 * @return SafeErrorEnvelope|null
	 */
	public function check(): ?SafeErrorEnvelope {
		try {
			$this->require_ready_timezone();

			return null;
		} catch ( PublicAvailabilityException $exception ) {
			return $exception->to_safe_envelope();
		} catch ( TimezoneConfigurationException $exception ) {
			return PublicErrorMapper::to_envelope( $exception );
		} catch ( UtcSessionException $exception ) {
			return PublicErrorMapper::to_envelope( $exception );
		}
	}
}
