# Architecture Overview

**Last updated:** 2026-12-02

WordPress is the appointment application: dedicated custom database tables store/administer doctors, services, assignments, global grid settings, slots, temporary holds, and required tombstones. The public UI reads saved local data only. Didar is a server-to-server destination for Person resolution/creation and one new Deal after local validation; it has no availability or configuration responsibility.

```mermaid
flowchart LR
 V[Visitor] --> UI[React booking UI]
 UI --> WP[WordPress REST/domain layer]
 A[Administrator: manage_options] --> ADM[Admin configuration]
 ADM --> DB[(WordPress database)]
 WP --> DB
 WP --> CAP[Terms, CAPTCHA, validation, hold service]
 WP --> DIDAR[Didar Deal adapter]
 DIDAR --> CRM[Didar CRM]
```

Database-level atomic constraints grant one ten-minute hold per browser/form context for a capacity-one doctor slot and validate it just before external calls. The Didar adapter uses configurable 15-second timeouts to look up normalized E.164 mobile, reuse exactly one Person or create one, then create the Deal. Confirmed non-empty Deal ID changes the slot to unavailable. A persistence failure after confirmation becomes needs-review locked but still yields visitor success. Other failure/ambiguity releases the slot. WordPress keeps no customer/booking record after that result.

The documented Didar endpoints/authentication/payload shape are isolated behind the adapter; clinic-specific IDs/custom field mapping, sandbox evidence, error semantics, and idempotency remain blocked. No synchronization, CRM calendar lookup, or CRM appointment lifecycle is designed.
