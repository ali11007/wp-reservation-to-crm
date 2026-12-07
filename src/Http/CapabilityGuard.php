<?php
/**
 * Capability guard enforcing manage_options on administrative boundaries.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Enforces BR-002 and SEC-001 manage_options authorization on REST and admin routes.
 */
final class CapabilityGuard {

	/**
	 * Required WordPress capability for clinic booking administration.
	 *
	 * @var string
	 */
	public const ADMIN_CAPABILITY = 'manage_options';

	/**
	 * Optional WordPress capability-check override for unit testing without WordPress globals.
	 *
	 * @var callable|null
	 */
	private $capability_checker;

	/**
	 * Optional logged-in check override for unit testing without WordPress globals.
	 *
	 * @var callable|null
	 */
	private $login_checker;

	/**
	 * Constructor.
	 *
	 * @param callable|null $capability_checker Optional callback accepting (string $cap, ?int $user_id): bool.
	 * @param callable|null $login_checker      Optional callback returning bool for current login state.
	 */
	public function __construct( ?callable $capability_checker = null, ?callable $login_checker = null ) {
		$this->capability_checker = $capability_checker;
		$this->login_checker      = $login_checker;
	}

	/**
	 * Determines whether the current or specified user holds manage_options.
	 *
	 * @param int|null $user_id Optional WordPress user ID; checks current user when null.
	 * @return bool
	 */
	public function can_manage( ?int $user_id = null ): bool {
		if ( null !== $user_id ) {
			if ( $user_id <= 0 ) {
				return false;
			}

			if ( null !== $this->capability_checker ) {
				return (bool) ( $this->capability_checker )( self::ADMIN_CAPABILITY, $user_id );
			}

			return function_exists( 'user_can' ) && user_can( $user_id, self::ADMIN_CAPABILITY );
		}

		if ( ! $this->is_logged_in() ) {
			return false;
		}

		if ( null !== $this->capability_checker ) {
			return (bool) ( $this->capability_checker )( self::ADMIN_CAPABILITY, null );
		}

		return function_exists( 'current_user_can' ) && current_user_can( self::ADMIN_CAPABILITY );
	}

	/**
	 * Authorizes an administrative REST request, returning true or a WP_Error denial.
	 *
	 * @param callable|null $is_active Optional plugin active-state predicate.
	 * @return bool|\WP_Error
	 */
	public function authorize_admin_rest_request( ?callable $is_active = null ) {
		if ( null !== $is_active && ! (bool) $is_active() ) {
			$message = function_exists( '__' )
				? (string) __( 'Booking service is inactive.', 'mahan-clinic-booking' )
				: 'Booking service is inactive.';

			return $this->error( 'mc_plugin_inactive', $message, 503 );
		}

		if ( ! $this->is_logged_in() ) {
			$status  = function_exists( 'rest_authorization_required_code' )
				? (int) rest_authorization_required_code()
				: 401;
			$message = function_exists( '__' )
				? (string) __( 'Authentication is required.', 'mahan-clinic-booking' )
				: 'Authentication is required.';

			return $this->error( 'rest_forbidden', $message, $status );
		}

		if ( ! $this->can_manage() ) {
			$message = function_exists( '__' )
				? (string) __( 'You are not allowed to manage clinic bookings.', 'mahan-clinic-booking' )
				: 'You are not allowed to manage clinic bookings.';

			return $this->error( 'mc_forbidden', $message, 403 );
		}

		return true;
	}

	/**
	 * Terminates unauthorized WordPress admin page/action execution.
	 *
	 * @return void
	 * @throws \RuntimeException When WordPress wp_die() is unavailable in pure unit contexts.
	 */
	public function assert_admin_access(): void {
		if ( $this->can_manage() ) {
			return;
		}

		$message = function_exists( '__' )
			? (string) __( 'You are not allowed to manage clinic bookings.', 'mahan-clinic-booking' )
			: 'You are not allowed to manage clinic bookings.';

		if ( function_exists( 'wp_die' ) ) {
			$raw_title = function_exists( '__' )
				? (string) __( 'Forbidden', 'mahan-clinic-booking' )
				: 'Forbidden';
			$escaped   = function_exists( 'esc_html' ) ? esc_html( $message ) : htmlspecialchars( $message, ENT_QUOTES, 'UTF-8' );
			$title     = function_exists( 'esc_html' ) ? esc_html( $raw_title ) : 'Forbidden';
			wp_die( $escaped, $title, [ 'response' => 403 ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $escaped and $title are escaped above.
		}

		throw new \RuntimeException( $message, 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message.
	}

	/**
	 * Checks whether a user session is authenticated.
	 *
	 * @return bool
	 */
	private function is_logged_in(): bool {
		if ( null !== $this->login_checker ) {
			return (bool) ( $this->login_checker )();
		}

		return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	/**
	 * Builds a WP_Error when WordPress is loaded, or throws RuntimeException in pure unit tests.
	 *
	 * @param string $code    Error code.
	 * @param string $message Safe localized error message.
	 * @param int    $status  HTTP status code.
	 * @return \WP_Error
	 * @throws \RuntimeException When WP_Error class is unavailable.
	 */
	private function error( string $code, string $message, int $status ) {
		if ( class_exists( '\\WP_Error' ) ) {
			return new \WP_Error( $code, $message, [ 'status' => $status ] );
		}

		throw new \RuntimeException( $message, $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal fallback when WP_Error is absent.
	}
}
