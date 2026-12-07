<?php
/**
 * Baseline v1 schema migration creating all 14 custom InnoDB utf8mb4 tables and exact indexes/constraints.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Creates the complete Release 1 custom-table baseline documented in database-design.md and calendar-versioning.md.
 */
final class MigrationV1Baseline implements SchemaMigrationInterface {

	/**
	 * Returns migration version 1.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Returns migration description.
	 *
	 * @return string
	 */
	public function description(): string {
		return 'Release 1 baseline InnoDB utf8mb4 schema for Mahan Clinic Booking';
	}

	/**
	 * Returns the deterministic SHA-256 checksum across all canonical baseline DDL statements.
	 *
	 * @return string
	 */
	public function checksum(): string {
		$canonical = [];

		foreach ( self::canonical_table_definitions() as $suffix => $sql_template ) {
			$canonical[] = $suffix . ':' . trim( $sql_template );
		}

		return hash( 'sha256', implode( "\n", $canonical ) );
	}

	/**
	 * Executes idempotent CREATE TABLE IF NOT EXISTS statements for all 14 baseline tables.
	 *
	 * @param SchemaMigrationContext $context Migration execution context.
	 * @return void
	 */
	public function up( SchemaMigrationContext $context ): void {
		$connection      = $context->connection();
		$charset_collate = $context->charset_collate_clause();

		foreach ( self::canonical_table_definitions() as $suffix => $sql_template ) {
			$prefixed_table = $context->table( $suffix );
			$sql            = str_replace(
				[ '{table}', '{charset_collate}' ],
				[ $prefixed_table, $charset_collate ],
				$sql_template
			);

			$connection->query( $sql );
		}
	}

	/**
	 * Returns canonical SQL DDL templates keyed by unprefixed table suffix.
	 *
	 * @return array<string, string>
	 */
	public static function canonical_table_definitions(): array {
		return [
			'mc_doctors'                => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`doctor_id` BINARY(16) NOT NULL,
				`name_fa` VARCHAR(191) NOT NULL,
				`name_ar` VARCHAR(191) NOT NULL,
				`name_en` VARCHAR(191) NOT NULL,
				`is_active` TINYINT(1) NOT NULL DEFAULT 1,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`doctor_id`),
				KEY `active` (`is_active`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_services'               => "CREATE TABLE IF NOT EXISTS `{table}` (
				`service_id` BINARY(16) NOT NULL,
				`name_fa` VARCHAR(191) NOT NULL,
				`name_ar` VARCHAR(191) NOT NULL,
				`name_en` VARCHAR(191) NOT NULL,
				`is_active` TINYINT(1) NOT NULL DEFAULT 1,
				`gender_rule` ENUM('any','male','female') NOT NULL DEFAULT 'any',
				`min_age` SMALLINT UNSIGNED NULL,
				`max_age` SMALLINT UNSIGNED NULL,
				`fields_json` LONGTEXT NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`service_id`),
				KEY `active` (`is_active`)
			) ENGINE=InnoDB {charset_collate}",

			'mc_service_doctors'        => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`service_id` BINARY(16) NOT NULL,
				`doctor_id` BINARY(16) NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`service_id`, `doctor_id`),
				KEY `doctor_service` (`doctor_id`, `service_id`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_scheduling_settings'    => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`settings_id` TINYINT UNSIGNED NOT NULL,
				`duration_minutes` TINYINT UNSIGNED NOT NULL,
				`day_start` TIME NOT NULL,
				`day_end` TIME NOT NULL,
				`site_timezone` VARCHAR(64) NOT NULL,
				`revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`settings_id`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_booking_terms_settings' => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`settings_id` TINYINT UNSIGNED NOT NULL,
				`terms_fa` LONGTEXT NOT NULL,
				`terms_ar` LONGTEXT NOT NULL,
				`terms_en` LONGTEXT NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`settings_id`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_calendar_revisions'     => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`doctor_id` BINARY(16) NOT NULL,
				`revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
				`scheduling_revision` BIGINT UNSIGNED NOT NULL,
				`updated_by_user_id` BIGINT UNSIGNED NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`doctor_id`),
				KEY `revision` (`revision`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_doctor_slots'           => "CREATE TABLE IF NOT EXISTS `{table}` (
				`slot_id` BINARY(16) NOT NULL,
				`doctor_id` BINARY(16) NOT NULL,
				`local_date` DATE NOT NULL,
				`local_start_time` TIME NOT NULL,
				`starts_at_utc` DATETIME(6) NOT NULL,
				`ends_at_utc` DATETIME(6) NOT NULL,
				`state` ENUM('available','unavailable','booking_in_progress','booked','needs_review_locked') NOT NULL DEFAULT 'available',
				`enabled` TINYINT(1) NOT NULL DEFAULT 1,
				`commit_token_hash` BINARY(32) NULL,
				`commit_started_at` DATETIME(6) NULL,
				`commit_expires_at` DATETIME(6) NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`slot_id`),
				UNIQUE KEY `doctor_starts_at` (`doctor_id`, `starts_at_utc`),
				KEY `public` (`doctor_id`, `local_date`, `enabled`, `state`, `local_start_time`),
				KEY `past` (`ends_at_utc`),
				KEY `commit_expiry` (`state`, `commit_expires_at`)
			) ENGINE=InnoDB {charset_collate}",

			'mc_hold_contexts'          => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`context_hash` BINARY(32) NOT NULL,
				`current_slot_id` BINARY(16) NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`context_hash`),
				KEY `current_slot` (`current_slot_id`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_slot_holds'             => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`slot_id` BINARY(16) NOT NULL,
				`context_hash` BINARY(32) NOT NULL,
				`hold_token_hash` BINARY(32) NOT NULL,
				`issued_at` DATETIME(6) NOT NULL,
				`expires_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`slot_id`),
				UNIQUE KEY `context_hash` (`context_hash`),
				KEY `expiry` (`expires_at`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_calendar_drafts'        => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`draft_id` BINARY(16) NOT NULL,
				`doctor_id` BINARY(16) NOT NULL,
				`owner_user_id` BIGINT UNSIGNED NOT NULL,
				`tab_nonce_hash` BINARY(32) NOT NULL,
				`base_revision` BIGINT UNSIGNED NOT NULL,
				`base_scheduling_revision` BIGINT UNSIGNED NOT NULL,
				`draft_revision` BIGINT UNSIGNED NOT NULL DEFAULT 1,
				`selection_json` LONGTEXT NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				`expires_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`draft_id`),
				UNIQUE KEY `owner_doctor_tab` (`owner_user_id`, `doctor_id`, `tab_nonce_hash`),
				KEY `owner_doctor` (`owner_user_id`, `doctor_id`, `updated_at`),
				KEY `expires` (`expires_at`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_booked_tombstones'      => "CREATE TABLE IF NOT EXISTS `{table}` (
				`tombstone_id` BINARY(16) NOT NULL,
				`slot_id` BINARY(16) NOT NULL,
				`doctor_id` BINARY(16) NULL,
				`service_id` BINARY(16) NULL,
				`doctor_name_fa` VARCHAR(191) NOT NULL,
				`doctor_name_ar` VARCHAR(191) NOT NULL,
				`doctor_name_en` VARCHAR(191) NOT NULL,
				`service_name_fa` VARCHAR(191) NULL,
				`service_name_ar` VARCHAR(191) NULL,
				`service_name_en` VARCHAR(191) NULL,
				`starts_at_utc` DATETIME(6) NOT NULL,
				`ends_at_utc` DATETIME(6) NOT NULL,
				`terminal_state` ENUM('booked','needs_review_locked') NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`tombstone_id`),
				UNIQUE KEY `slot_id` (`slot_id`),
				KEY `cleanup` (`ends_at_utc`)
			) ENGINE=InnoDB {charset_collate}",

			'mc_didar_settings'         => "CREATE TABLE IF NOT EXISTS `{table}` (
				`settings_id` TINYINT UNSIGNED NOT NULL,
				`is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
				`base_url` VARCHAR(255) NOT NULL DEFAULT '',
				`api_key_ciphertext` LONGBLOB NOT NULL,
				`key_version` SMALLINT UNSIGNED NOT NULL,
				`owner_id` VARCHAR(64) NOT NULL DEFAULT '',
				`pipeline_id` VARCHAR(64) NOT NULL DEFAULT '',
				`stage_id` VARCHAR(64) NOT NULL DEFAULT '',
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`settings_id`)
			) ENGINE=InnoDB {charset_collate}",

			'mc_didar_field_map'        => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`local_key` VARCHAR(100) NOT NULL,
				`didar_key` VARCHAR(191) NOT NULL,
				`expected_type` VARCHAR(32) NOT NULL,
				`is_required` TINYINT(1) NOT NULL DEFAULT 1,
				`verified_at` DATETIME(6) NOT NULL,
				`created_at` DATETIME(6) NOT NULL,
				`updated_at` DATETIME(6) NOT NULL,
				PRIMARY KEY (`local_key`),
				UNIQUE KEY `didar_key` (`didar_key`)
			) ENGINE=InnoDB {charset_collate}',

			'mc_schema_migrations'      => 'CREATE TABLE IF NOT EXISTS `{table}` (
				`version` INT UNSIGNED NOT NULL,
				`applied_at` DATETIME(6) NOT NULL,
				`checksum` CHAR(64) NOT NULL,
				PRIMARY KEY (`version`)
			) ENGINE=InnoDB {charset_collate}',
		];
	}
}
