# Testing Strategy

**Status:** Preparation strategy; production adapter verification blocked  
**Last updated:** 2026-11-26  
**Traceability:** AC-001–AC-007; FR-001–FR-030; SEC-001–SEC-021; REL-001–REL-004; PERF-001–PERF-005; ADR-018–ADR-030.

## Test principles and evidence

Testing proves plugin-owned behavior with deterministic mock scenarios before CRM discovery. It must never turn mock acceptance into evidence of a real appointment. Tests must assert no CRM call after local validation, CAPTCHA, token/cookie, origin, or rate-limit rejection; no availability cache; no booking queue/replay; and redacted logs. Each result records fixture/configuration, requirement IDs, result, and unresolved dependency.

| Layer | Immediate scope with mock | Blocked scope |
| --- | --- | --- |
| PHP unit | Input/eligibility, date/week rules, response normalization, error classification, token/CAPTCHA/rate-limit policy. | Real CRM serialization/auth/response semantics. |
| Integration | Adapter double, REST controller boundary, transient CAPTCHA lifecycle, log encryption/redaction and storage-policy tests. | Sandbox HTTP/TLS, CRM rate limits and concurrency. |
| API | All public envelopes, headers/cookie/origin/HTTPS enforcement, field errors, limits, safe failures. | CRM request/response contract and real status mappings. |
| React/component | Guided states, calendar, summary, errors, retry, RTL/LTR and focus. | Final CRM status/reference copy. |
| Accessibility/localization | Keyboard/focus, semantic controls, modal behavior, translated strings, Jalali/Gregorian/week starts. | Final clinic terminology/terms translations. |
| Manual acceptance | AC-001–AC-007 with fixtures; mobile devices/browsers and protected-log deployment rehearsal. | Sandbox acceptance and production-host log access evidence. |

## Required immediate automated coverage

| Test ID | Case and expected assertion | Source / status |
| --- | --- | --- |
| TS-001 | Valid dummy service and `MOCK-AV-001` returns only normalized selectable/unavailable slots; no cache is read/written. | FR-003, FR-008, FR-023; PERF-001; mock-ready |
| TS-002 | `MOCK-AV-002` renders a localized empty week; `MOCK-AV-003` never renders malformed/stale slots and becomes safe error. | FR-023, AC-004, SEC-018; mock-ready |
| TS-003 | `Female` for male-only fixture and age `<16` for 16+ fixture return field errors and do not invoke booking adapter. | FR-015–FR-016, AC-003, SEC-018–020; mock-ready |
| TS-004 | Persian displays Jalali/Saturday-first; Arabic/English Gregorian/Monday-first; REST payload remains ISO Gregorian; all times 24-hour. | FR-007, FR-009, FR-029, AC-007; mock-ready |
| TS-005 | Initial previous-week disabled; forward makes one request; back only reaches session-visited weeks; no past selection/local horizon. | FR-004–FR-006; mock-ready |
| TS-006 | CAPTCHA has no patient state, expires, is single-use after success, and invalid/used/expired answers cannot submit. | FR-022, SEC-006–008; mock-ready |
| TS-007 | Missing/expired/mismatched form token/cookie or bad same-origin header is rejected before CAPTCHA/CRM; HTTPS refusal is safe. | SEC-005a/b, SEC-016; mock-ready |
| TS-008 | 61st availability/minute, 11th CAPTCHA/10m, and 6th booking/10m yield safe localized `rate_limited`; raw IP is absent and booking adapter is not invoked. | SEC-002–005c, PERF-003; mock-ready |
| TS-009 | Slot lost fixture yields `slot_unavailable`, clears selection, never success/queue; transient failure yields retry-later with no queue. | FR-024–026, AC-005/006, PERF-005; mock-ready |
| TS-010 | Availability >10s and booking >15s simulated timeout return safe unavailable; ambiguous booking produces no automatic replay and no success. | REL-001–003; mock-ready |
| TS-011 | Only qualifying booking-submission failure may log encrypted full E.164 mobile; all other logs omit patient values, credentials, tokens, and raw CRM data; JSON Lines/30-day cleanup verified. | SEC-009, SEC-011–015; mock-ready except host check |
| TS-012 | Changing service clears slot; terms required but absent from adapter input; accepted result may retain browser values only. | FR-011, FR-020–021, FR-027a, AC-002; mock-ready |

## Component, accessibility, and manual checks

Component tests cover every UI state/transition in `booking-ui-state-model.md`, including loading, empty, retry, disabled controls, duplicate-submit prevention, rate-limit recovery, and generic errors. Accessibility tests require labelled inputs, semantic buttons, perceivable disabled states, keyboard calendar and terms-modal operation, error-summary focus, inline field association, and RTL visual/order checks. These are **proposed test requirements requiring review** where no existing numbered criterion states a specific WCAG technique; they implement FR-030 and UX requirements.

Manual acceptance repeats AC-001–AC-007 across supported locales and phone/mobile viewport, using explicitly selected mock fixtures. It also verifies the dummy services are visibly marked non-production in test context and never treated as launch services.

## Eventual CRM adapter contract tests — blocked

After sandbox access, write provider-backed contract tests before enabling the adapter. They must prove, from CRM documentation plus sandbox evidence:

1. Authentication, credential lifecycle, HTTPS/TLS validation, endpoints, request methods/fields, and redaction rules.
2. Service mapping, availability week/date/time-zone semantics, opaque slot identity, empty/horizon/pagination behavior, and disabled state mapping.
3. Booking field mapping, patient matching/duplicates, omitted terms/CAPTCHA, and which result fields are safe to show.
4. Acceptance, rejection, slot-loss, transient, timeout, malformed-response, and rate-limit mappings to safe plugin categories.
5. Atomicity/revalidation, concurrency, idempotency, and the manual procedure for ambiguous create timeouts; prove no automatic replay.
6. CRM-owned notification/status lifecycle and reference behavior.

These are blocked by BLK-001/002/003, ADR-P-001–003, DM-OQ-001–005, OQ-005/OQ-007. Production acceptance also requires BLK-005 direct HTTP verification of the protected log directory.

## Exit criteria

Pre-CRM testing is complete when TS-001–TS-012 are specified against deterministic fixtures and their evidence format is reviewed; it does not permit production implementation. Adapter acceptance is complete only after documented sandbox contract tests pass, real catalog/terms are approved, and the specification-review blockers are closed.
