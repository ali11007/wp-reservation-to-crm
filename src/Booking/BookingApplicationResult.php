<?php
/**
 * Safe public application-service outcome DTO for booking submissions (IMP-031 / API / REST schema / FR-007-014, FR-022).
 *
 * @package MahanClinic\Booking\Booking
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Normalizes booking submission results into safe visitor outcomes without raw Didar data, tokens, or customer PII.
 */
final class BookingApplicationResult {

	/**
	 * Confirmed Didar Deal creation (local slot booked or pending needs_review_locked recovery).
	 *
	 * @var string
	 */
	public const OUTCOME_BOOKED = 'booked';

	/**
	 * Selected slot/doctor/service is unavailable or lost concurrently.
	 *
	 * @var string
	 */
	public const OUTCOME_SLOT_UNAVAILABLE = 'slot_unavailable';

	/**
	 * Visitor's hold expired, was invalidated, or token/context mismatched.
	 *
	 * @var string
	 */
	public const OUTCOME_HOLD_EXPIRED = 'hold_expired';

	/**
	 * Still-running worker hit a definite failure or handled ambiguity in Didar and released the commit lease for safe retry.
	 *
	 * @var string
	 */
	public const OUTCOME_DIDAR_UNAVAILABLE = 'didar_unavailable';

	/**
	 * Integration disabled, incomplete, missing fixed field maps, maintenance mode, or timezone unconfigured.
	 *
	 * @var string
	 */
	public const OUTCOME_BOOKING_UNAVAILABLE = 'booking_unavailable';

	/**
	 * Public form details, eligibility, extras, or terms validation failure.
	 *
	 * @var string
	 */
	public const OUTCOME_VALIDATION_ERROR = 'validation_error';

	/**
	 * Single-use arithmetic CAPTCHA verification failure.
	 *
	 * @var string
	 */
	public const OUTCOME_CAPTCHA_INVALID = 'captcha_invalid';

	/**
	 * Unexpected internal failure prior to Didar confirmation.
	 *
	 * @var string
	 */
	public const OUTCOME_INTERNAL_ERROR = 'internal_error';

	/**
	 * Safe application outcome constant.
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * HTTP status code (200 for booked; 400/409/500/503 for errors).
	 *
	 * @var int
	 */
	private int $http_status;

	/**
	 * Safe localized visitor-facing message.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * Optional field-level validation error messages (keys + localized text only, never values).
	 *
	 * @var array<string, string>
	 */
	private array $field_errors;

	/**
	 * Optional canonical slot UUID.
	 *
	 * @var string|null
	 */
	private ?string $slot_id;

	/**
	 * Whether local database transition committed cleanly.
	 *
	 * @var bool
	 */
	private bool $local_persisted;

	/**
	 * Whether slot remains booking_in_progress awaiting recovery to needs_review_locked.
	 *
	 * @var bool
	 */
	private bool $requires_recovery;

	/**
	 * Constructor.
	 *
	 * @param string                $outcome           Safe outcome constant.
	 * @param int                   $http_status       HTTP status code.
	 * @param string                $message           Safe localized visitor message.
	 * @param array<string, string> $field_errors      Optional safe field errors.
	 * @param string|null           $slot_id           Optional slot UUID.
	 * @param bool                  $local_persisted   Whether final DB update succeeded.
	 * @param bool                  $requires_recovery Whether slot awaits recovery to needs_review_locked.
	 */
	private function __construct(
		string $outcome,
		int $http_status,
		string $message,
		array $field_errors = [],
		?string $slot_id = null,
		bool $local_persisted = false,
		bool $requires_recovery = false
	) {
		$this->outcome           = $outcome;
		$this->http_status       = $http_status;
		$this->message           = $message;
		$this->field_errors      = $field_errors;
		$this->slot_id           = $slot_id;
		$this->local_persisted   = $local_persisted;
		$this->requires_recovery = $requires_recovery;
	}

	/**
	 * Creates a confirmed booked result (visitor always sees booked once Deal ID is confirmed).
	 *
	 * @param string $slot_id           Canonical slot UUID.
	 * @param bool   $local_persisted   Whether local booked transition committed.
	 * @param bool   $requires_recovery Whether slot awaits recovery to needs_review_locked.
	 * @return self
	 */
	public static function booked( string $slot_id, bool $local_persisted, bool $requires_recovery ): self {
		return new self(
			self::OUTCOME_BOOKED,
			200,
			Localization::translate( 'Appointment booked.' ),
			[],
			$slot_id,
			$local_persisted,
			$requires_recovery
		);
	}

	/**
	 * Creates a 409 slot_unavailable outcome.
	 *
	 * @param string|null $message Optional localized override.
	 * @return self
	 */
	public static function slot_unavailable( ?string $message = null ): self {
		return new self(
			self::OUTCOME_SLOT_UNAVAILABLE,
			409,
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'This appointment slot is no longer available. Please choose another time.' )
		);
	}

	/**
	 * Creates a 409 hold_expired outcome.
	 *
	 * @param string|null $message Optional localized override.
	 * @return self
	 */
	public static function hold_expired( ?string $message = null ): self {
		return new self(
			self::OUTCOME_HOLD_EXPIRED,
			409,
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'Your time reservation has expired. Please select a slot again.' )
		);
	}

	/**
	 * Creates a 503 didar_unavailable outcome after worker-handled failure/ambiguity released the commit lease.
	 *
	 * @return self
	 */
	public static function didar_unavailable(): self {
		return new self(
			self::OUTCOME_DIDAR_UNAVAILABLE,
			503,
			Localization::translate( 'We could not complete your booking right now. Your slot has been released; please try again.' )
		);
	}

	/**
	 * Creates a 503 booking_unavailable outcome when integration/settings/mappings/maintenance block booking.
	 *
	 * @param string|null $message Optional localized override.
	 * @return self
	 */
	public static function booking_unavailable( ?string $message = null ): self {
		return new self(
			self::OUTCOME_BOOKING_UNAVAILABLE,
			503,
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'Online appointment booking is currently unavailable.' )
		);
	}

	/**
	 * Creates a 400 validation_error outcome.
	 *
	 * @param string|null           $message      Optional safe summary message.
	 * @param array<string, string> $field_errors Optional safe field-level messages.
	 * @return self
	 */
	public static function validation_error( ?string $message = null, array $field_errors = [] ): self {
		return new self(
			self::OUTCOME_VALIDATION_ERROR,
			400,
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'Please check your booking details and try again.' ),
			$field_errors
		);
	}

	/**
	 * Creates a 400 captcha_invalid outcome.
	 *
	 * @param string|null $message Optional safe localized override.
	 * @return self
	 */
	public static function captcha_invalid( ?string $message = null ): self {
		return new self(
			self::OUTCOME_CAPTCHA_INVALID,
			400,
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'Security verification code is invalid or expired.' ),
			[
				'captcha' => Localization::translate( 'Security verification code is invalid or expired.' ),
			]
		);
	}

	/**
	 * Creates a 500 internal_error outcome without exposing diagnostics.
	 *
	 * @return self
	 */
	public static function internal_error(): self {
		return new self(
			self::OUTCOME_INTERNAL_ERROR,
			500,
			Localization::translate( 'An internal error occurred. Please try again.' )
		);
	}

	/**
	 * Returns safe outcome constant.
	 *
	 * @return string
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return $this->http_status;
	}

	/**
	 * Returns safe localized visitor message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Returns safe field-level validation errors.
	 *
	 * @return array<string, string>
	 */
	public function field_errors(): array {
		return $this->field_errors;
	}

	/**
	 * Returns canonical slot UUID if applicable.
	 *
	 * @return string|null
	 */
	public function slot_id(): ?string {
		return $this->slot_id;
	}

	/**
	 * Returns whether booking succeeded (Didar Deal ID confirmed).
	 *
	 * @return bool
	 */
	public function is_booked(): bool {
		return self::OUTCOME_BOOKED === $this->outcome;
	}

	/**
	 * Returns whether the local booked DB transition persisted cleanly.
	 *
	 * @return bool
	 */
	public function is_local_persisted(): bool {
		return $this->local_persisted;
	}

	/**
	 * Returns whether the slot remains booking_in_progress awaiting recovery to needs_review_locked.
	 *
	 * @return bool
	 */
	public function requires_recovery(): bool {
		return $this->requires_recovery;
	}

	/**
	 * Serializes a public REST-safe payload omitting all CRM IDs, tokens, and customer data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_public_array(): array {
		if ( $this->is_booked() ) {
			return [
				'submission' => self::OUTCOME_BOOKED,
				'message'    => $this->message,
			];
		}

		$data = [] === $this->field_errors ? [] : [ 'fields' => $this->field_errors ];

		return SafeErrorEnvelope::make(
			$this->outcome,
			$this->message,
			$this->http_status,
			$data
		)->to_array();
	}
}
