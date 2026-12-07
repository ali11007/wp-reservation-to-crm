<?php
/**
 * Public-safe booking integration readiness DTO exposing only boolean enablement and generic unavailable status (SEC-005).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

/**
 * Exposes public booking availability status without leaking Didar settings, keys, field names, or mapping IDs.
 */
final class PublicIntegrationReadiness {

	/**
	 * Public status when integration settings and all required fixed mappings are ready.
	 *
	 * @var string
	 */
	public const STATUS_READY = 'ready';

	/**
	 * Public status when integration is disabled, incomplete, or missing compatible fixed mappings.
	 *
	 * @var string
	 */
	public const STATUS_BOOKING_UNAVAILABLE = 'booking_unavailable';

	/**
	 * Whether public booking and holds may proceed.
	 *
	 * @var bool
	 */
	private bool $is_booking_enabled;

	/**
	 * Public status string ('ready' or 'booking_unavailable').
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Constructor.
	 *
	 * @param bool $is_booking_enabled Whether public booking is enabled and configuration-ready.
	 */
	public function __construct( bool $is_booking_enabled ) {
		$this->is_booking_enabled = $is_booking_enabled;
		$this->status             = $is_booking_enabled ? self::STATUS_READY : self::STATUS_BOOKING_UNAVAILABLE;
	}

	/**
	 * Returns whether public booking and holds may proceed.
	 *
	 * @return bool
	 */
	public function is_booking_enabled(): bool {
		return $this->is_booking_enabled;
	}

	/**
	 * Returns public-safe status code without any Didar metadata or mapping identifiers.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Serializes the public readiness payload containing zero Didar secrets or mapping IDs.
	 *
	 * @return array{is_booking_enabled:bool,status:string}
	 */
	public function to_array(): array {
		return [
			'is_booking_enabled' => $this->is_booking_enabled,
			'status'             => $this->status,
		];
	}
}
