<?php
/**
 * Immutable global scheduling settings entity matching mc_scheduling_settings singleton row.
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Represents singleton mc_scheduling_settings configuration, timezone mirror, and global scheduling revision.
 */
final class SchedulingSettingsRecord {

	/**
	 * Singleton row ID in mc_scheduling_settings.
	 *
	 * @var int
	 */
	public const SETTINGS_ID = 1;

	/**
	 * Validated global grid configuration.
	 *
	 * @var GridConfiguration
	 */
	private GridConfiguration $grid;

	/**
	 * Cached IANA WordPress site timezone mirror.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Global scheduling revision counter (>= 1).
	 *
	 * @var int
	 */
	private int $revision;

	/**
	 * Explicit UTC creation instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * Explicit UTC update instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param GridConfiguration $grid          Validated grid configuration.
	 * @param string            $site_timezone Validated site timezone mirror identifier.
	 * @param int               $revision      Global revision (>= 1).
	 * @param DateTimeImmutable $created_at    UTC creation timestamp.
	 * @param DateTimeImmutable $updated_at    UTC update timestamp.
	 * @throws SchedulingSettingsException When revision < 1 or site_timezone is empty.
	 */
	public function __construct(
		GridConfiguration $grid,
		string $site_timezone,
		int $revision,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		$trimmed_tz = trim( $site_timezone );
		if ( '' === $trimmed_tz || strlen( $trimmed_tz ) > 64 ) {
			throw new SchedulingSettingsException( 'Scheduling site_timezone mirror must be between 1 and 64 characters.' );
		}

		if ( $revision < 1 ) {
			throw new SchedulingSettingsException( 'Global scheduling revision must be at least 1.' );
		}

		$utc                 = new DateTimeZone( 'UTC' );
		$this->grid          = $grid;
		$this->site_timezone = $trimmed_tz;
		$this->revision      = $revision;
		$this->created_at    = $created_at->setTimezone( $utc );
		$this->updated_at    = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a SchedulingSettingsRecord from an associative mc_scheduling_settings database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws SchedulingSettingsException When required columns are missing.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'duration_minutes', 'day_start', 'day_end', 'site_timezone', 'revision', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new SchedulingSettingsException( sprintf( 'Missing required mc_scheduling_settings column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$grid = new GridConfiguration(
			(int) $row['duration_minutes'],
			(string) $row['day_start'],
			(string) $row['day_end']
		);

		return new self(
			$grid,
			(string) $row['site_timezone'],
			(int) $row['revision'],
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
		);
	}

	/**
	 * Returns validated GridConfiguration object.
	 *
	 * @return GridConfiguration
	 */
	public function grid(): GridConfiguration {
		return $this->grid;
	}

	/**
	 * Returns slot duration in minutes.
	 *
	 * @return int
	 */
	public function duration_minutes(): int {
		return $this->grid->duration_minutes();
	}

	/**
	 * Returns normalized 24-hour day start (HH:mm).
	 *
	 * @return string
	 */
	public function day_start_hm(): string {
		return $this->grid->day_start_hm();
	}

	/**
	 * Returns normalized 24-hour day end (HH:mm).
	 *
	 * @return string
	 */
	public function day_end_hm(): string {
		return $this->grid->day_end_hm();
	}

	/**
	 * Returns stored WordPress site IANA timezone mirror identifier.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns global scheduling revision.
	 *
	 * @return int
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Returns UTC creation timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Checks whether candidate GridConfiguration matches the currently saved global grid settings.
	 *
	 * @param GridConfiguration $other Candidate grid configuration.
	 * @return bool
	 */
	public function equals_grid( GridConfiguration $other ): bool {
		return $this->grid->duration_minutes() === $other->duration_minutes()
			&& $this->grid->day_start_hm() === $other->day_start_hm()
			&& $this->grid->day_end_hm() === $other->day_end_hm();
	}
}
