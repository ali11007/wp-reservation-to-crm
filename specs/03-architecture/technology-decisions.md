# Technology Decisions

**Last updated:** 2026-12-06

| ID | Decision | Status |
| --- | --- | --- |
| ADR-001 | Use modular PHP/WordPress hooks, React via WordPress packages, Composer PSR-4, and plugin-owned REST endpoints. | Preserved |
| ADR-002 | Store WordPress-owned doctors, services, assignments, schedule settings, slots, holds, and tombstones in dedicated custom database tables; do not store customer/booking records after Deal creation. | Confirmed |
| ADR-003 | WordPress, not Didar, is the source of truth for availability and configuration. | Confirmed |
| ADR-004 | Use a server-side ten-minute, atomic capacity-one slot hold. | Confirmed |
| ADR-005 | Use WordPress site timezone for schedules, horizon, holds, and display. | Confirmed |
| ADR-006 | Limit public/admin configurable availability to today plus the next 29 clinic-local calendar dates. | Confirmed |
| ADR-007 | Use a server-to-server Didar adapter to resolve/create a Person and create a Deal; no CRM availability/sync/calendar integration. | Confirmed |
| ADR-008 | Treat confirmed Deal creation as “appointment booked”; mark local slot unavailable. | Confirmed |
| ADR-009 | When handled by a still-running worker, release the matching commit lease/slot on Didar failure or ambiguous outcome; do not automatically replay (interrupted/expired commits recover to `needs_review_locked` per ADR-017). | Confirmed accepted duplicate-risk policy |
| ADR-010 | Keep Didar custom-field mapping developer-managed; expose encrypted API/base URL and required owner/pipeline/stage IDs as restricted admin settings. Omit optional `SourceId`. | Confirmed |
| ADR-011 | Preserve HTTPS/TLS, encrypted non-autoloaded integration settings, CAPTCHA, rate limiting, redacted logging, and localization decisions. | Preserved |
| ADR-012 | Reject incomplete required Didar settings; publish service-specific local fields only when developer-mapped to compatible Deal fields. | Confirmed |
| ADR-013 | Treat confirmed Deal/local-persistence failure as an unavailable needs-review lock and visitor-visible success; permit no release/reopen. | Confirmed |
| ADR-014 | Use database-level atomic constraints/transactions for capacity-one holds and booked states; reject concurrent stale calendar saves. | Confirmed |
| ADR-015 | Use configurable 15-second timeout for Person lookup/create and Deal creation; no automatic Deal replay. | Confirmed |
| ADR-016 | Support MySQL 5.7+/MariaDB 10.3+ InnoDB; use locked capacity rows plus unique active-hold rows instead of partial indexes or application locks. | Confirmed |
| ADR-017 | Convert a valid visitor hold to a 120-second database-backed booking commit lease before Didar HTTP; expiry/crash with unknown external outcome becomes needs-review locked. | Confirmed |
| ADR-018 | Version complete saved calendars per doctor and global scheduling separately; save by optimistic compare-and-swap with no partial merge/no-op increment. | Confirmed |
| ADR-019 | Persist private server-side drafts per administrator and browser tab for seven idle days; drafts never affect public availability. | Confirmed |

## Pending

Fixed Deal-field metadata and approved mapping are documented (Release 1 has no service-specific extras). No Didar Sandbox or separate CRM test account exists. Restricted production credentials, owner/pipeline/stage runtime IDs, actual production field writability and accepted value formats, error semantics, rate limits, production runtime behavior, and idempotency remain unresolved/unverified for production activation. The official mobile-lookup contract requires the stored format, which may conflict with legacy non-E.164 Person data; this migration/duplicate risk is unresolved. Automated integration tests use `MockDidarAdapter` and controlled HTTP fakes/mocks; no document treats unverified production behaviors as supported, and synthetic production CRM tests are prohibited.
