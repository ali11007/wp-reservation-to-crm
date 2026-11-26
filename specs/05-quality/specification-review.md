# Specification Review

**Status:** Phase 08 review complete; final approval and implementation blocked by listed dependencies  
**Last updated:** 2026-11-26

## Review conclusion

The Release 1 business scope, guided booking flow, local architecture, public plugin API boundary, and baseline security/performance/reliability controls are sufficiently specified for preliminary design. The specifications are **not implementation-ready** because the CRM contract and service catalog are missing. This is an intentional stop condition, not a design gap to be filled by assumptions.

## CRM-independent preparation artifacts

The following preparation artifacts refine only mock, plugin-owned, and planning behavior. They do not alter confirmed requirements, claim CRM capabilities, or remove any final-approval blocker:

- `04-integrations/mock-crm-contract.md` — deterministic development/test-only adapter double, fixture behavior, and replacement checklist.
- `03-architecture/rest-schema.md` — public plugin REST schemas through the adapter boundary; real CRM mapping remains excluded.
- `02-functional/booking-ui-state-model.md` — testable UI states, recovery, navigation, and localization behavior.
- `05-quality/testing-strategy.md` — mock-ready coverage and explicit sandbox-blocked contract tests.
- `06-implementation/implementation-plan.md` and `06-implementation/tasks.md` — blocked-aware planning only; no production work is scheduled under the current gate.

The final-approval and implementation blockers below remain unchanged.

## Completion-criteria assessment

| Required review criterion | Assessment | Evidence / blocker |
| --- | --- | --- |
| Critical business workflows documented | Pass, provisional CRM outcome | Guided flow and failure paths are documented in `02-functional/appointment-workflows.md`. CRM acceptance lifecycle remains unknown. |
| Functional requirements defined | Pass, with open catalog/CRM dependencies | FR-001 through FR-030 are defined in `02-functional/functional-requirements.md`. |
| CRM integration requirements understood | Blocked | CRM product, API, auth, endpoints, and lifecycle are unknown. |
| Data ownership/synchronization clear | Pass at ownership level; mapping blocked | CRM owns operational records; WordPress owns no appointment store. API mapping is blocked. |
| Database/architecture decisions documented | Pass, provisional adapter | Architecture ADRs and no-local-appointment-storage model are documented. |
| Security requirements defined | Pass, with deployment verification pending | `05-quality/security-requirements.md`; protected log access must be verified on production hosting. |
| Acceptance criteria exist | Pass, partial | Core workflow criteria exist; CRM contract-specific criteria await API documentation. |
| Dependencies/external limitations identified | Pass | CRM, service catalog, final terms, and host log protection are explicit. |
| Open questions/assumptions documented | Pass | Discovery, data model, integration, and API documents label unknowns explicitly. |

## Approved Release 1 baseline

- Guest-only, mobile-first guided booking flow embedded as `[mahan_clinic_booking]`.
- Service → CRM-backed weekly availability → patient details → terms/CAPTCHA/summary → CRM submission.
- One location; clinicians assigned internally; no appointment types beyond services.
- Services are code-defined and support duration, extra fields, availability mapping, and age/gender eligibility.
- Required base fields: name, E.164 mobile, numeric age, and gender; eligibility is enforced locally.
- Persian/Jalali/Saturday-first; Arabic and English/Gregorian/Monday-first; all use 24-hour times; Polylang supplies active language.
- CRM is the source of truth for availability, appointments, staff work, reports, and notifications.
- No local appointment/patient data store, local booking queue, availability cache, patient account, OTP, payment, cancellation/rescheduling UI, staff appointment UI, or WordPress reports.
- Modular PHP 8.2+; Composer PSR-4; React via WordPress packages; `@wordpress/scripts`; WordPress REST/HTTP APIs; custom Jalali-capable weekly UI.
- Admin-only CRM settings; encrypted non-autoloaded credentials; secrets never in browser/logs.
- Plugin-internal anti-abuse controls, CAPTCHA, HTTPS/TLS, redacted/structured logs, and 30-day retention.

## Implementation blockers

| ID | Blocking input | Owner | Required result |
| --- | --- | --- | --- |
| BLK-001 | CRM product, version, API documentation, credentials, and test/sandbox access. | Project owner | Verifiable integration contract. |
| BLK-002 | CRM availability and booking semantics, including authentication, field mapping, service/slot IDs, statuses, concurrency, idempotency, and errors. | Project owner / CRM vendor | Completed `04-integrations/crm-api-mapping.md` and adapter contract. |
| BLK-003 | Release 1 service catalog. | Project owner / clinic | Each service's stable key, localized name, duration, CRM mapping, extra fields, eligibility, and availability mapping. Two non-production fixtures exist for specification/testing progress only. |
| BLK-004 | Final booking terms text. | Project owner / clinic/legal owner | Replace plugin placeholder before launch. |
| BLK-005 | Hosting verification that `wp-content/uploads/mahan-clinic-logs/` is non-public by direct HTTP access. | Project owner / deployer | Pre-launch evidence of denied public access. |

## Non-blocking implementation details to finalize during planning

- Complete input-validation/escaping matrix per final service fields.
- Assign concrete JSON request/response schemas after CRM mapping.
- Confirm CRM settings-page fields/authentication controls.
- Define testing fixtures from sandbox/test data.
- Define deployment checklist and versioning/rollback process for manual uploads.

## Recommendation

Do not approve final architecture or begin implementation until BLK-001 through BLK-004 are resolved. BLK-005 must be verified before production launch.
