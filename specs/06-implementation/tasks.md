# Implementation Task Register

**Status:** Planning register only; current implementation gate remains closed  
**Last updated:** 2026-11-26  
**Traceability:** See per-task sources; no new requirement IDs are introduced.

| ID | Track | Task | Dependency | Status | Verifiable completion condition | Sources / unresolved dependency |
| --- | --- | --- | --- | --- | --- | --- |
| PRE-001 | Pre-CRM preparation | Mock adapter contract | Existing specifications | Complete | Deterministic fixture/outcome/replacement contract is reviewed. | FR-023–026; REL-001–003 |
| PRE-002 | Pre-CRM preparation | REST schema | PRE-001 | Complete | Three public endpoints and safe envelope documented through adapter boundary. | ADR-003/018–021; SEC-001–008 |
| PRE-003 | Pre-CRM preparation | UI state model | PRE-002 | Complete | Testable states include all required recovery/localization paths. | FR-001–030; AC-001–007 |
| PRE-004 | Pre-CRM preparation | Testing strategy | PRE-001–003 | Complete | Fixture-ready versus sandbox-blocked coverage is explicit. | SEC/REL/PERF |
| PRE-005 | Pre-CRM preparation | Consistency review | PRE-001–004 | Complete | Specification review links artifacts; unchanged blockers are recorded. | BLK-001–005 |
| PRE-006 | Pre-CRM preparation | CRM discovery package | Owner/vendor | Blocked | Docs, sandbox, credentials and technical contact received and reviewed. | BLK-001 |
| FND-001 | Conditional foundation | Owner approves limited implementation | Owner decision | Blocked | Written scope revision exists. | Current no-implementation gate |
| FND-002 | Conditional foundation | Local shell/validation only | FND-001 | Not scheduled | Approved scope tests prove no real CRM fallback or persistence. | FR-001–022; SEC-011 |
| FND-003 | Conditional foundation | Token/CAPTCHA/rate-limit controls | FND-001 | Not scheduled | Tests cover token/cookie/origin, single use, expiry, and thresholds. | SEC-002–008, SEC-005a/b |
| CRM-001 | CRM-blocked | Verified CRM API mapping | PRE-006 | Blocked | Mapping contains vendor-supported auth, endpoints, fields, statuses and failures. | BLK-002; ADR-P-001 |
| CRM-002 | CRM-blocked | Real service catalog/mappings | Clinic/owner | Blocked | All release services meet catalog replacement checklist. | BLK-003 |
| CRM-003 | CRM-blocked | Real adapter/settings | CRM-001/002 + implementation authorization | Blocked | Secure adapter/settings pass review; no secret exposure. | SEC-009/010/017 |
| CRM-004 | CRM-blocked | Sandbox contract testing | CRM-003 | Blocked | Availability/create/concurrency/idempotency/error tests pass. | FR-023–027; REL-001–003 |
| CRM-005 | CRM-blocked | Final UI outcome mapping | CRM-004 | Blocked | Approved CRM lifecycle drives accepted/error wording. | OQ-005, OQ-007 |
| LAUNCH-001 | Pre-launch | Replace dummy services | CRM-002 | Blocked | Release configuration contains no dummy fixture. | BLK-003 |
| LAUNCH-002 | Pre-launch | Final terms | Clinic/legal owner | Blocked | Approved localized text replaces placeholder. | BLK-004; FR-019–021 |
| LAUNCH-003 | Pre-launch | Host log-access verification | Deployed host | Blocked | Direct HTTP denial and retention/encryption evidence recorded. | BLK-005; SEC-012–015 |
| LAUNCH-004 | Pre-launch | Real sandbox acceptance | CRM-004/005 | Blocked | AC-001–007 equivalent real-contract evidence approved. | AC-001–007 |
| LAUNCH-005 | Pre-launch | Final release/spec approval | LAUNCH-001–004 | Blocked | Owner formally closes all blockers. | Specification review |

No task labelled complete authorizes code or dependencies. “Not scheduled” means it requires an explicit future owner decision; “Blocked” requires external facts/evidence.
