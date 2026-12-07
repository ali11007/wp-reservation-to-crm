<?php
/**
 * Administrator integration readiness report combining secret-free settings completeness and field-map compatibility.
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use MahanClinic\Booking\Didar\Settings\DidarSettingsView;

/**
 * Reports local Didar booking readiness for manage_options administrators without external CRM calls or secrets.
 */
final class AdminIntegrationReadiness {

	/**
	 * Overall booking enablement flag (true only when settings are enabled/complete/decryptable and required maps are valid).
	 *
	 * @var bool
	 */
	private bool $is_booking_enabled;

	/**
	 * Secret-free Didar settings summary.
	 *
	 * @var DidarSettingsView
	 */
	private DidarSettingsView $settings_view;

	/**
	 * Whether settings are enabled, locally complete, and have a decryptable API key.
	 *
	 * @var bool
	 */
	private bool $settings_ready;

	/**
	 * Whether all required Release 1 fixed field maps exist and are compatible.
	 *
	 * @var bool
	 */
	private bool $fixed_maps_ready;

	/**
	 * Local keys of missing required fixed maps.
	 *
	 * @var string[]
	 */
	private array $missing_required_keys;

	/**
	 * Local keys of incompatible required fixed maps.
	 *
	 * @var string[]
	 */
	private array $incompatible_required_keys;

	/**
	 * Per-field compatibility review items.
	 *
	 * @var AdminFieldMapReviewItem[]
	 */
	private array $field_reviews;

	/**
	 * Constructor.
	 *
	 * @param bool                      $is_booking_enabled         Overall readiness flag.
	 * @param DidarSettingsView         $settings_view              Secret-free settings view.
	 * @param bool                      $settings_ready             Settings readiness flag.
	 * @param bool                      $fixed_maps_ready           Required fixed-maps readiness flag.
	 * @param string[]                  $missing_required_keys      Missing required keys.
	 * @param string[]                  $incompatible_required_keys Incompatible required keys.
	 * @param AdminFieldMapReviewItem[] $field_reviews              Per-field compatibility reviews.
	 */
	public function __construct(
		bool $is_booking_enabled,
		DidarSettingsView $settings_view,
		bool $settings_ready,
		bool $fixed_maps_ready,
		array $missing_required_keys,
		array $incompatible_required_keys,
		array $field_reviews
	) {
		$this->is_booking_enabled         = $is_booking_enabled;
		$this->settings_view              = $settings_view;
		$this->settings_ready             = $settings_ready;
		$this->fixed_maps_ready           = $fixed_maps_ready;
		$this->missing_required_keys      = array_values( $missing_required_keys );
		$this->incompatible_required_keys = array_values( $incompatible_required_keys );
		$this->field_reviews              = array_values( $field_reviews );
	}

	/**
	 * Returns whether public booking is ready and enabled.
	 *
	 * @return bool
	 */
	public function is_booking_enabled(): bool {
		return $this->is_booking_enabled;
	}

	/**
	 * Returns secret-free Didar settings view.
	 *
	 * @return DidarSettingsView
	 */
	public function settings_view(): DidarSettingsView {
		return $this->settings_view;
	}

	/**
	 * Returns whether settings are enabled, complete, and decryptable.
	 *
	 * @return bool
	 */
	public function settings_ready(): bool {
		return $this->settings_ready;
	}

	/**
	 * Returns whether all required Release 1 fixed field maps are present and compatible.
	 *
	 * @return bool
	 */
	public function fixed_maps_ready(): bool {
		return $this->fixed_maps_ready;
	}

	/**
	 * Returns missing required local field keys.
	 *
	 * @return string[]
	 */
	public function missing_required_keys(): array {
		return $this->missing_required_keys;
	}

	/**
	 * Returns incompatible required local field keys.
	 *
	 * @return string[]
	 */
	public function incompatible_required_keys(): array {
		return $this->incompatible_required_keys;
	}

	/**
	 * Returns per-field compatibility review items.
	 *
	 * @return AdminFieldMapReviewItem[]
	 */
	public function field_reviews(): array {
		return $this->field_reviews;
	}

	/**
	 * Serializes secret-free admin readiness report without mapping IDs or API keys.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'is_booking_enabled'         => $this->is_booking_enabled,
			'settings_ready'             => $this->settings_ready,
			'fixed_maps_ready'           => $this->fixed_maps_ready,
			'settings'                   => $this->settings_view->to_array(),
			'missing_required_keys'      => $this->missing_required_keys,
			'incompatible_required_keys' => $this->incompatible_required_keys,
			'field_reviews'              => array_map(
				static fn ( AdminFieldMapReviewItem $item ): array => $item->to_array(),
				$this->field_reviews
			),
		];
	}
}
