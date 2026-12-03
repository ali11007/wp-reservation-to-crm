# Calendar Versioning and Draft Persistence

**Status:** Authoritative for saved availability edits and drafts.
**Last updated:** 2026-12-03

## Versioned resource

The versioned resource is one doctor's saved availability calendar, across the current 30-day clinic-local horizon. `mc_calendar_revisions` has one row per live doctor (`doctor_id` PK, `revision BIGINT UNSIGNED NOT NULL DEFAULT 1`, `scheduling_revision BIGINT UNSIGNED NOT NULL`, `updated_at DATETIME(6)`, `updated_by_user_id BIGINT UNSIGNED NULL`). The public/admin calendar load returns `revision`, `scheduling_revision`, and normalized saved slots. It never returns drafts or hold ownership. Global settings have singleton `mc_scheduling_settings.settings_id=TINYINT(1)` with `revision BIGINT UNSIGNED`; terms use their own timestamp, not calendar concurrency.

Every saved slot mutation (enable/disable, allowed administrative configuration change) increments that doctor's calendar revision exactly once. A no-op save (the requested normalized set equals saved configuration) returns success and does **not** increment revision. A doctor/service assignment change that can affect public validity increments the affected doctor's revision inside the same transaction. Doctor deactivation/deletion likewise increments it before removing visibility. Global grid change increments global scheduling revision and every affected live doctor's calendar revision in the same atomic administrative transaction, invalidates active holds, and applies the existing booked-day/reset rules. A controlled WordPress-timezone migration likewise invalidates holds/drafts and increments these revisions under the distinct rules in [timezone/date handling](timezone-and-date-handling.md); it never silently retimes slots. This is intentionally a bounded 30-day operation; it is not deferred.

## Save algorithm

The request supplies `doctor_id`, complete desired grid selection (not a patch), `base_revision`, and `base_scheduling_revision`. Begin transaction; lock scheduling singleton `FOR UPDATE`, then the target doctor's `CalendarRevision FOR UPDATE`, then relevant `DoctorSlot` rows in ascending `slot_id`. Reject `409 calendar_conflict` without writes if either supplied revision differs. Validate administrator authorization, current doctor state, current global grid/horizon, and every requested site-local grid position. Compare desired normalized configuration to current saved configurable slots. If different, apply all changes atomically, preserving `booked`, `unavailable`, `needs_review_locked`, and `booking_in_progress` rows (never reopening a confirmed/locked state), invalidate holds on disabled/changed slots, increment revision by one, and commit. There are no partial saves.

`409` returns code, current calendar revision, scheduling revision, and a reload URL/response shape; it returns no other editor's draft. The editor reloads saved state, reapplies intended selections interactively, and saves against the new revision. This uniformly handles two administrators, two tabs, stale sessions, and late background requests: the first transaction commits, every later request carrying the old revision fails. A stale draft cannot save; it remains private until rebased or discarded.

## Draft decision and lifecycle

Drafts are server-side, per WordPress administrator and browser tab. Client-only state fails refresh recovery; one shared per-user draft would make tabs overwrite each other. `mc_calendar_drafts` stores no public availability and is excluded from public queries.

| Column | Definition |
| --- | --- |
| `draft_id` | `BINARY(16)` primary key, random UUID. |
| `doctor_id` | `BINARY(16)` not null, application-managed relationship. |
| `owner_user_id` | `BIGINT UNSIGNED` not null; must still have `manage_options` on access. |
| `tab_nonce_hash` | `BINARY(32)` not null, random per editor-tab secret hash. |
| `base_revision` / `base_scheduling_revision` / `draft_revision` | `BIGINT UNSIGNED` not null; loaded calendar versions and per-draft write version (initial 1). |
| `selection_json` | `LONGTEXT` not null; validated canonical JSON array of grid slot identifiers/booleans, no customer/hold data. |
| `created_at`, `updated_at`, `expires_at` | `DATETIME(6)` not null; expiry is `updated_at + 7 days`, refreshed on draft write. |

Constraints/indexes: `PRIMARY KEY(draft_id)`, `UNIQUE(owner_user_id, doctor_id, tab_nonce_hash)`, `KEY owner_doctor(owner_user_id,doctor_id,updated_at)`, `KEY expires(expires_at)`. The raw tab nonce is an HttpOnly/SameSite or request-bound editor secret and is required with the authenticated owner; the server compares only its hash. Load/update is `WHERE draft_id=? AND owner_user_id=? AND tab_nonce_hash=? AND expires_at > UTC_TIMESTAMP(6)`. A draft write has its own `draft_revision BIGINT UNSIGNED NOT NULL DEFAULT 1` (add this column) and must include `If-Match` draft revision; stale same-tab autosaves get `409 draft_conflict`, preventing reordered requests. Different tabs create distinct drafts.

Starting edit loads saved calendar and either creates a tab draft or resumes only that owner/tab's unexpired draft. Navigate-away offers discard (authenticated/token-matched delete) or preserve (leave it). Refresh resumes it. Explicit Save runs the saved-calendar transaction above with the draft's base revisions; on success it deletes only that draft in the same transaction. On conflict it remains available for rebase/discard. Draft expiry cleanup deletes rows in batches; it never changes slots. Administrators cannot list/read another user's draft.
