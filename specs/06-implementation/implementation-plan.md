# Blocked-Aware Implementation Plan

**Status:** Planning only; no implementation authorization  
**Last updated:** 2026-11-26  
**Traceability:** Specification review BLK-001–BLK-005; FR-001–FR-030; SEC-001–SEC-021; REL-001–REL-004; PERF-001–PERF-005.

## Gate

The current approved state permits documentation, mock contracts, test planning, and review artifacts only. It does **not** permit plugin code, dependency installation, build configuration, or production implementation. The sequence below is intentionally conditional; completing a planning task does not approve a dependent task.

| Track | Entry condition | Exit condition |
| --- | --- | --- |
| Pre-CRM, specification/preparation only | Current gate | Preparation artifacts reviewed; blockers retained |
| Potential foundation implementation | Project owner explicitly revises CRM prerequisite and authorizes a bounded scope | Written scope approval plus implementation evidence; does not unblock CRM work |
| CRM-blocked implementation | BLK-001/002 and applicable catalog data are resolved | Sandbox-backed adapter/map evidence and tests pass |
| Pre-launch | Integration and release candidate exist | Catalog, terms, deployment/security and final approval evidence complete |

## 1. Pre-CRM, specification/preparation only

| ID | Task | Dependency | Status | Verifiable completion condition | Traceability |
| --- | --- | --- | --- | --- | --- |
| PRE-001 | Maintain mock adapter contract and deterministic fixtures | Existing specs | Complete in current preparation package | `04-integrations/mock-crm-contract.md` describes inputs, outcomes, failure fixtures, isolation and replacement checklist. | FR-023–026; REL-001–003 |
| PRE-002 | Maintain plugin-owned REST boundary schema | PRE-001, API design | Complete in current preparation package | `03-architecture/rest-schema.md` has all three endpoints, envelope, safe errors, known validation and pending CRM items. | ADR-003, ADR-018–021; SEC-001–008 |
| PRE-003 | Maintain UI state/error behavior | PRE-002, UX requirements | Complete in current preparation package | State model covers guided flow, navigation, errors, localization and accessibility behavior. | FR-001–030; AC-001–007 |
| PRE-004 | Maintain test strategy and traceability evidence template | PRE-001–003 | Complete in current preparation package | Testing strategy separates fixture-ready and CRM-blocked tests. | SEC/REL/PERF; AC-001–007 |
| PRE-005 | Review cross-document consistency and retain final blockers | PRE-001–004 | Complete after review update | Specification review links artifacts and states unchanged blockers. | BLK-001–005 |
| PRE-006 | Obtain/review real CRM discovery materials | External owner/vendor | Blocked | Product/version, docs, credentials, sandbox, and technical contact are supplied. | BLK-001 |

## 2. Potential foundation implementation — conditional only

No item in this track is scheduled or authorized. It can begin only after a project-owner written revision of the no-implementation gate defines allowed files, behavior, test approach, and whether mocks may be used. It must not add a real adapter or infer CRM behavior.

| ID | Task | Dependency | Status | Verifiable completion condition | Traceability |
| --- | --- | --- | --- | --- | --- |
| FND-001 | Approve limited foundation scope | Owner decision superseding current gate | Blocked | Written approval identifies permitted non-CRM components and preserves all CRM blockers. | Specification review; ADR-001–007 |
| FND-002 | Implement only approved local validation/REST/UI shell with isolated test double | FND-001 | Not scheduled | Code review and fixture tests prove no real CRM fallback, queue, cache, or patient persistence. | FR-001–022; SEC-011; PERF-001/005 |
| FND-003 | Implement approved token/CAPTCHA/rate-limit controls | FND-001 | Not scheduled | Tests demonstrate SEC-002–008 and SEC-005a/b before adapter call. | SEC-001–008 |
| FND-004 | Review foundation against current gate | FND-002/003 | Not scheduled | Owner confirms scope did not claim production readiness or replace CRM discovery. | BLK-001–003 |

## 3. CRM-blocked implementation

| ID | Task | Dependency | Status | Verifiable completion condition | Traceability |
| --- | --- | --- | --- | --- | --- |
| CRM-001 | Record verified CRM mapping/auth/settings design | BLK-001, ADR-P-001/003 | Blocked | `crm-api-mapping.md` contains vendor-supported mapping; no unknown fields remain disguised as facts. | BLK-001/002 |
| CRM-002 | Approve real catalog and mappings | BLK-003 | Blocked | Every real service has key, localization, duration, eligibility, extras, CRM/availability mapping. | BR-002/003; service catalog |
| CRM-003 | Implement real adapter and secure settings | CRM-001/002 and explicit implementation approval | Blocked | Adapter uses documented auth/TLS/timeouts; settings are encrypted/non-autoloaded and secrets absent from browser/logs. | ADR-007/013/015/024/028; SEC-009/010/017 |
| CRM-004 | Map real availability and booking outcomes | CRM-003, sandbox | Blocked | Contract tests establish slot/date/time-zone, lifecycle, errors, concurrency, idempotency and ambiguity procedure. | FR-023–027; REL-001–003 |
| CRM-005 | Finalize success/retry copy and UI behavior | CRM-004, OQ-005/007 | Blocked | Approved CRM lifecycle/reference/notification statements replace provisional copy. | FR-025–027 |
| CRM-006 | Execute sandbox acceptance/security tests | CRM-003–005 | Blocked | Eventual contract-test suite passes with recorded sandbox evidence. | Testing strategy |

## 4. Pre-launch

| ID | Task | Dependency | Status | Verifiable completion condition | Traceability |
| --- | --- | --- | --- | --- | --- |
| LAUNCH-001 | Replace all dummy fixtures with launch catalog | CRM-002 | Blocked | No dummy service can appear in release configuration. | BLK-003 |
| LAUNCH-002 | Approve and localize final booking terms | BLK-004 | Blocked | Placeholder terms removed; terms review evidence recorded. | FR-019–021 |
| LAUNCH-003 | Verify protected runtime logs on host | Deployment host, BLK-005 | Blocked | Direct HTTP access is denied; 30-day cleanup and encrypted mobile exception verified. | SEC-012–015 |
| LAUNCH-004 | Perform real CRM sandbox acceptance and operational review | CRM-006 | Blocked | Acceptance cases and failure paths pass using real sandbox contract. | AC-001–007 |
| LAUNCH-005 | Final specification/release approval | LAUNCH-001–004 | Blocked | Owner records final approval after all blockers close. | Specification review |

## Planning decision log

Preserved decisions: CRM source of truth; synchronous calls; no local patient/appointment store, availability cache, queue, or ambiguous replay; ISO Gregorian API dates; localization rules; REST envelope; security limits/timeouts. Unresolved decisions remain CRM auth/mapping/status/concurrency/idempotency, real catalog, final terms, and host log access. This plan does not change any ADR or grant implementation permission.
