# Remaining Tasks Before Installable Plugin Release

**Last updated:** 2026-12-16  
**Status:** Not ready to package/install as a working WordPress plugin  
**Related:** [Implementation Breakdown](implementation-breakdown.md) | [Release-Candidate Evidence](../05-quality/release-candidate-evidence.md)

## Why the Code Is Not Ready Yet

All domain classes, database repositories, REST controllers, WordPress adapters (`WpdbDatabaseConnection`, `WpTransientRateLimitStore`, `WpTransientChallengeStore`, `WpDidarHttpClient`, `WpOptionIncidentStore`, `WpOptionSchemaVersionStore`), and compiled React bundles (`assets/build/`) exist and pass isolated unit tests (`226` PHPUnit unit tests and `7` Jest suites).

However, **the plugin bootstrap shell ([`src/Plugin.php`](../../src/Plugin.php)) is still at its Phase-1 (`IMP-002`) state** and has not been wired to the Phase 2–8 components:

1. **No database tables are created on activation:** `Plugin::__construct()` creates `new VersionedInstallChecker()` without `SchemaInstallCheck` / `SchemaMigrator`, so none of the 14 custom tables in `MigrationV1Baseline` are created when activating the plugin in WordPress.
2. **Fixed Didar field mappings are never seeded on install:** `DidarFieldMapService::seed_approved_mappings()` is not invoked on activation, and the admin UI (`assets/src/admin.js`) has no control calling `POST /admin/didar/field-maps/sync`. As a result, `mc_didar_field_map` stays empty and `IntegrationReadinessEvaluator` blocks booking even after settings are saved.
3. **Zero REST API routes are registered:** `Plugin` creates an empty `RouteRegistry` and never instantiates or registers `AdminCatalogSettingsRoutes`, `AdminCalendarAndIncidentRoutes`, or `PublicBookingRoutes`. Every request from the admin screen (`assets/src/admin.js`) and `[mahan_clinic_booking]` (`assets/src/public.js`) receives HTTP `404`.
4. **Shortcode lacks its readiness gate:** `Plugin` constructs `BookingShortcode` without passing `PublicReadinessGate`.

---

## Remaining Engineering Tasks (Required for a Working ZIP)

| ID | Task | Target Files | Acceptance Criteria |
| --- | --- | --- | --- |
| `REM-001` | **Wire schema migration and fixed field-map seeding on activation.** Pass a lazy `InstallCheckInterface` adapter around `SchemaInstallCheck( SchemaMigrator::from_wpdb() )` into `VersionedInstallChecker` when `$wpdb` is present, and seed the 11 approved fixed Release 1 mappings via `DidarFieldMapService::seed_approved_mappings()` after migration. | `src/Plugin.php`, `src/Support/Database/Schema/SchemaInstallCheck.php`, `src/Didar/FieldMap/DidarFieldMapService.php` | Activating the plugin in WordPress creates all 14 `mc_*` InnoDB tables, advances `mc_schema_version` / `mc_schema_migrations`, and populates the 11 fixed rows in `mc_didar_field_map`. Ordinary non-activation requests still execute 0 DB queries. |
| `REM-002` | **Compose WordPress runtime services lazily in `Plugin`.** Build a lazy runtime composition helper in `Plugin` wiring `WpdbDatabaseConnection`, `NonSecretConfig`, `TimezoneAuthority`, `SchedulingMaintenanceStore`, `IncidentLogger( new WpOptionIncidentStore() )`, `BookingDomainServices` (with `get_current_user_id`), `BookingTermsService`, `DidarSettingsService`, `DidarFieldMapService`, `IntegrationReadinessEvaluator`, `DidarExtraFieldMappingChecker`, `WpTransientRateLimitStore`, `WpTransientChallengeStore`, `SingleUseCaptchaBinding`, `ArithmeticCaptchaService`, `FormContextManager`, `HttpsGuard`, `OriginGuard`, `RateLimiter`, `RequestSecurityMiddleware`, `WpDidarHttpClient`, `HttpDidarAdapter`, `PersonResolutionService`, `DealPayloadMapper`, `PublicBookingDetailsValidator`, `BookingApplicationService`, and `PublicReadinessGate`. | `src/Plugin.php`, `src/Booking/BookingDomainServices.php` | Ordinary front-end/admin requests that do not touch REST endpoints or `[mahan_clinic_booking]` still perform 0 DB queries and register no extra side effects. |
| `REM-003` | **Register all admin and public REST route registrars in `Plugin`.** Attach `AdminCatalogSettingsRoutes`, `AdminCalendarAndIncidentRoutes` (including `AdminMaintenanceController`), and `PublicBookingRoutes` (including `PublicBookingsController`) to `$this->routes` (lazily on `rest_api_init` so route definition objects do not trigger DB work on unrelated requests), and pass `PublicReadinessGate` to `BookingShortcode`. | `src/Plugin.php`, `src/Http/RouteRegistry.php`, `src/Admin/AdminCatalogSettingsRoutes.php`, `src/Admin/AdminCalendarAndIncidentRoutes.php`, `src/PublicApi/PublicBookingRoutes.php`, `src/PublicApi/BookingShortcode.php` | `/wp-json/mahan-clinic/v1/admin/*` and `/wp-json/mahan-clinic/v1/*` routes resolve in WordPress; unauthenticated/unauthorized admin requests return `401`/`403`; deactivated plugin returns `503`; shortcode renders localized unavailable notice when unready. |
| `REM-004` | **Update WordPress lifecycle tests and run full WP + DB verification.** Update `PluginLifecycleTest` (which currently asserts zero `mahan-clinic/v1` routes exist) to verify registered routes, schema installation on activation, data preservation on deactivation, and zero DB queries on ordinary requests. Run all CI suites against MySQL/MariaDB and WordPress test fixtures. | `tests/php/WordPress/PluginLifecycleTest.php` | `composer lint`, `composer test:unit`, `composer test:integration`, `composer test:wp`, `npm run lint:js`, `npm run lint:pkg-json`, `npm run test:js`, and `npm run build` all pass. |

---

## Recommended Polish & Packaging Tasks

| ID | Task | Target Files | Notes |
| --- | --- | --- | --- |
| `REM-005` | **Enable RTL stylesheet switching in `AssetRegistry`.** Call `wp_style_add_data( $style_handle, 'rtl', 'replace' )` when `assets/build/{$entry_name}-rtl.css` exists. | `src/Support/AssetRegistry.php` | Built `-rtl.css` files are already emitted by `wp-scripts build`. |
| `REM-006` | **Add `/languages` directory (or `.pot`/`.po`/`.mo` files) if PHP-side translation files are needed.** `mahan-clinic-booking.php` declares `Domain Path: /languages` and `Plugin::load_textdomain()` points there. | `languages/`, `mahan-clinic-booking.php` | Missing directory does not crash WordPress, and React/shortcode UI strings already have inline `fa`/`ar`/`en` dictionaries, but PHP error messages using `__()` need `.mo` files to translate. |
| `REM-007` | **Expose admin UI actions for field-map review/sync and maintenance (optional).** Backend routes (`GET/POST /admin/didar/field-maps*`, `GET/POST /admin/maintenance/*`) exist, but `assets/src/admin.js` currently has no UI triggers for them. | `assets/src/admin.js` | Field-map seeding on activation (`REM-001`) unblocks readiness even without a UI button, while adding UI diagnostics improves operability. |
| `REM-008` | **Build the clean installable WordPress plugin ZIP.** After `npm run build` and passing all checks, package a `mahan-clinic-booking/` top-level directory containing **only** runtime files: `mahan-clinic-booking.php`, `uninstall.php`, `src/`, `assets/build/`, and `languages/` (if added). | Release archive (`mahan-clinic-booking.zip`) | Exclude `vendor/` (dev-only; `composer.json` has no runtime packages and `src/Support/Autoloader.php` handles PSR-4 loading), `node_modules/`, `tests/`, `specs/`, `bin/`, `.git/`, `.github/`, and root tooling configs. |

---

## Post-Install Launch Configuration (Already Tracked in Phase 10)

Once the ZIP is built and installed on the HTTPS WordPress site, complete [`IMP-044`–`IMP-046`](implementation-breakdown.md#phase-10--production-only-didar-launch-gate):

- Configure WordPress Site Timezone (IANA name, e.g. `Asia/Tehran`) and HTTPS.
- Enter production Didar credentials (`base_url`, API key, `owner_id`, `pipeline_id`, `stage_id`) in **Mahan Clinic Booking → Settings & Integration**.
- Configure localized booking terms (`fa`, `ar`, `en`), global scheduling grid, doctors, services, assignments, and doctor calendars.
- Obtain clinic-owner sign-off for production-only Didar behavior before enabling integration.
