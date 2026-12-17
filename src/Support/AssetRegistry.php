<?php
/**
 * Asset registration skeleton for public and administrative bundles.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

/**
 * Registers built script/style handles without enqueuing assets on ordinary requests.
 */
final class AssetRegistry {

	/**
	 * Public booking script handle.
	 *
	 * @var string
	 */
	public const PUBLIC_SCRIPT_HANDLE = 'mahan-clinic-booking-public';

	/**
	 * Public booking stylesheet handle.
	 *
	 * @var string
	 */
	public const PUBLIC_STYLE_HANDLE = 'mahan-clinic-booking-public';

	/**
	 * Admin screens script handle.
	 *
	 * @var string
	 */
	public const ADMIN_SCRIPT_HANDLE = 'mahan-clinic-booking-admin';

	/**
	 * Admin screens stylesheet handle.
	 *
	 * @var string
	 */
	public const ADMIN_STYLE_HANDLE = 'mahan-clinic-booking-admin';

	/**
	 * Absolute plugin root directory (trailing slash not required).
	 *
	 * @var string
	 */
	private string $plugin_dir;

	/**
	 * Base plugin URL (with or without trailing slash).
	 *
	 * @var string
	 */
	private string $plugin_url;

	/**
	 * Fallback plugin version for un-hashed asset files.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Predicate returning true when the plugin is active.
	 *
	 * @var callable
	 */
	private $active_check;

	/**
	 * Constructor.
	 *
	 * @param string   $plugin_dir   Absolute plugin root directory.
	 * @param string   $plugin_url   Plugin base URL.
	 * @param string   $version      Plugin version string.
	 * @param callable $active_check Callable returning bool for active lifecycle state.
	 */
	public function __construct(
		string $plugin_dir,
		string $plugin_url,
		string $version,
		callable $active_check
	) {
		$this->plugin_dir   = rtrim( str_replace( '\\', '/', $plugin_dir ), '/' );
		$this->plugin_url   = rtrim( $plugin_url, '/' );
		$this->version      = $version;
		$this->active_check = $active_check;
	}

	/**
	 * Registers public script/style handles if built artifacts exist; never enqueues automatically.
	 *
	 * @return void
	 */
	public function register_public_assets(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		$this->register_bundle(
			self::PUBLIC_SCRIPT_HANDLE,
			self::PUBLIC_STYLE_HANDLE,
			'public'
		);
	}

	/**
	 * Registers admin script/style handles if built artifacts exist; never enqueues automatically.
	 *
	 * @return void
	 */
	public function register_admin_assets(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		$this->register_bundle(
			self::ADMIN_SCRIPT_HANDLE,
			self::ADMIN_STYLE_HANDLE,
			'admin'
		);
	}

	/**
	 * Enqueues previously registered public assets on explicit shortcode render.
	 *
	 * @return void
	 */
	public function enqueue_public_assets(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		if ( function_exists( 'wp_script_is' ) && function_exists( 'wp_enqueue_script' ) && wp_script_is( self::PUBLIC_SCRIPT_HANDLE, 'registered' ) ) {
			wp_enqueue_script( self::PUBLIC_SCRIPT_HANDLE );
		}

		if ( function_exists( 'wp_style_is' ) && function_exists( 'wp_enqueue_style' ) && wp_style_is( self::PUBLIC_STYLE_HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::PUBLIC_STYLE_HANDLE );
		}
	}

	/**
	 * Enqueues previously registered admin assets on explicit admin screen render.
	 *
	 * @return void
	 */
	public function enqueue_admin_assets(): void {
		if ( ! (bool) ( $this->active_check )() ) {
			return;
		}

		if ( function_exists( 'wp_script_is' ) && function_exists( 'wp_enqueue_script' ) && wp_script_is( self::ADMIN_SCRIPT_HANDLE, 'registered' ) ) {
			wp_enqueue_script( self::ADMIN_SCRIPT_HANDLE );
		}

		if ( function_exists( 'wp_style_is' ) && function_exists( 'wp_enqueue_style' ) && wp_style_is( self::ADMIN_STYLE_HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::ADMIN_STYLE_HANDLE );
		}
	}

	/**
	 * Registers a built webpack entry bundle when its compiled files are present under assets/build/.
	 *
	 * @param string $script_handle WordPress script handle.
	 * @param string $style_handle  WordPress style handle.
	 * @param string $entry_name    Entry basename (e.g. 'public' or 'admin').
	 * @return void
	 */
	private function register_bundle( string $script_handle, string $style_handle, string $entry_name ): void {
		$build_dir = $this->plugin_dir . '/assets/build';
		$build_url = $this->plugin_url . '/assets/build';

		$js_path    = $build_dir . '/' . $entry_name . '.js';
		$asset_path = $build_dir . '/' . $entry_name . '.asset.php';
		$css_path   = $build_dir . '/' . $entry_name . '.css';

		$dependencies = [];
		$asset_ver    = $this->version;

		if ( is_file( $asset_path ) ) {
			$meta = include $asset_path;
			if ( is_array( $meta ) ) {
				if ( isset( $meta['dependencies'] ) && is_array( $meta['dependencies'] ) ) {
					$dependencies = array_values(
						array_filter(
							$meta['dependencies'],
							'is_string'
						)
					);
				}
				if ( isset( $meta['version'] ) && is_string( $meta['version'] ) && '' !== $meta['version'] ) {
					$asset_ver = $meta['version'];
				}
			}
		}

		if ( is_file( $js_path ) && function_exists( 'wp_register_script' ) ) {
			wp_register_script(
				$script_handle,
				$build_url . '/' . $entry_name . '.js',
				$dependencies,
				$asset_ver,
				true
			);

			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations(
					$script_handle,
					Localization::TEXT_DOMAIN,
					$this->plugin_dir . '/languages'
				);
			}
		}

		if ( is_file( $css_path ) && function_exists( 'wp_register_style' ) ) {
			wp_register_style(
				$style_handle,
				$build_url . '/' . $entry_name . '.css',
				[],
				$asset_ver
			);

			if ( is_file( $build_dir . '/' . $entry_name . '-rtl.css' ) && function_exists( 'wp_style_add_data' ) ) {
				wp_style_add_data( $style_handle, 'rtl', 'replace' );
			}
		}
	}
}
