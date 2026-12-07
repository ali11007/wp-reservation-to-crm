<?php
/**
 * Local Didar integration readiness evaluator combining settings completeness with required compatible Deal field maps (IMP-014).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;

/**
 * Evaluates whether public booking may run purely from local settings and verified field maps, with zero Didar HTTP calls.
 */
final class IntegrationReadinessEvaluator {

	/**
	 * Didar settings service.
	 *
	 * @var DidarSettingsService
	 */
	private DidarSettingsService $settings;

	/**
	 * Field-map repository.
	 *
	 * @var DidarFieldMapRepository
	 */
	private DidarFieldMapRepository $field_maps;

	/**
	 * Capability guard enforcing manage_options on admin diagnostics.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Authoritative developer registry.
	 *
	 * @var ApprovedFixedFieldRegistry
	 */
	private ApprovedFixedFieldRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param DidarSettingsService            $settings         Settings domain service.
	 * @param DidarFieldMapRepository         $field_maps       Field-map repository.
	 * @param CapabilityGuard                 $capability_guard Capability guard.
	 * @param ApprovedFixedFieldRegistry|null $registry         Optional approved registry override.
	 */
	public function __construct(
		DidarSettingsService $settings,
		DidarFieldMapRepository $field_maps,
		CapabilityGuard $capability_guard,
		?ApprovedFixedFieldRegistry $registry = null
	) {
		$this->settings         = $settings;
		$this->field_maps       = $field_maps;
		$this->capability_guard = $capability_guard;
		$this->registry         = $registry ?? new ApprovedFixedFieldRegistry();
	}

	/**
	 * Evaluates public booking readiness without exposing mapping IDs, settings, or Didar network calls.
	 *
	 * @return PublicIntegrationReadiness
	 */
	public function evaluate_public(): PublicIntegrationReadiness {
		$evaluation = $this->evaluate_internal();

		return new PublicIntegrationReadiness( $evaluation['is_ready'] );
	}

	/**
	 * Returns whether public booking and hold acquisition may proceed.
	 *
	 * @return bool
	 */
	public function is_booking_enabled(): bool {
		return $this->evaluate_public()->is_booking_enabled();
	}

	/**
	 * Evaluates detailed readiness diagnostics for authorized administrators without secrets or mapping IDs.
	 *
	 * @return AdminIntegrationReadiness
	 * @throws DidarFieldMapException When caller lacks manage_options.
	 */
	public function evaluate_for_admin(): AdminIntegrationReadiness {
		if ( ! $this->capability_guard->can_manage() ) {
			throw new DidarFieldMapException( 'Administrator capability manage_options is required.', 403 );
		}

		$settings_view = $this->settings->get_settings_for_admin();
		$evaluation    = $this->evaluate_internal();

		return new AdminIntegrationReadiness(
			$evaluation['is_ready'],
			$settings_view,
			$evaluation['settings_ready'],
			$evaluation['fixed_maps_ready'],
			$evaluation['missing_required_keys'],
			$evaluation['incompatible_required_keys'],
			$evaluation['reviews']
		);
	}

	/**
	 * Server-only helper asserting readiness and returning validated fixed field records for Deal mapping (IMP-030).
	 *
	 * @return array<string, DidarFieldMapRecord> Fixed records indexed by local_key.
	 * @throws DidarFieldMapException When settings are disabled/incomplete or any required fixed map is missing/incompatible.
	 */
	public function resolve_ready_fixed_maps_for_server(): array {
		$evaluation = $this->evaluate_internal();
		if ( ! $evaluation['settings_ready'] ) {
			throw new DidarFieldMapException( 'Didar integration settings are disabled, incomplete, or undecryptable.' );
		}

		if ( ! $evaluation['fixed_maps_ready'] ) {
			throw new DidarFieldMapException( 'Required Didar Deal field mappings are missing or incompatible.' );
		}

		return $evaluation['fixed_records'];
	}

	/**
	 * Performs shared local evaluation of settings and field-map compatibility without querying Didar.
	 *
	 * @return array{
	 *     is_ready:bool,
	 *     settings_ready:bool,
	 *     fixed_maps_ready:bool,
	 *     missing_required_keys:string[],
	 *     incompatible_required_keys:string[],
	 *     reviews:AdminFieldMapReviewItem[],
	 *     fixed_records:array<string, DidarFieldMapRecord>
	 * }
	 */
	private function evaluate_internal(): array {
		$settings_ready             = $this->settings->is_enabled_and_complete();
		$rows                       = $this->field_maps->list_all();
		$didar_key_counts           = DidarFieldMapService::count_didar_keys( $rows );
		$missing_required_keys      = [];
		$incompatible_required_keys = [];
		$reviews                    = [];
		$fixed_records              = [];

		foreach ( $this->registry->all_definitions() as $definition ) {
			$local_key = $definition->local_key();
			$record    = $rows[ $local_key ] ?? null;
			$item      = DidarFieldMapService::build_review_item( $definition, $record, $didar_key_counts );
			$status    = $item->status();
			$reviews[] = $item;

			if ( ! $definition->is_fixed() ) {
				continue;
			}

			if ( AdminFieldMapReviewItem::STATUS_MISSING === $status ) {
				$missing_required_keys[] = $local_key;
			} elseif ( AdminFieldMapReviewItem::STATUS_COMPATIBLE !== $status ) {
				$incompatible_required_keys[] = $local_key;
			} elseif ( null !== $record ) {
				$fixed_records[ $local_key ] = $record;
			}
		}

		$fixed_maps_ready = [] === $missing_required_keys && [] === $incompatible_required_keys;

		return [
			'is_ready'                   => $settings_ready && $fixed_maps_ready,
			'settings_ready'             => $settings_ready,
			'fixed_maps_ready'           => $fixed_maps_ready,
			'missing_required_keys'      => $missing_required_keys,
			'incompatible_required_keys' => $incompatible_required_keys,
			'reviews'                    => $reviews,
			'fixed_records'              => $fixed_records,
		];
	}
}
