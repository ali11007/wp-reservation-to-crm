<?php
/**
 * Strict administrator request DTO for confirming UTC-preserving timezone migration (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Enforces explicit boolean `confirm_migration` and optional preview-target timezone & CAS revision checks.
 */
final class ConfirmTimezoneMigrationRequest {

	/**
	 * Strict boolean confirmation flag.
	 *
	 * @var bool
	 */
	private bool $confirm_migration;

	/**
	 * Optional CAS scheduling revision reviewed during preview.
	 *
	 * @var int|null
	 */
	private ?int $expected_scheduling_revision;

	/**
	 * Optional previewed target WordPress IANA timezone identifier for anti-drift verification.
	 *
	 * @var string|null
	 */
	private ?string $target_wp_timezone;

	/**
	 * Constructor.
	 *
	 * @param bool        $confirm_migration            Explicit migration confirmation flag.
	 * @param int|null    $expected_scheduling_revision Optional CAS scheduling revision.
	 * @param string|null $target_wp_timezone           Optional previewed target WordPress timezone.
	 */
	public function __construct(
		bool $confirm_migration,
		?int $expected_scheduling_revision,
		?string $target_wp_timezone
	) {
		$this->confirm_migration            = $confirm_migration;
		$this->expected_scheduling_revision = $expected_scheduling_revision;
		$this->target_wp_timezone           = $target_wp_timezone;
	}

	/**
	 * Parses and validates timezone migration confirmation payload strictly.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws AdminInputValidationException When fields violate schema constraints.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys(
			[
				'confirm_migration',
				'expected_scheduling_revision',
				'target_wp_timezone',
			]
		);

		$confirm_migration = $input->optional_bool( 'confirm_migration', false );
		$expected_revision = $input->optional_nullable_int( 'expected_scheduling_revision' );
		$target_timezone   = $input->optional_string( 'target_wp_timezone' );

		if ( null !== $target_timezone ) {
			$target_timezone = trim( $target_timezone );
			if ( '' === $target_timezone ) {
				throw new AdminInputValidationException( 'Parameter "target_wp_timezone" cannot be empty when provided.', 'mc_admin_invalid_input', 400, 'target_wp_timezone' );
			}
		}

		return new self( $confirm_migration, $expected_revision, $target_timezone );
	}

	/**
	 * Returns explicit confirmation boolean.
	 *
	 * @return bool
	 */
	public function confirm_migration(): bool {
		return $this->confirm_migration;
	}

	/**
	 * Returns optional CAS scheduling revision.
	 *
	 * @return int|null
	 */
	public function expected_scheduling_revision(): ?int {
		return $this->expected_scheduling_revision;
	}

	/**
	 * Returns optional previewed target WordPress timezone identifier.
	 *
	 * @return string|null
	 */
	public function target_wp_timezone(): ?string {
		return $this->target_wp_timezone;
	}
}
