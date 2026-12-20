<?php
/**
 * WordPress [mahan_clinic_booking] shortcode shell and readiness-safe public mount renderer (IMP-037 / FR-001 / AC-012).
 *
 * @package MahanClinic\Booking\PublicApi
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi;

use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Escaping;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\Time\TimezoneLabelResolver;

/**
 * Registers [mahan_clinic_booking] and renders an accessible mount container without leaking CRM secrets or loading assets on unrelated pages.
 */
final class BookingShortcode {

	/**
	 * Public shortcode tag documented in FR-001.
	 *
	 * @var string
	 */
	public const SHORTCODE_TAG = 'mahan_clinic_booking';

	/**
	 * Plugin asset registry.
	 *
	 * @var AssetRegistry
	 */
	private AssetRegistry $assets;

	/**
	 * Plugin active-lifecycle predicate.
	 *
	 * @var callable
	 */
	private $active_check;

	/**
	 * Optional server-side readiness/maintenance/timezone gate.
	 *
	 * @var PublicReadinessGate|null
	 */
	private ?PublicReadinessGate $readiness_gate;

	/**
	 * Optional lazy resolver returning ?PublicReadinessGate on shortcode render.
	 *
	 * @var callable|null
	 */
	private $readiness_gate_resolver;

	/**
	 * Optional per-render UTC database session initializer invoked before readiness evaluation.
	 *
	 * @var callable|null
	 */
	private $session_initializer;

	/**
	 * Constructor.
	 *
	 * @param AssetRegistry            $assets                  Plugin asset registry.
	 * @param callable                 $active_check            Predicate returning whether the plugin is active.
	 * @param PublicReadinessGate|null $readiness_gate          Optional server-side operational readiness gate.
	 * @param callable|null            $readiness_gate_resolver Optional lazy readiness gate resolver.
	 * @param callable|null            $session_initializer     Optional per-render UTC session initializer.
	 */
	public function __construct(
		AssetRegistry $assets,
		callable $active_check,
		?PublicReadinessGate $readiness_gate = null,
		?callable $readiness_gate_resolver = null,
		?callable $session_initializer = null
	) {
		$this->assets                  = $assets;
		$this->active_check            = $active_check;
		$this->readiness_gate          = $readiness_gate;
		$this->readiness_gate_resolver = $readiness_gate_resolver;
		$this->session_initializer     = $session_initializer;
	}

	/**
	 * Registers the WordPress shortcode on init without executing database queries or enqueuing assets.
	 *
	 * @return void
	 */
	public function register_shortcode(): void {
		if ( ! (bool) ( $this->active_check )() || ! function_exists( 'add_shortcode' ) ) {
			return;
		}

		add_shortcode( self::SHORTCODE_TAG, [ $this, 'render' ] );
	}

	/**
	 * Renders the guided booking mount point and explicitly enqueues public JS/CSS assets only when active and ready.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string Escaped HTML markup for WordPress shortcode output.
	 */
	public function render( $atts = [] ): string {
		$attributes = is_array( $atts ) ? $atts : [];
		$locale     = $this->resolve_initial_locale( $attributes );
		$direction  = Localization::direction( $locale );

		if ( ! (bool) ( $this->active_check )() ) {
			return $this->render_unavailable_notice( $locale, $direction );
		}

		$gate = $this->resolve_readiness_gate();
		if ( null !== $gate ) {
			try {
				if ( null !== $this->session_initializer ) {
					( $this->session_initializer )();
				}

				if ( null !== $gate->check() ) {
					return $this->render_unavailable_notice( $locale, $direction );
				}
			} catch ( UtcSessionException $exception ) {
				unset( $exception );

				return $this->render_unavailable_notice( $locale, $direction );
			}
		}

		$this->assets->enqueue_public_assets();

		$site_timezone = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : '';
		$config        = [
			'restRoot'          => $this->rest_root(),
			'initialLocale'     => $locale,
			'siteTimezoneLabel' => TimezoneLabelResolver::resolve( $site_timezone, $locale ),
		];

		$encoded_config = function_exists( 'wp_json_encode' )
			? wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Safe fallback when WP is unloaded in unit tests.
			: json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $encoded_config ) ) {
			$encoded_config = '{}';
		}

		$header_copy    = $this->localized_header_copy( $locale );
		$loading_label  = $this->localized_loading_message( $locale );
		$noscript_label = $this->localized_noscript_message( $locale );

		$clinic_mark_svg = '<svg preserveAspectRatio="none" overflow="visible" style="display: block;" width="21" height="21" viewBox="0 0 21 21" fill="none" xmlns="http://www.w3.org/2000/svg"><g><path d="M10.5 3.5V17.5M3.5 10.5H17.5" stroke-width="1.575" stroke-linecap="round" stroke-linejoin="round" stroke="#C9A96E"></path></g></svg>';
		$header_html     = sprintf(
			'<header class="mc-public-clinic-header"><span class="mc-public-online-badge"><span class="mc-public-online-dot" aria-hidden="true"></span>%s</span><div class="mc-public-clinic-identity"><strong>%s</strong><span>%s</span></div><span class="mc-public-clinic-mark" aria-hidden="true">%s</span></header>',
			Escaping::html( $header_copy['online'] ),
			Escaping::html( $header_copy['name'] ),
			Escaping::html( $header_copy['subtitle'] ),
			$clinic_mark_svg
		);

		$skeleton_card = '<div class="mc-public-skeleton-card"><div class="mc-public-skeleton-card-lines"><span class="mc-public-skeleton-title"></span><span class="mc-public-skeleton-detail"></span></div></div>';
		$skeleton_html = sprintf(
			'<div class="mc-public-loading-skeleton" aria-hidden="true">%s</div>',
			str_repeat( $skeleton_card, 4 )
		);

		return sprintf(
			'<div class="mc-public-booking-root" lang="%s" dir="%s" data-step-state="loading" data-mc-booking-config="%s" aria-live="polite">%s<main class="mc-public-body"><div class="mc-booking-loading" role="status" aria-busy="true" data-skeleton-variant="service_selection"><p class="mc-public-loading-message">%s</p>%s</div></main><noscript><p class="mc-booking-error">%s</p></noscript></div>',
			Escaping::attr( $locale ),
			Escaping::attr( $direction ),
			Escaping::attr( $encoded_config ),
			$header_html,
			Escaping::html( $loading_label ),
			$skeleton_html,
			Escaping::html( $noscript_label )
		);
	}

	/**
	 * Resolves validated initial UI locale (`fa`, `ar`, or `en`) from shortcode attribute or WordPress site locale.
	 *
	 * @param array<string, mixed> $attributes Shortcode attributes.
	 * @return string
	 */
	private function resolve_initial_locale( array $attributes ): string {
		if ( isset( $attributes['locale'] ) && is_string( $attributes['locale'] ) ) {
			$normalized = Localization::normalize_locale( $attributes['locale'] );
			if ( null !== $normalized ) {
				return $normalized;
			}
		}

		if ( function_exists( 'get_locale' ) ) {
			$wp_locale  = (string) get_locale();
			$prefix     = strtolower( substr( $wp_locale, 0, 2 ) );
			$normalized = Localization::normalize_locale( $prefix );
			if ( null !== $normalized ) {
				return $normalized;
			}
		}

		return Localization::LOCALE_FA;
	}

	/**
	 * Renders a localized fail-closed unavailable box when plugin or Didar readiness blocks booking (AC-012).
	 *
	 * @param string $locale    Resolved display locale.
	 * @param string $direction Text direction (`rtl` or `ltr`).
	 * @return string
	 */
	private function render_unavailable_notice( string $locale, string $direction ): string {
		$messages = [
			Localization::LOCALE_FA => 'رزرو آنلاین نوبت در حال حاضر در دسترس نیست.',
			Localization::LOCALE_AR => 'الحجز الإلكتروني غير متاح حاليًا.',
			Localization::LOCALE_EN => 'Online appointment booking is currently unavailable.',
		];

		$text = $messages[ $locale ] ?? $messages[ Localization::LOCALE_EN ];

		return sprintf(
			'<div class="mc-public-booking-unavailable" lang="%s" dir="%s" role="status"><p>%s</p></div>',
			Escaping::attr( $locale ),
			Escaping::attr( $direction ),
			Escaping::html( $text )
		);
	}

	/**
	 * Returns localized clinic header copy matching assets/src/public/translations.js.
	 *
	 * @param string $locale Active locale.
	 * @return array{online: string, name: string, subtitle: string}
	 */
	private function localized_header_copy( string $locale ): array {
		$copy = [
			Localization::LOCALE_FA => [
				'online'   => 'رزرو آنلاین',
				'name'     => 'کلینیک ماهان',
				'subtitle' => 'سامانه نوبت‌دهی',
			],
			Localization::LOCALE_AR => [
				'online'   => 'الحجز الإلكتروني',
				'name'     => 'عيادة ماهان',
				'subtitle' => 'نظام حجز المواعيد',
			],
			Localization::LOCALE_EN => [
				'online'   => 'Online booking',
				'name'     => 'Mahan Clinic',
				'subtitle' => 'Appointment Booking',
			],
		];

		return $copy[ $locale ] ?? $copy[ Localization::LOCALE_EN ];
	}

	/**
	 * Returns localized initial loading label matching assets/src/public/translations.js.
	 *
	 * @param string $locale Active locale.
	 * @return string
	 */
	private function localized_loading_message( string $locale ): string {
		$messages = [
			Localization::LOCALE_FA => 'در حال بارگذاری اطلاعات رزرو نوبت...',
			Localization::LOCALE_AR => 'جارٍ تحميل بيانات حجز المواعيد...',
			Localization::LOCALE_EN => 'Loading appointment booking...',
		];

		return $messages[ $locale ] ?? $messages[ Localization::LOCALE_EN ];
	}

	/**
	 * Returns localized noscript fallback label.
	 *
	 * @param string $locale Active locale.
	 * @return string
	 */
	private function localized_noscript_message( string $locale ): string {
		$messages = [
			Localization::LOCALE_FA => 'برای رزرو آنلاین نوبت، فعال بودن جاوااسکریپت ضروری است.',
			Localization::LOCALE_AR => 'يلزم تفعيل JavaScript لاستخدام نموذج حجز الموعد.',
			Localization::LOCALE_EN => 'JavaScript is required to complete online appointment booking.',
		];

		return $messages[ $locale ] ?? $messages[ Localization::LOCALE_EN ];
	}

	/**
	 * Resolves public REST namespace root without exposing CRM keys or admin endpoints.
	 *
	 * @return string
	 */
	private function rest_root(): string {
		$path = '/wp-json/' . RouteRegistry::REST_NAMESPACE;

		return function_exists( 'rest_url' )
			? rtrim( (string) rest_url( RouteRegistry::REST_NAMESPACE ), '/' )
			: $path;
	}

	/**
	 * Lazily resolves and caches the optional readiness gate on shortcode render.
	 *
	 * @return PublicReadinessGate|null
	 */
	private function resolve_readiness_gate(): ?PublicReadinessGate {
		if ( null !== $this->readiness_gate ) {
			return $this->readiness_gate;
		}

		if ( null !== $this->readiness_gate_resolver ) {
			$resolved = ( $this->readiness_gate_resolver )();
			if ( $resolved instanceof PublicReadinessGate ) {
				$this->readiness_gate = $resolved;
			}
		}

		return $this->readiness_gate;
	}
}
