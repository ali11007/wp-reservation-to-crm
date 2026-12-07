<?php
/**
 * Immutable 30-local-date generated candidate grid including omitted DST gap/fold positions.
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Holds generated GridSlotCandidate positions across the 30-day horizon and records omitted DST transitions.
 */
final class GeneratedGrid {

	/**
	 * Validated 30-local-date horizon.
	 *
	 * @var LocalHorizon
	 */
	private LocalHorizon $horizon;

	/**
	 * Global grid configuration.
	 *
	 * @var GridConfiguration
	 */
	private GridConfiguration $configuration;

	/**
	 * Valid candidates indexed by 'YYYY-MM-DD HH:mm'.
	 *
	 * @var array<string, GridSlotCandidate>
	 */
	private array $candidates_by_key;

	/**
	 * Omitted DST gap/fold positions for administrator visibility (TZ §3).
	 *
	 * @var array<int, array{local_date:string,local_time:string,reason:string}>
	 */
	private array $omitted_dst_positions;

	/**
	 * Constructor.
	 *
	 * @param LocalHorizon                                                         $horizon               30-day local horizon.
	 * @param GridConfiguration                                                    $configuration         Global grid settings.
	 * @param GridSlotCandidate[]                                                  $candidates            Ordered valid candidates.
	 * @param array<int, array{local_date:string,local_time:string,reason:string}> $omitted_dst_positions Omitted DST gaps/folds.
	 */
	public function __construct(
		LocalHorizon $horizon,
		GridConfiguration $configuration,
		array $candidates,
		array $omitted_dst_positions = []
	) {
		$indexed = [];
		foreach ( $candidates as $candidate ) {
			$indexed[ $candidate->position_key() ] = $candidate;
		}

		$this->horizon               = $horizon;
		$this->configuration         = $configuration;
		$this->candidates_by_key     = $indexed;
		$this->omitted_dst_positions = array_values( $omitted_dst_positions );
	}

	/**
	 * Returns the 30-local-date horizon.
	 *
	 * @return LocalHorizon
	 */
	public function horizon(): LocalHorizon {
		return $this->horizon;
	}

	/**
	 * Returns the global grid configuration.
	 *
	 * @return GridConfiguration
	 */
	public function configuration(): GridConfiguration {
		return $this->configuration;
	}

	/**
	 * Returns all ordered valid candidate slots across the 30-day horizon.
	 *
	 * @return GridSlotCandidate[]
	 */
	public function candidates(): array {
		return array_values( $this->candidates_by_key );
	}

	/**
	 * Returns omitted DST gap/fold positions with transition reason ('dst_gap' or 'dst_fold').
	 *
	 * @return array<int, array{local_date:string,local_time:string,reason:string}>
	 */
	public function omitted_dst_positions(): array {
		return $this->omitted_dst_positions;
	}

	/**
	 * Finds a valid candidate by local date and HH:mm time, or null when absent/omitted.
	 *
	 * @param string $local_date Gregorian YYYY-MM-DD local date.
	 * @param string $local_time 24-hour HH:mm local time.
	 * @return GridSlotCandidate|null
	 */
	public function find_candidate( string $local_date, string $local_time ): ?GridSlotCandidate {
		return $this->candidates_by_key[ trim( $local_date ) . ' ' . trim( $local_time ) ] ?? null;
	}

	/**
	 * Checks whether a local date/time position is a valid generated candidate.
	 *
	 * @param string $local_date Gregorian YYYY-MM-DD local date.
	 * @param string $local_time 24-hour HH:mm local time.
	 * @return bool
	 */
	public function has_candidate( string $local_date, string $local_time ): bool {
		return null !== $this->find_candidate( $local_date, $local_time );
	}
}
