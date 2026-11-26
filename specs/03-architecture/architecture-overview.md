# Architecture Overview

**Status:** Approved decisions; CRM adapter details pending  
**Phase:** 04 — Technical Architecture & Technology Decisions  
**Last updated:** 2026-11-26

## Architectural intent

The plugin is a lightweight WordPress application boundary between a public React booking interface and the clinic CRM. It does not own appointment records, schedules, reporting, or notifications. It validates local booking requirements, obtains CRM availability, and submits a booking synchronously through a replaceable CRM adapter.

## Component model

```mermaid
flowchart LR
    V[Guest visitor] --> R[React booking UI]
    R -->|Public REST requests| W[WordPress plugin]
    W --> S[Service definitions]
    W --> VAL[Validation, terms, CAPTCHA]
    W --> A[CRM adapter interface]
    A --> C[Clinic CRM]
    W --> L[Redacted incident log]
    P[Polylang] -->|Active page language| R
    T[Custom theme] -->|Shortcode placement| R
```

## Approved boundaries

- The custom theme embeds the plugin through a shortcode; Polylang supplies the active page language.
- Authorized administrators/developers configure CRM integration through a restricted WordPress settings page; this does not provide appointment operations to clinic staff.
- A React UI uses WordPress-provided React packages, not a separately bundled React runtime.
- The browser calls plugin-owned public REST endpoints.
- The WordPress server, never the browser, calls the CRM.
- Service definitions are maintained in code.
- The CRM owns availability, appointment data, staff operations, reporting, and notifications.
- WordPress persists no appointment database, post type, or local retry queue.
- CRM calls are synchronous for availability and final booking submission.
- PHP 8.2+ is supported.
- CRM configuration is stored in a restricted native settings screen as encrypted, non-autoloaded data. The encryption key is supplied in `wp-config.php`.
- CAPTCHA state is single-use, opaque-token-keyed transient data.
- A server cron triggers WordPress cron for daily log cleanup.
- The CRM adapter uses the WordPress HTTP API.

## CRM adapter boundary

The adapter will eventually implement two conceptual operations:

1. Retrieve availability for a service and requested week.
2. Attempt final booking creation/revalidation for selected service, slot, and permitted patient data.

The actual endpoints, authentication, identifiers, payloads, status mapping, reservation behavior, timeout handling, and idempotency contract are **not known**. They must be mapped only after CRM discovery.

## Failure behavior

- Availability lookup failure: return a retryable error; display no guessed or cached availability.
- Booking failure/non-acceptance: return a retryable error; do not show success or queue a local booking.
- Slot lost at final submission: return a specific unavailable result that directs the visitor back to selection.
- Ambiguous booking-create timeout: do not automatically replay until the CRM's idempotency and duplicate-prevention behavior is confirmed.

## State and data minimization

- No persistent local patient/appointment record is stored.
- Short-lived server-side state may exist only when needed for one form interaction, such as CAPTCHA validation.
- Technical logs avoid patient data and are retained for 30 days, except that a CRM booking-submission failure may retain an encrypted E.164 mobile number for manual clinic follow-up.
- The requested plugin-directory log file is not yet an approved physical location; a security/deployment decision is pending.
