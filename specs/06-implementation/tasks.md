# Implementation Task Register

**Status:** Historical high-level index (superseded by [Implementation Breakdown](implementation-breakdown.md) for execution)
**Last updated:** 2026-12-06

The dependency-aware execution backlog is now maintained in
[Implementation Breakdown](implementation-breakdown.md). This register remains a
historical high-level index; use the breakdown's `IMP-*` tasks, dependencies, and
acceptance criteria for implementation ordering.

| ID | Task | Status / dependency |
| --- | --- | --- |
| DOC-001 | Complete requirements interview and final cross-spec review. | Complete; specification phase closed and execution proceeds via `implementation-breakdown.md`. |
| ADM-001 | Build custom-table admin screens for doctors, services, assignments, terms, global Jalali grid settings, and individual calendar slot selection. | Ready for implementation; tracked by `IMP-*` tasks in `implementation-breakdown.md`. |
| ADM-002 | Implement high-impact warnings, assignment/hold invalidation, complete-grid revision-CAS saves, private per-tab draft CAS, and configured reset behavior. | Ready for implementation; tracked by `IMP-*` tasks in `implementation-breakdown.md`. |
| AV-001 | Build local slot query and specified InnoDB capacity-one ten-minute hold/context service. | Ready for implementation; tracked by `IMP-*` tasks in `implementation-breakdown.md`. |
| AV-002 | Implement commit lease, expiration/invalidation, bounded cleanup, crash recovery, and state transitions exactly as specified. | Ready for implementation; tracked by `IMP-*` tasks in `implementation-breakdown.md`. |
| AV-003 | Implement migration preflight/ledger, server-side drafts, and non-reopenable needs-review recovery state. | Ready for implementation; tracked by `IMP-*` tasks in `implementation-breakdown.md`. |
| PUB-001 | Build guided public booking flow, local validation, terms/CAPTCHA, and summary. | Implemented/tested with local fixtures; real clinic catalog/terms are launch configuration inputs (`IMP-044`/`IMP-046`). |
| DIDAR-001 | Record runtime IDs and developer Deal custom-field mapping from documented API metadata. | Fixed Deal-field map complete (`didar-deal-field-mapping.md`, no Release 1 extras); entering restricted owner/pipeline/stage runtime IDs and API key belongs to the production launch gate (`IMP-044`–`IMP-046`) and does not block mockable implementation. |
| DIDAR-002 | Record the production-only CRM launch decision: no Sandbox or CRM test account, `MockDidarAdapter`/HTTP-fake automated coverage, no synthetic production CRM tests, and clinic-owner risk acceptance. | Required before production booking enablement (`IMP-045`–`IMP-046`); does not block adapter or application-service implementation. |
| DIDAR-003 | Build Person lookup/create then Deal-create adapter, HTTP transport, mapper, and `MockDidarAdapter`. | Ready for implementation using documented contracts and fixed Deal-field map; does not require production credentials or runtime IDs; automated tests use `MockDidarAdapter` and controlled HTTP fakes/mocks. |
| E2E-001 | Verify Person/Deal creation → local slot `booked`, worker-handled failure/ambiguity → matching commit-lease release, and interrupted/expired commit or persistence failure → `needs_review_locked`. | `DIDAR-003` (verified via `MockDidarAdapter`; no synthetic production CRM tests). |
| QA-001 | Execute security, concurrency, localization, admin-impact, cleanup, and `MockDidarAdapter`-based acceptance tests. | All local implementation tasks; production Didar enablement remains a separate launch gate (`IMP-044`–`IMP-046`). |

Specification approval gates are closed. [Implementation Breakdown](implementation-breakdown.md) is the authoritative source for task IDs, dependencies, and execution order; production Didar enablement remains separately gated on restricted production configuration, clinic-owner risk acceptance, and explicit administrator activation.
