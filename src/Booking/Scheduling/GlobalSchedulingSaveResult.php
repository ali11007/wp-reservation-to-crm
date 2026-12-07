<?php
/**
 * Immutable outcome of saving global scheduling settings and applying impact resets (IMP-015).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Booking\Slots\InvalidationResult;

/**
 * Reports updated global scheduling settings, invalidation outcome, and affected doctor IDs.
 */
final class GlobalSchedulingSaveResult {

	/**
	 * Saved or unchanged global scheduling settings record.
	 *
	 * @var SchedulingSettingsRecord
	 */
	private SchedulingSettingsRecord $settings;

	/**
	 * Whether configuration state or revisions changed.
	 *
	 * @var bool
	 */
	private bool $changed;

	/**
	 * Impact warning/metrics evaluated for the operation.
	 *
	 * @var GlobalSchedulingImpactWarning
	 */
	private GlobalSchedulingImpactWarning $warning;

	/**
	 * Shared invalidation result when an existing grid was changed, or null on initial setup / no-op.
	 *
	 * @var InvalidationResult|null
	 */
	private ?InvalidationResult $invalidation;

	/**
	 * Constructor.
	 *
	 * @param SchedulingSettingsRecord      $settings     Saved settings record.
	 * @param bool                          $changed      Whether persistence changed.
	 * @param GlobalSchedulingImpactWarning $warning      Evaluated impact warning.
	 * @param InvalidationResult|null       $invalidation Shared invalidation outcome or null.
	 */
	public function __construct(
		SchedulingSettingsRecord $settings,
		bool $changed,
		GlobalSchedulingImpactWarning $warning,
		?InvalidationResult $invalidation = null
	) {
		$this->settings     = $settings;
		$this->changed      = $changed;
		$this->warning      = $warning;
		$this->invalidation = $invalidation;
	}

	/**
	 * Returns saved scheduling settings record.
	 *
	 * @return SchedulingSettingsRecord
	 */
	public function settings(): SchedulingSettingsRecord {
		return $this->settings;
	}

	/**
	 * Returns whether settings or availability changed.
	 *
	 * @return bool
	 */
	public function changed(): bool {
		return $this->changed;
	}

	/**
	 * Returns impact warning summary.
	 *
	 * @return GlobalSchedulingImpactWarning
	 */
	public function warning(): GlobalSchedulingImpactWarning {
		return $this->warning;
	}

	/**
	 * Returns shared invalidation outcome if slot resets ran, or null on no-op/initial creation.
	 *
	 * @return InvalidationResult|null
	 */
	public function invalidation(): ?InvalidationResult {
		return $this->invalidation;
	}

	/**
	 * Returns resulting global scheduling revision.
	 *
	 * @return int
	 */
	public function new_global_revision(): int {
		return $this->settings->revision();
	}

	/**
	 * Returns deduplicated sorted binary doctor IDs whose calendar revision was incremented.
	 *
	 * @return string[]
	 */
	public function affected_doctor_ids(): array {
		return null === $this->invalidation ? [] : $this->invalidation->affected_doctor_ids();
	}
}
