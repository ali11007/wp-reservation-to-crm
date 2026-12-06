# Architecture Overview

**Last updated:** 2026-12-06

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

InnoDB row locks and unique constraints grant one ten-minute hold per browser/form context for a capacity-one doctor slot. Before HTTP, the hold atomically becomes a 120-second database-backed `booking_in_progress` commit lease, so expiry cannot hand the slot to another visitor during Didar work. A confirmed non-empty Deal ID marks the slot booked; failed local persistence/interruption remains unavailable and recovers to non-reopenable `needs_review_locked`. The exact protocol is [Atomic Slot Hold and Booking-Commit Protocol](atomic-hold-protocol.md); state semantics are in [Slot State Machine](slot-state-machine.md).

Saved calendars are per-doctor complete-grid resources with optimistic revisions; global scheduling has a separate revision. Stale saves fail atomically and never merge. Server-side per-user/per-tab drafts are private and never feed public availability; see [Calendar Versioning and Draft Persistence](calendar-versioning.md).

The documented Didar endpoints/authentication/payload shape and fixed Deal-field metadata/mapping are isolated behind the adapter (Release 1 has no service-specific extras); no Didar Sandbox or separate CRM test account exists. Restricted production credentials, owner/pipeline/stage runtime IDs, actual production field writability/value formats, production runtime behavior, error semantics, and idempotency remain unverified and belong to production activation rather than mockable implementation. Automated adapter tests use `MockDidarAdapter` and controlled HTTP fakes/mocks; synthetic production CRM tests are prohibited. No synchronization, CRM calendar lookup, or CRM appointment lifecycle is designed.
