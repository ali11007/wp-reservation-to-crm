<?php
/**
 * Administrator HTTP boundary controller for secret-free Didar settings, readiness evaluation, and field-map review (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\SaveDidarSettingsRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options endpoints for Didar settings/readiness/field-maps without exposing API keys or mapping IDs.
 */
final class AdminDidarController extends AbstractAdminController {

	/**
	 * Didar settings service.
	 *
	 * @var DidarSettingsService
	 */
	private DidarSettingsService $settings;

	/**
	 * Integration readiness evaluator.
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $readiness;

	/**
	 * Didar field-map compatibility review service.
	 *
	 * @var DidarFieldMapService
	 */
	private DidarFieldMapService $field_maps;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware     $security   HTTP request security middleware.
	 * @param DidarSettingsService          $settings   Didar settings service.
	 * @param IntegrationReadinessEvaluator $readiness  Readiness evaluator.
	 * @param DidarFieldMapService          $field_maps Field-map review service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		DidarSettingsService $settings,
		IntegrationReadinessEvaluator $readiness,
		DidarFieldMapService $field_maps
	) {
		parent::__construct( $security );
		$this->settings   = $settings;
		$this->readiness  = $readiness;
		$this->field_maps = $field_maps;
	}

	/**
	 * Returns handler for loading secret-free Didar settings status.
	 *
	 * @return callable
	 */
	public function get_settings_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'settings' => $this->settings->get_settings_for_admin()->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for validating, encrypting, and persisting Didar settings without returning secrets.
	 *
	 * @return callable
	 */
	public function save_settings_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto  = SaveDidarSettingsRequest::from_input( $input );
				$view = $this->settings->save_settings( $dto->to_service_input() );

				return AdminRestResponse::ok(
					[
						'settings' => $view->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for evaluating overall local Didar booking readiness.
	 *
	 * @return callable
	 */
	public function get_readiness_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'readiness' => $this->readiness->evaluate_for_admin()->to_array(),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for reviewing stored Didar field mappings without exposing technical didar_key values.
	 *
	 * @return callable
	 */
	public function review_field_maps_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					[
						'field_reviews' => AdminCatalogSerializer::field_map_reviews(
							$this->field_maps->review_for_admin()
						),
					]
				);
			}
		);
	}

	/**
	 * Returns handler for seeding approved field mappings and returning safe compatibility diagnostics.
	 *
	 * @return callable
	 */
	public function sync_field_maps_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [ 'include_approved_extras' ] );
				$include_extras = $input->optional_bool( 'include_approved_extras', false );

				return AdminRestResponse::ok(
					[
						'field_reviews' => AdminCatalogSerializer::field_map_reviews(
							$this->field_maps->admin_seed_and_review( null, $include_extras )
						),
					]
				);
			}
		);
	}
}
