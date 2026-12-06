# Security Requirements

**Last updated:** 2026-12-06

The existing security baseline remains applicable: HTTPS for public and Didar traffic; server-side schema/allowlist validation; opaque form tokens bound to secure cookies; origin checks; internal rate limiting; server-side, single-use CAPTCHA; `manage_options` administration; encrypted non-autoloaded Didar settings; output escaping; and redacted 30-day incident logs.

Additional appointment-data controls:

| ID | Requirement |
| --- | --- |
| SEC-001 | Doctor/service/scheduling/terms administration and slot-calendar actions require `manage_options`. |
| SEC-002 | The server shall authorize every service-doctor relationship, slot, and hold; browser IDs are never trusted. |
| SEC-003 | A hold contains no customer data and expires after ten minutes. |
| SEC-004 | Local booking/customer data shall not persist after a Deal outcome; only local slot availability/status needed until scheduled-time cleanup may persist. |
| SEC-005 | Didar API key (including query-string use), raw responses, and mapping identifiers shall not be exposed to the browser or ordinary logs. |
| SEC-006 | High-impact grid changes and doctor/service deletion/deactivation require clear impact warnings before administrator confirmation. |
| SEC-007 | A browser/form context may hold one slot only; a refresh preserves that opaque hold until expiry. |
| SEC-008 | Only Person/Deal failure logs may retain encrypted normalized mobile for manual follow-up; retention is 30 days. | No other customer field, API key, raw response, or raw error is logged. |
| SEC-009 | Custom scheduling tables shall enforce capacity-one hold/booked-state atomicity and reject stale concurrent calendar saves. | Browser input cannot bypass database integrity rules. |

Terms/CAPTCHA remain local controls and are excluded from the Deal payload. WordPress stores Didar credentials encrypted and non-autoloaded; production Didar runtime error and API security behavior beyond the documented `apikey` query parameter remain unverified.
