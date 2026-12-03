# Data Model and Storage Design

**Last updated:** 2026-12-03
**Normative protocols:** [atomic holds](atomic-hold-protocol.md), [calendar versioning/drafts](calendar-versioning.md), and [slot state machine](slot-state-machine.md).

## Platform, migration, and relationship policy

Release 1 supports MySQL 5.7+ or MariaDB 10.3+, with **InnoDB** required for every plugin table and `utf8mb4`. WordPress currently recommends newer servers, but this conservative baseline avoids partial indexes, `SKIP LOCKED`, CTEs, JSON indexes, generated-column uniqueness, and modern `CHECK` enforcement. All plugin tables use `$wpdb->prefix` and `$wpdb->get_charset_collate()`. Activation/upgrade refuses an unsupported server or non-InnoDB custom table; multiple PHP workers/app servers are expected.

`dbDelta()` may create simple tables/indexes but is not relied on for foreign keys, drops/renames, data backfills, or complex alters. `mc_schema_version` is an integer option. `mc_schema_migrations(version PK, applied_at DATETIME(6), checksum CHAR(64))` records ordered, idempotent explicit upgrades. Do not declare database foreign keys: WordPress prefix/multisite migration and `dbDelta()` make application-managed UUID relationships the deliberate policy. Parent existence is validated in the same transaction; deletion is an ordered domain operation, never cascade.

All instants are UTC `DATETIME(6)`. Slots additionally retain site-timezone-derived `local_date`/`local_start_time` for grid queries; UI/Jalali formatting is outside SQL. UUIDs are `BINARY(16)` in RFC-4122 network-byte-order and APIs use canonical strings. `BIGINT UNSIGNED` WP user IDs are application-managed relationships. No table stores customer/patient information, Deal IDs/payloads, or permanent booking history.

## Complete tables

Unless individually stated, every listed timestamp is `DATETIME(6) NOT NULL`, UUID is `BINARY(16) NOT NULL`, boolean is `TINYINT(1) NOT NULL DEFAULT 1`, and text names are `VARCHAR(191) NOT NULL`. Every state/boolean/date relationship is validated by the locked domain operation; baseline MySQL/MariaDB `CHECK` is not used. The following is the exact data dictionary (the summary table then states indexes and lifecycle):

- `mc_doctors`: `doctor_id BINARY(16) NOT NULL`, three name columns, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_at`, `updated_at`.
- `mc_services`: `service_id BINARY(16) NOT NULL`, three name columns, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `gender_rule ENUM('any','male','female') NOT NULL DEFAULT 'any'`, `min_age SMALLINT UNSIGNED NULL`, `max_age SMALLINT UNSIGNED NULL`, `fields_json LONGTEXT NOT NULL`, timestamps.
- `mc_service_doctors`: `service_id BINARY(16) NOT NULL`, `doctor_id BINARY(16) NOT NULL`, timestamps.
- `mc_scheduling_settings`: `settings_id TINYINT UNSIGNED NOT NULL`, `duration_minutes TINYINT UNSIGNED NOT NULL`, `day_start TIME NOT NULL`, `day_end TIME NOT NULL`, `site_timezone VARCHAR(64) NOT NULL`, `revision BIGINT UNSIGNED NOT NULL DEFAULT 1`, timestamps.
- `mc_booking_terms_settings`: `settings_id TINYINT UNSIGNED NOT NULL`, `terms_fa/terms_ar/terms_en LONGTEXT NOT NULL`, timestamps.
- `mc_calendar_revisions`: `doctor_id BINARY(16) NOT NULL`, `revision BIGINT UNSIGNED NOT NULL DEFAULT 1`, `scheduling_revision BIGINT UNSIGNED NOT NULL`, `updated_by_user_id BIGINT UNSIGNED NULL`, `updated_at DATETIME(6) NOT NULL`.
- `mc_doctor_slots`: `slot_id BINARY(16) NOT NULL`, `doctor_id BINARY(16) NOT NULL`, `local_date DATE NOT NULL`, `local_start_time TIME NOT NULL`, `starts_at_utc/ends_at_utc DATETIME(6) NOT NULL`, `state ENUM('available','unavailable','booking_in_progress','booked','needs_review_locked') NOT NULL DEFAULT 'available'`, `enabled TINYINT(1) NOT NULL DEFAULT 1`, `commit_token_hash BINARY(32) NULL`, `commit_started_at/commit_expires_at DATETIME(6) NULL`, timestamps.
- `mc_hold_contexts`: `context_hash BINARY(32) NOT NULL`, `current_slot_id BINARY(16) NULL`, timestamps.
- `mc_slot_holds`: `slot_id BINARY(16) NOT NULL`, `context_hash BINARY(32) NOT NULL`, `hold_token_hash BINARY(32) NOT NULL`, `issued_at/expires_at DATETIME(6) NOT NULL`.
- `mc_calendar_drafts`: `draft_id BINARY(16) NOT NULL`, `doctor_id BINARY(16) NOT NULL`, `owner_user_id BIGINT UNSIGNED NOT NULL`, `tab_nonce_hash BINARY(32) NOT NULL`, `base_revision/base_scheduling_revision/draft_revision BIGINT UNSIGNED NOT NULL`, `selection_json LONGTEXT NOT NULL`, timestamps plus `expires_at DATETIME(6) NOT NULL`.
- `mc_booked_tombstones`: `tombstone_id BINARY(16) NOT NULL`, `slot_id BINARY(16) NOT NULL`, `doctor_id/service_id BINARY(16) NULL`, three doctor name columns, three nullable service name columns, `starts_at_utc/ends_at_utc DATETIME(6) NOT NULL`, `terminal_state ENUM('booked','needs_review_locked') NOT NULL`, `created_at DATETIME(6) NOT NULL`.
- `mc_didar_settings`: `settings_id TINYINT UNSIGNED NOT NULL`, `is_enabled TINYINT(1) NOT NULL DEFAULT 0`, `base_url VARCHAR(255) NOT NULL DEFAULT ''`, `api_key_ciphertext LONGBLOB NOT NULL`, `key_version SMALLINT UNSIGNED NOT NULL`, `owner_id/pipeline_id/stage_id VARCHAR(64) NOT NULL DEFAULT ''`, timestamps.
- `mc_didar_field_map`: `local_key VARCHAR(100) NOT NULL`, `didar_key VARCHAR(191) NOT NULL`, `expected_type VARCHAR(32) NOT NULL`, `is_required TINYINT(1) NOT NULL DEFAULT 1`, `verified_at DATETIME(6) NOT NULL`, timestamps.
- `mc_schema_migrations`: `version INT UNSIGNED NOT NULL`, `applied_at DATETIME(6) NOT NULL`, `checksum CHAR(64) NOT NULL`.

| Table | Columns, constraints, and indexes | Purpose / retention |
| --- | --- | --- |
| `mc_doctors` | `doctor_id BINARY(16) PK`; `name_fa/name_ar/name_en VARCHAR(191) NOT NULL`; `is_active TINYINT(1) NOT NULL DEFAULT 1`; `created_at/updated_at DATETIME(6) NOT NULL`; `KEY active(is_active)`. | Immutable generated ID. Deactivation preserves config; deletion creates required tombstones then removes configuration/unbooked slots. |
| `mc_services` | `service_id BINARY(16) PK`; 3 names; `is_active`; `gender_rule ENUM('any','male','female') NOT NULL`; `min_age/max_age SMALLINT UNSIGNED NULL`; `fields_json LONGTEXT NOT NULL`; timestamps; `KEY active`. Application validation ensures age range/canonical keys. | Service configuration only. |
| `mc_service_doctors` | `service_id BINARY(16) NOT NULL`, `doctor_id BINARY(16) NOT NULL`, timestamps; `PRIMARY KEY(service_id,doctor_id)`, `KEY doctor_service(doctor_id,service_id)`. | Application-managed M:N; removal locks/invalidate affected holds. |
| `mc_scheduling_settings` | `settings_id TINYINT UNSIGNED PK` (must be 1); `duration_minutes TINYINT UNSIGNED`; `day_start/day_end TIME`; `site_timezone VARCHAR(64)`; `revision BIGINT UNSIGNED NOT NULL DEFAULT 1`; timestamps. | Singleton grid authority; app validates 30–90/minute/divisibility rules. |
| `mc_booking_terms_settings` | `settings_id TINYINT UNSIGNED PK`; `terms_fa/terms_ar/terms_en LONGTEXT NOT NULL`; timestamps. | Plain text; no acceptance storage. |
| `mc_calendar_revisions` | `doctor_id BINARY(16) PK`; `revision BIGINT UNSIGNED NOT NULL DEFAULT 1`; `scheduling_revision BIGINT UNSIGNED NOT NULL`; `updated_by_user_id BIGINT UNSIGNED NULL`; `updated_at DATETIME(6)`; `KEY revision(revision)`. | Optimistic version resource. |
| `mc_doctor_slots` | `slot_id BINARY(16) PK`; `doctor_id BINARY(16) NOT NULL`; `local_date DATE`; `local_start_time TIME`; `starts_at_utc/ends_at_utc DATETIME(6)`; `state ENUM('available','unavailable','booking_in_progress','booked','needs_review_locked') NOT NULL`; `enabled TINYINT(1) NOT NULL DEFAULT 1`; nullable `commit_token_hash BINARY(32)`, `commit_started_at/commit_expires_at DATETIME(6)`; timestamps. `UNIQUE(doctor_id,starts_at_utc)`, `KEY public(doctor_id,local_date,enabled,state,local_start_time)`, `KEY past(ends_at_utc)`, `KEY commit_expiry(state,commit_expires_at)`. | Capacity row. App validates time/grid values. Future terminal state cannot be deleted. |
| `mc_hold_contexts` | `context_hash BINARY(32) PK`; `current_slot_id BINARY(16) NULL`; timestamps; `KEY current_slot(current_slot_id)`. | Serializes one context; deleted whenever no matching hold remains. Raw browser ID is absent. |
| `mc_slot_holds` | `slot_id BINARY(16) NOT NULL`; `context_hash BINARY(32) NOT NULL`; `hold_token_hash BINARY(32) NOT NULL`; `issued_at/expires_at DATETIME(6) NOT NULL`; `PRIMARY KEY(slot_id)`; `UNIQUE(context_hash)`; `KEY expiry(expires_at)`. | One active lease per slot/context; deleted on release/expiry/booking; no history. |
| `mc_calendar_drafts` | Exact columns/keys in [calendar-versioning](calendar-versioning.md): UUID, doctor/owner/tab hash, base versions, `draft_revision`, canonical JSON selection, expiry. | Private unsaved admin data; seven-day idle expiry; excluded from public reads. |
| `mc_booked_tombstones` | `tombstone_id BINARY(16) PK`; `slot_id BINARY(16) NOT NULL`; nullable doctor/service UUID; immutable 3-locale deleted names; `starts_at_utc/ends_at_utc`; `terminal_state ENUM('booked','needs_review_locked')`; `created_at`; `UNIQUE(slot_id)`; `KEY cleanup(ends_at_utc)`. | Display marker after deletion; no customer/Deal data; delete after end. |
| `mc_didar_settings` | singleton ID; enabled flag, base URL, encrypted key `LONGBLOB`, key version, owner/pipeline/stage IDs, timestamps. | Non-autoloaded integration config; completeness required when enabled. |
| `mc_didar_field_map` | `local_key VARCHAR(100) PK`; `didar_key VARCHAR(191) NOT NULL UNIQUE`; expected type/required/verified timestamp. | Developer-maintained mapping; no Didar response persistence. |

`ENUM` values are mirrored by application validation because older baseline servers do not reliably enforce modern checks. The dual `mc_slot_holds` uniqueness plus locked `mc_doctor_slots` transition is the capacity-one enforcement.

## Query, transaction, cleanup contract

Public reads query only selected active doctor slots with `local_date BETWEEN clinic_today AND clinic_today+29`, indexed by `public`, and reduce all non-available/held states to disabled. Admin loads use doctor/date. Cleanup uses `expiry`, `commit_expiry`, `past`, and tombstone expiry indexes in small ordered batches.

Expiry correctness never depends on WP-Cron: acquisition/booking validate UTC timestamps under locks. Cron/server cron only performs idempotent physical cleanup/recovery. Batches recheck predicates under row lock, commit promptly (target <100 ms local transaction), never span Didar HTTP, retry a deadlock once, and use fixed bounded batches (for example 100). They never delete an unexpired hold, a future booked/unavailable/needs-review slot, or a calendar revision needed for conflict detection.
