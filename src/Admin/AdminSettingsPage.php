<?php
/**
 * Restricted WordPress-admin shell for terms, scheduling, Didar settings, and readiness (IMP-032).
 *
 * @package MahanClinic\Booking\Admin
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin;

use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Localization;

/**
 * Registers and renders the intentionally small, capability-gated settings application shell.
 *
 * All state is loaded through the secret-free IMP-047 endpoints. The page itself deliberately
 * has no server-rendered configuration payload, so a key or field-map identifier cannot leak in
 * page source, cached markup, or an inline bootstrap object.
 */
final class AdminSettingsPage {

	/** WordPress admin-page slug. */
	public const PAGE_SLUG = 'mahan-clinic-booking-settings';

	/**
	 * Administrative capability guard.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Plugin asset registry.
	 *
	 * @var AssetRegistry
	 */
	private AssetRegistry $assets;

	/**
	 * WordPress hook suffix for the registered page.
	 *
	 * @var string|null
	 */
	private ?string $hook_suffix = null;

	/**
	 * Creates the restricted settings-page shell.
	 *
	 * @param CapabilityGuard $capability_guard Administrative capability guard.
	 * @param AssetRegistry   $assets           Plugin asset registry.
	 */
	public function __construct( CapabilityGuard $capability_guard, AssetRegistry $assets ) {
		$this->capability_guard = $capability_guard;
		$this->assets           = $assets;
	}

	/** Registers the menu page only for administrators. */
	public function register_menu(): void {
		if ( ! $this->capability_guard->can_manage() || ! function_exists( 'add_menu_page' ) ) {
			return;
		}

		$menu_title = Localization::translate( 'Mahan Clinic Booking' );

		$this->hook_suffix = (string) add_menu_page(
			$menu_title,
			$menu_title,
			CapabilityGuard::ADMIN_CAPABILITY,
			self::PAGE_SLUG,
			[ $this, 'render_page' ],
			'dashicons-calendar-alt',
			58
		);
	}

	/**
	 * Enqueues the admin bundle only on this restricted screen.
	 *
	 * @param string $hook_suffix WordPress screen hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix = '' ): void {
		if ( null === $this->hook_suffix || $hook_suffix !== $this->hook_suffix || ! $this->capability_guard->can_manage() ) {
			return;
		}

		if ( function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media();
		}

		$this->assets->enqueue_admin_assets();
	}

	/** Renders the application mount point after enforcing manage_options. */
	public function render_page(): void {
		$this->capability_guard->assert_admin_access();

		$config = [
			'restRoot' => $this->rest_root(),
			'nonce'    => $this->rest_nonce(),
		];
		$json   = function_exists( 'wp_json_encode' )
			? wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated unit-test fallback when WordPress is unavailable.
			: json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $json ) ) {
			$json = '{}';
		}

		echo '<div class="wrap">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Localization::translate_escaped_html() safely escapes translated text.
		echo '<h1>' . Localization::translate_escaped_html( 'Mahan Clinic Booking' ) . '</h1>';
		echo '<div id="mc-booking-settings-admin" aria-live="polite"></div>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Localization::translate_escaped_html() safely escapes translated text.
		echo '<noscript><p>' . Localization::translate_escaped_html( 'JavaScript is required to manage booking settings.' ) . '</p></noscript>';
		echo '</div>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX encoding produces a safe inline-script object containing only REST root and nonce.
		echo '<script>window.MahanClinicBookingAdmin=' . $json . ';</script>';
	}

	/** Returns the restricted REST namespace root. */
	private function rest_root(): string {
		$path = '/' . RouteRegistry::REST_NAMESPACE . '/admin';
		return function_exists( 'rest_url' ) ? (string) rest_url( RouteRegistry::REST_NAMESPACE . '/admin' ) : $path;
	}

	/** Returns a WordPress REST nonce, never a CRM credential. */
	private function rest_nonce(): string {
		return function_exists( 'wp_create_nonce' ) ? (string) wp_create_nonce( 'wp_rest' ) : '';
	}
}
