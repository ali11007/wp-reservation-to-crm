# Implementation Task Register

**Status:** Documentation planning only
**Last updated:** 2026-12-03

The dependency-aware execution backlog is now maintained in
[Implementation Breakdown](implementation-breakdown.md). This register remains a
historical high-level index; use the breakdown's `IMP-*` tasks, dependencies, and
acceptance criteria for implementation ordering.

| ID | Task | Status / dependency |
| --- | --- | --- |
| DOC-001 | Complete requirements interview and final cross-spec review. | Complete; implementation authorization remains separate. |
| ADM-001 | Build custom-table admin screens for doctors, services, assignments, terms, global Jalali grid settings, and individual calendar slot selection. | Final implementation approval required. |
| ADM-002 | Implement high-impact warnings, assignment/hold invalidation, complete-grid revision-CAS saves, private per-tab draft CAS, and configured reset behavior. | Final implementation approval required. |
| AV-001 | Build local slot query and specified InnoDB capacity-one ten-minute hold/context service. | Final implementation approval required. |
| AV-002 | Implement commit lease, expiration/invalidation, bounded cleanup, crash recovery, and state transitions exactly as specified. | Final implementation approval required. |
| AV-003 | Implement migration preflight/ledger, server-side drafts, and non-reopenable needs-review recovery state. | Final implementation approval required. |
| PUB-001 | Build guided public booking flow, local validation, terms/CAPTCHA, and summary. | Initial catalog/terms required. |
| DIDAR-001 | Record runtime IDs and developer Deal custom-field mapping from documented API metadata. | Fixed Deal-field map complete; owner/pipeline/stage IDs remain local configuration. Release 1 has no service-specific extras. See `didar-deal-field-mapping.md`. |
| DIDAR-002 | Record the production-only CRM launch decision: no test account, mock-based automated coverage, no synthetic production writes, and clinic-owner risk acceptance. | Required before production booking enablement; does not block adapter implementation. |
| DIDAR-003 | Build Person lookup/create then Deal-create adapter. | DIDAR-001 plus explicit implementation approval; mock-based tests are sufficient for implementation. |
| E2E-001 | Verify Person/Deal creation → local slot unavailable and failure/unknown → slot release behavior. | DIDAR-003. |
| QA-001 | Execute security, concurrency, localization, admin-impact, cleanup, and acceptance tests. | All implementation tasks. |

No task authorizes code until the user approves the final consolidated specification.
