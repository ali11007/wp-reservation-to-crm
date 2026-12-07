<?php
/**
 * Non-autoloaded custom-table repository for mc_didar_settings (DB / SEC-005 / ADR-010).
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Persists encrypted Didar settings in custom table mc_didar_settings (never autoloaded in wp_options).
 */
final class DidarSettingsRepository {

	/**
	 * Allowlisted columns of mc_didar_settings (no SourceId).
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`settings_id`, `is_enabled`, `base_url`, `api_key_ciphertext`, `key_version`, `owner_id`, `pipeline_id`, `stage_id`, `created_at`, `updated_at`';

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
	 * Loads the singleton mc_didar_settings row, or null when unconfigured.
	 *
	 * @return DidarSettingsRecord|null
	 */
	public function get(): ?DidarSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_settings' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `settings_id` = ?",
			[ DidarSettingsRecord::SETTINGS_ID ]
		);

		return [] === $rows ? null : DidarSettingsRecord::from_row( $rows[0] );
	}

	/**
	 * Locks the singleton mc_didar_settings row FOR UPDATE.
	 *
	 * @return DidarSettingsRecord|null
	 */
	public function lock_for_update(): ?DidarSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_settings' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `settings_id` = ? FOR UPDATE",
			[ DidarSettingsRecord::SETTINGS_ID ]
		);

		return [] === $rows ? null : DidarSettingsRecord::from_row( $rows[0] );
	}

	/**
	 * Upserts validated Didar settings with encrypted API key ciphertext in mc_didar_settings.
	 *
	 * @param DidarSettingsRecord $record Validated settings record.
	 * @return DidarSettingsRecord
	 */
	public function save( DidarSettingsRecord $record ): DidarSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_settings' );
		$this->connection->execute(
			"INSERT INTO `{$table}` (`settings_id`, `is_enabled`, `base_url`, `api_key_ciphertext`, `key_version`, `owner_id`, `pipeline_id`, `stage_id`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE `is_enabled` = VALUES(`is_enabled`), `base_url` = VALUES(`base_url`), `api_key_ciphertext` = VALUES(`api_key_ciphertext`), `key_version` = VALUES(`key_version`), `owner_id` = VALUES(`owner_id`), `pipeline_id` = VALUES(`pipeline_id`), `stage_id` = VALUES(`stage_id`), `updated_at` = UTC_TIMESTAMP(6)",
			[
				DidarSettingsRecord::SETTINGS_ID,
				$record->is_enabled() ? 1 : 0,
				$record->base_url(),
				$record->api_key_ciphertext(),
				$record->key_version(),
				$record->owner_id(),
				$record->pipeline_id(),
				$record->stage_id(),
			]
		);

		return $this->get() ?? $record;
	}
}
