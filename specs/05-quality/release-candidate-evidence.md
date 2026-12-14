# Release-Candidate Local Acceptance & Evidence Status

**Last updated:** 2026-12-14  
**Task:** `IMP-043` — Local acceptance and release-candidate review

## 1. Local Acceptance Summary (`AC-001`–`AC-012`)

All twelve documented acceptance scenarios (`AC-001`–`AC-012`) pass locally using `MockDidarAdapter`, controlled HTTP transport fakes (`DidarHttpClientInterface`), and real MySQL InnoDB transactions without contacting any Didar endpoint:

| Criterion | Verified Workflow | Primary Evidence |
| --- | --- | --- |
| `AC-001` | Guest completes service → doctor → slot → hold → CAPTCHA → `MockDidarAdapter` Person lookup/create & Deal create → `booked`, slot marked unavailable, zero customer PII persisted | `LocalAcceptanceAndReleaseCandidateIntegrationTest::test_ac001_through_ac005_ac008_and_ac009_end_to_end_via_mock_didar_and_controlled_http_fake`, `BookingApplicationServiceTest` |
| `AC-002` | Public doctor endpoint returns only active assigned doctors (`is_active = 1`) for the chosen active service | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `tests/js/public-booking-ui.test.js` |
| `AC-003` | Concurrent visitors selecting the same slot retain at most one 10-minute InnoDB hold; losing visitor receives `409 slot_unavailable` | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `SlotHoldConcurrencyIntegrationTest` (`H1`–`H10`) |
| `AC-004` | Explicit release (`change_selection`), forced UTC hold expiry, and admin disablement invalidate the prior hold and require new slot selection | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `PublicRestBoundaryTest` |
| `AC-005` | Ambiguous `MockDidarAdapter` timeout and controlled `HttpDidarAdapter` transport timeout release the matching commit lease without replay or secret leak, offer safe retry, and report `slot_unavailable` if lost before retry | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `HttpDidarTransportTest`, `BookingApplicationServiceTest` |
| `AC-006` | Unconfirmed global grid changes fail (`409`); confirmed changes preserve `booked` slots, mark other same-day slots `unavailable`, clear unbooked future days, delete affected holds, and increment revisions | `LocalAcceptanceAndReleaseCandidateIntegrationTest::test_ac006_ac007_ac010_and_ac011_admin_workflows_against_real_innodb` |
| `AC-007` | Deleting/deactivating a doctor or service with future `booked` slots displays non-sensitive impact counts (`warning`), allows confirmed action, and preserves terminal tombstone rows until `ends_at_utc` | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `AdminCatalogSettingsHttpBoundaryTest` |
| `AC-008` | Supported locales render `fa` (`dir="rtl"`, Jalali, Saturday-first), `ar` (`dir="rtl"`, Gregorian, Monday-first), and `en` (`dir="ltr"`, Gregorian, Sunday-first) strictly in WordPress site timezone | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `TimezoneAndRetentionIntegrationTest`, `tests/js/public-booking-ui.test.js`, `tests/js/calendar-locale.test.js` |
| `AC-009` | Confirmed Deal with post-Deal DB persistence failure still returns `booked`, orphaned/expired `booking_in_progress` leases recover solely to `needs_review_locked` with zero customer/CRM payload, and admin finalization accepts only `booked` or `unavailable` | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `BookingCommitConcurrencyIntegrationTest` (`F1`–`F5`) |
| `AC-010` | Unsaved admin calendar edits persist privately in per-owner+tab drafts, warn on dirty navigation, and leave saved public availability untouched | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `CalendarAndDraftConcurrencyIntegrationTest` (`D1`–`D5`), `tests/js/admin-calendar-ui.test.js` |
| `AC-011` | Concurrent calendar saves at stale `base_revision` are rejected with HTTP `409` requiring reload and overwrite zero slots | `LocalAcceptanceAndReleaseCandidateIntegrationTest`, `CalendarAndDraftConcurrencyIntegrationTest` (`C1`–`C7`) |
| `AC-012` | Disabled/incomplete Didar integration or missing fixed field maps render localized unavailable notice in `[mahan_clinic_booking]` and fail closed (`503 booking_unavailable`) on public REST endpoints with zero holds created | `LocalAcceptanceAndReleaseCandidateIntegrationTest::test_release_candidate_contains_zero_placeholder_catalog_and_ac012_fails_closed`, `tests/js/public-booking-ui.test.js` |

## 2. Placeholder Catalog Audit

- Verified `MigrationV1Baseline`, `SchemaMigrator`, `Plugin`, `mahan-clinic-booking.php`, `uninstall.php`, `assets/src/admin*`, and `assets/src/public*` insert and offer **zero** placeholder doctors, services, assignments, schedules, or booking terms.
- Automated assertion `LocalAcceptanceAndReleaseCandidateIntegrationTest::test_release_candidate_contains_zero_placeholder_catalog_and_ac012_fails_closed` confirms all catalog, schedule, hold, tombstone, draft, Didar settings, and field-map tables start with `0` rows after clean schema migration.

## 3. Code-Level & JS Accessibility / RTL Review

- **Public UI (`assets/src/public.js`, `BookingSlotGrid.js`, `HoldCountdownBanner.js`, `BookingShortcode.php`)**: Root wrapper dynamically applies `dir="rtl"` (`fa`/`ar`) or `dir="ltr"` (`en`); progress steps use `<ol aria-label>` with `aria-current="step"`; error summary uses `role="alert"`, `aria-live="assertive"`, `tabIndex="-1"`, and programmatic focus (`errorSummaryRef.current.focus()`); patient inputs bind explicit `<label htmlFor>` + `aria-invalid`; calendar grid uses `role="grid"`, `<th scope="col">`, and `<button type="button" aria-pressed>`; live hold banner uses `role="status"` and `aria-live="polite"`.
- **Admin UI (`assets/src/admin.js`, `CalendarEditor.js`, `ImpactConfirmationPanel.js`)**: Tab navigation exposes `aria-label` / `aria-selected` with `role="tabpanel"` containers; high-impact catalog confirmations use `role="alertdialog"`; calendar grid buttons expose `aria-pressed` and descriptive conflict/unsaved notices.
- **Interactive Browser Limitation**: No live screen-reader or browser session was executed in this headless CLI environment; UI verification comes from Jest component/DOM assertions (`tests/js/*.test.js`) plus direct source inspection.

## 4. Production Risks & Unexecuted External Verification (Honest Status)

1. **Production Didar Runtime Behavior Remains Unverified**:
   - No Didar Sandbox or CRM test account exists, and synthetic production CRM reads, writes, negative tests, and load tests are prohibited.
   - Restricted production API key, `owner_id` / `pipeline_id` / `stage_id` runtime IDs, actual production field writability and accepted custom-field formats, runtime error/rate-limit/idempotency contracts, legacy-mobile E.164 compatibility, and initial real clinic catalog/terms remain unverified until `IMP-044`–`IMP-046` launch sign-off.
2. **External Runtime Matrix Delegated to CI**:
   - Local PHP/InnoDB runs executed on **PHP `8.5.13`** and **MySQL `8.0.46-0ubuntu0.24.04.6`** InnoDB.
   - `composer test:wp` (WordPress core test library) and live **MySQL `5.7` / MariaDB `10.3` / PHP `7.4`–`8.2`** jobs were not executed locally due to offline sandbox constraints and remain verified via `.github/workflows/ci.yml`.
