<?php
/**
 * Persistence repository for singleton mc_booking_terms_settings.
 *
 * @package MahanClinic\Booking\Booking\Terms
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Terms;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Reads and upserts plain-text booking terms in mc_booking_terms_settings without storing acceptance history.
 */
final class BookingTermsRepository {

	/**
	 * Allowlisted columns of mc_booking_terms_settings.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`settings_id`, `terms_fa`, `terms_ar`, `terms_en`, `created_at`, `updated_at`';

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * UTC session guard.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Active queryable connection.
	 * @param NonSecretConfig|null                 $config     Optional NonSecretConfig override.
	 * @param UtcSessionGuard|null                 $utc_guard  Optional UtcSessionGuard override.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		?NonSecretConfig $config = null,
		?UtcSessionGuard $utc_guard = null
	) {
		$this->connection = $connection;
		$this->config     = $config ?? new NonSecretConfig();
		$this->utc_guard  = $utc_guard ?? new UtcSessionGuard();
	}

	/**
	 * Loads the singleton booking terms row, or null when unconfigured.
	 *
	 * @return BookingTermsRecord|null
	 */
	public function get(): ?BookingTermsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_booking_terms_settings' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `settings_id` = ?",
			[ BookingTermsRecord::SETTINGS_ID ]
		);

		return [] === $rows ? null : BookingTermsRecord::from_row( $rows[0] );
	}

	/**
	 * Upserts plain-text booking terms for fa, ar, and en.
	 *
	 * @param string $terms_fa Persian terms.
	 * @param string $terms_ar Arabic terms.
	 * @param string $terms_en English terms.
	 * @return BookingTermsRecord
	 */
	public function save( string $terms_fa, string $terms_ar, string $terms_en ): BookingTermsRecord {
		$now_utc = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$record  = new BookingTermsRecord( $terms_fa, $terms_ar, $terms_en, $now_utc, $now_utc );

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_booking_terms_settings' );
		$this->connection->execute(
			"INSERT INTO `{$table}` (`settings_id`, `terms_fa`, `terms_ar`, `terms_en`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE `terms_fa` = VALUES(`terms_fa`), `terms_ar` = VALUES(`terms_ar`), `terms_en` = VALUES(`terms_en`), `updated_at` = UTC_TIMESTAMP(6)",
			[
				BookingTermsRecord::SETTINGS_ID,
				$record->terms_fa(),
				$record->terms_ar(),
				$record->terms_en(),
			]
		);

		return $this->get() ?? $record;
	}
}
