# Implementation Task Register

**Status:** Documentation planning only
**Last updated:** 2026-12-02

| ID | Task | Status / dependency |
| --- | --- | --- |
| DOC-001 | Complete requirements interview and final cross-spec review. | Complete; implementation authorization remains separate. |
| ADM-001 | Build custom-table admin screens for doctors, services, assignments, terms, global Jalali grid settings, and individual calendar slot selection. | Final implementation approval required. |
| ADM-002 | Implement high-impact warnings, assignment/hold invalidation, draft-save conflict rejection, and configured reset behavior. | Final implementation approval required. |
| AV-001 | Build local slot query and database-atomic capacity-one ten-minute hold service. | Final implementation approval required. |
| AV-002 | Implement expiration, invalidation, end-time cleanup, and availability state transitions. | Final implementation approval required. |
| AV-003 | Implement saved calendar drafts and non-reopenable needs-review lock recovery state. | Final implementation approval required. |
| PUB-001 | Build guided public booking flow, local validation, terms/CAPTCHA, and summary. | Initial catalog/terms required. |
| DIDAR-001 | Record runtime IDs and developer Deal custom-field mapping from documented API metadata. | Fixed Deal-field map complete; owner/pipeline/stage IDs remain local configuration. Release 1 has no service-specific extras. See `didar-deal-field-mapping.md`. |
| DIDAR-002 | Execute Sandbox Person lookup/create and Deal-create contract tests; record sanitized evidence. | Blocked by dedicated test account/credentials; see `didar-sandbox-test-report.md`. |
| DIDAR-003 | Build Person lookup/create then Deal-create adapter. | DIDAR-001/002 plus explicit implementation approval. |
| E2E-001 | Verify Person/Deal creation → local slot unavailable and failure/unknown → slot release behavior. | DIDAR-003. |
| QA-001 | Execute security, concurrency, localization, admin-impact, cleanup, and acceptance tests. | All implementation tasks. |

No task authorizes code until the user approves the final consolidated specification.
