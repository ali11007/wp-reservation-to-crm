# Technology Decisions

**Status:** Approved decisions listed below  
**Phase:** 04 — Technical Architecture & Technology Decisions  
**Last updated:** 2026-11-26

| ID | Decision | Alternatives considered | Rationale | Status |
| --- | --- | --- | --- | --- |
| ADR-001 | Use modular object-oriented PHP with namespaces and WordPress hooks as integration points. | Procedural/hooks-only; framework-style architecture. | Isolates booking, validation, CRM, CAPTCHA, and logging concerns without framework overhead. | Approved |
| ADR-002 | Store no persistent local appointment records, custom appointment tables, post types, or retry queue. | Custom tables; post types/options. | The CRM is the record of truth; local records would duplicate operational ownership. | Approved |
| ADR-003 | Use plugin-owned public WordPress REST endpoints for availability and booking. | Page reloads; `admin-ajax.php`. | Supports the interactive calendar with clear testable request/response boundaries. | Approved |
| ADR-004 | Implement the UI in React using WordPress-provided React/`wp.*` packages. | Vanilla JS; jQuery; bundled React. | Requested by project owner; avoids a second React runtime. | Approved |
| ADR-005 | Build frontend assets with `@wordpress/scripts`; commit built files and upload them manually with releases. | Manual bundler; no build. | Supports React/JSX and WordPress dependency metadata without requiring Node.js on shared hosting. | Approved |
| ADR-006 | Use Composer PSR-4 autoloading with minimal dependencies; include `vendor/` in releases. | Manual includes; framework dependency stack. | Makes the modular PHP structure maintainable under manual deployment. | Approved |
| ADR-007 | Call the CRM synchronously from WordPress; do not allow browser-to-CRM calls or local booking replay. | Direct browser integration; asynchronous queue/retry. | Protects CRM credentials and matches the approved no-queue, immediate-result workflow. | Approved |
| ADR-008 | Support PHP 8.2 and later. | PHP 8.4+; PHP 8.0+. | Project constraint selected by owner. The host must be upgraded before PHP 8.2 end of life. | Approved |
| ADR-009 | Write redacted rotating logs to a dedicated protected runtime directory under `wp-content`. | Plugin directory; system logs. | Survives manual plugin uploads and avoids relying on a plugin directory being writable/safe. | Approved |
| ADR-010 | Store single-use CAPTCHA challenge state in short-lived WordPress transients, keyed by opaque random tokens. | Client-only validation; PHP sessions. | Enables server-side validation without patient data or PHP session coupling. | Approved |
| ADR-011 | Build a custom React weekly calendar UI and use `jalaali-js` only for Jalali/Gregorian date operations. | Handwritten date logic; full calendar UI package. | Maintains a bespoke booking UI while using proven conversion logic. | Approved |
| ADR-012 | Provide a restricted native WordPress Settings API screen for CRM configuration. | Code-only secrets; generic options without UI. | Allows developer/admin configuration without staff appointment-management features. | Approved |
| ADR-013 | Store CRM settings in a non-autoloaded option; encrypt credentials using a key in `wp-config.php`. | Plain database storage; secrets in plugin files. | Avoids source-control exposure and limits accidental retrieval of usable secrets. | Approved |
| ADR-014 | Use a server cron to trigger WordPress cron for daily housekeeping. | Visitor-triggered pseudo-cron; standalone entry point. | The available real cron makes retention cleanup reliable without a booking queue. | Approved |
| ADR-015 | Use the WordPress HTTP API behind the CRM adapter. | Raw cURL; Guzzle. | Native WordPress behavior and easy test mocking without an extra HTTP dependency. | Approved |
| ADR-016 | Use WordPress i18n catalogs for plugin UI text and Polylang as the active-language authority. | Hard-coded language branches; theme-owned strings; shortcode language attribute. | Keeps plugin text independent of the theme and prevents language-context mismatch. | Approved |
| ADR-017 | Use `[mahan_clinic_booking]` and the `mahan_clinic`/`mahan-clinic` prefix for conflict-prone project identifiers. | Generic or unprefixed identifiers. | Avoids conflicts with themes and other plugins. | Approved |
| ADR-018 | Use ISO Gregorian `YYYY-MM-DD` for browser-to-WordPress date exchange; allow CRM adapter conversion later. | Locale-formatted browser values; prematurely force CRM ISO dates. | Keeps the public contract unambiguous without assuming the Persian CRM's date format. | Approved |
| ADR-019 | Use a common public REST response envelope with safe error codes and localized messages. | Endpoint-specific raw responses; raw CRM errors. | Keeps React behavior predictable and avoids leaking internal CRM details. | Approved |
| ADR-020 | Implement public endpoint rate limiting inside the plugin with no external service or infrastructure dependency. | CDN/WAF/provider rate limiting; no rate limiting. | Meets the public-form abuse-control requirement within the project's deployment constraints. Thresholds remain pending security design. | Approved |
| ADR-021 | Protect public REST calls with short-lived plugin-issued opaque form tokens bound to a secure browser cookie plus same-origin checks. | Logged-in WordPress nonces alone; no request-origin control. | Public guests need a self-contained anti-cross-site request control that does not rely on authentication. | Approved |
| ADR-022 | Restrict the CRM settings page to users with `manage_options`. | Custom capability/role. | Admin-only access is sufficient for Release 1 and avoids unnecessary role management. | Approved |
| ADR-023 | Permit an encrypted E.164 mobile number only in a qualifying CRM booking-submission failure log for manual follow-up. | No patient data in logs; log all submitted patient data. | Enables follow-up while strictly minimizing the scope and 30-day lifetime of retained patient data. | Approved |
| ADR-024 | Use separately configurable code constants for CRM timeouts: initially 10 seconds for availability and 15 seconds for booking submission; never auto-replay an ambiguous booking timeout. | Fixed literals; automatic request retries. | Makes tuning simple while preserving duplicate-booking safety. | Approved |
| ADR-025 | Do not locally cache CRM availability in Release 1. | Short-lived cache; CRM-directed cache. | Preserves the rule that availability is current CRM data and that CRM failure shows no cached/guessed substitute. | Approved |
| ADR-026 | Use `wp-content/uploads/mahan-clinic-logs/` for runtime logs, with an `index.php`, Apache `.htaccess` deny rule, and pre-launch HTTP-access verification. | Plugin directory; arbitrary system path. | Provides a writable deployment-persistent location on shared hosting while requiring explicit access protection validation. | Approved |
| ADR-027 | Use JSON Lines for runtime incident logs. | Free-form text; a single JSON document. | Supports structured safe diagnostics and simple rotation/inspection. | Approved |
| ADR-028 | Require HTTPS for public booking endpoints and verified HTTPS/TLS for CRM communication. | Permit HTTP; disable certificate verification. | Protects patient data, browser-bound form tokens, and CRM credentials in transit. | Approved |
| ADR-029 | Treat client validation as UX only; enforce server-side schema/allowlist validation and context-appropriate output escaping. | Trust browser values; generic sanitization alone. | Protects public endpoints and CRM integration from manipulated input/output. | Approved |
| ADR-030 | Derive plugin rate-limit identities from an HMAC of `REMOTE_ADDR` and ignore forwarded-IP headers in Release 1. | Store raw IP; trust arbitrary forwarded headers. | Avoids readable IP retention and spoofable header-based identities without host proxy configuration. | Approved |

## Pending decisions

| ID | Decision required | Blocking input |
| --- | --- | --- |
| ADR-P-001 | CRM authentication, HTTP configuration, timeouts, response classification, idempotency, and duplicate protection. | CRM API documentation/test access. |
| ADR-P-002 | Concrete protected runtime-log directory and server-access rule. | Shared-hosting filesystem/server configuration. |
| ADR-P-003 | Exact CRM settings-page fields and supported authentication modes. | CRM API documentation. |
