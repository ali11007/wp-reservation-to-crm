# Mock CRM Adapter Contract

**Status:** Provisional, development/test-only; not a CRM integration contract  
**Last updated:** 2026-11-26  
**Traceability:** FR-002–FR-027a; BRL-003–BRL-018; SEC-011, SEC-018–SEC-020; REL-001–REL-003; PERF-001–PERF-003; AC-001–AC-006.

## Purpose and boundary

This document defines a deterministic adapter double for specification, test design, and later isolated development. It is **not** evidence of CRM capability and must never be enabled as an implicit production fallback. It makes no claim about the future CRM's endpoints, authentication, field names, statuses, rate limits, time zone handling, idempotency, notifications, or concurrency guarantees.

Mock acceptance means only **“the configured mock accepted the attempt.”** It is not an appointment confirmation, reservation, CRM acceptance model, or a promised visitor-facing production status. Real adapter behavior remains blocked by BLK-001 and BLK-002.

| Item | State | Source / dependency |
| --- | --- | --- |
| Adapter operations and synchronous boundary | Confirmed conceptual boundary | FR-023–FR-026; CRM integration contract |
| Canonical mock fields/outcomes below | Provisional mock-only | Defined here; replace after CRM discovery |
| Real CRM request/response/auth/status mapping | Blocked | BLK-001, BLK-002; ADR-P-001 |

## Neutral conceptual operations

These are internal neutral names, not CRM requests.

| Operation | Conceptual input | Local validation before adapter | Result |
| --- | --- | --- | --- |
| `getAvailability` | `serviceKey`, `weekStart` (ISO Gregorian `YYYY-MM-DD`), `locale` | Known service; canonical week representation | Canonical mock availability or classified mock failure |
| `submitBooking` | `serviceKey`, opaque `slotId`, locally validated `patient` values | Service/slot allowlist, eligibility, CAPTCHA, token/cookie; terms are not forwarded | Classified mock booking outcome |

`patient` is an ephemeral locally collected object: `name`, `mobile`, `age`, `gender`, plus only configured extra fields. It is not a declaration that these fields are accepted by or sent to the real CRM. CAPTCHA data and terms acceptance are never adapter inputs (FR-021; database design).

## Canonical mock availability response

The mock returns this **test fixture shape only** after a valid conceptual request:

```json
{
  "weekStart": "2026-11-23",
  "clinicTimeZone": "pending-real-contract",
  "slots": [
    {
      "slotId": "mock-slot-opaque-a1",
      "startAt": "2026-11-24T14:30:00",
      "endAt": "2026-11-24T15:00:00",
      "state": "selectable"
    },
    {
      "slotId": "mock-slot-opaque-b2",
      "startAt": "2026-11-24T15:00:00",
      "endAt": "2026-11-24T15:30:00",
      "state": "unavailable"
    }
  ]
}
```

`slotId` is opaque: the browser must return it unchanged and neither infer, parse, construct, nor treat it as a CRM ID. `startAt`/`endAt` are ISO Gregorian clinic-local date-time values without an asserted real-CRM offset convention. `state` is only `selectable` or `unavailable`; unavailable slots render disabled (FR-008). The future adapter conversion and real time-zone contract are blocked by DM-OQ-003.

## Mock booking classifications

| Classification | Plugin-facing code | Retry behavior | Required UI meaning | Status |
| --- | --- | --- | --- | --- |
| Accepted | `accepted` | No automatic repeat | Show mock-accepted result only | Provisional mock-only |
| Slot unavailable | `slot_unavailable` | Visitor selects another slot | Return to/reload availability | Confirmed behavior; real mapping blocked (FR-024) |
| Validation/rejection | `validation_error` | Correct local/mock-indicated input | Show safe field/general error; no success | Local validation confirmed; real reason mapping blocked |
| Transient unavailable/error | `crm_unavailable` | Visitor may initiate a fresh retry | Safe retry-later result; no queue | Confirmed (FR-026) |
| Ambiguous timeout | `crm_unavailable` with `ambiguous: true` internal-only | **No automatic replay** | Do not claim an appointment; advise retry later per final UX | Confirmed safety rule (REL-002, REL-003); real handling blocked |

The public REST envelope never exposes `ambiguous`, raw mock details, or CRM-like diagnostics.

## Deterministic fixture scenarios

Scenario selection is explicit test configuration, never random input, and is isolated from production configuration. Fixture data is non-production only.

| Fixture ID | Trigger/configuration | Purpose and expected result | Traceability / state |
| --- | --- | --- | --- |
| MOCK-AV-001 | `availability_success` | Returns the canonical response with selectable and unavailable slots. | FR-003, FR-008; provisional mock |
| MOCK-AV-002 | `availability_empty` | Returns a valid week with `slots: []`; UI shows empty state, not an error. | FR-003, FR-023; provisional mock |
| MOCK-AV-003 | `availability_malformed` | Produces a deliberately invalid adapter result; plugin rejects it safely as `crm_unavailable`, displays no slots, and logs redacted diagnostic data. | FR-023, SEC-018, SEC-021; provisional mock |
| MOCK-AV-004 | `availability_delayed` plus explicit delay | Responds after configured test delay; at/exceeding the availability timeout yields safe retryable failure. | REL-001; provisional mock |
| MOCK-BK-001 | `booking_accepted` | Returns mock `accepted`; UI may show only mock-accepted test result. | FR-025; provisional mock |
| MOCK-BK-002 | `slot_lost` for a previously selectable `slotId` | Returns `slot_unavailable`; no success/queue; UI returns to selection. | FR-024, AC-005; provisional mock outcome exercising confirmed behavior |
| MOCK-BK-003 | `booking_rejected` | Returns validation/rejection, optionally a safe local field key; no CRM claim. | FR-013–FR-016, SEC-018; provisional mock |
| MOCK-BK-004 | `booking_transient_failure` | Returns `crm_unavailable`; no local queue and visitor-initiated retry only. | FR-026, PERF-005; provisional mock |
| MOCK-BK-005 | `booking_timeout_ambiguous` | Delays beyond explicit booking timeout and reports ambiguous internal outcome; no replay and no success. | REL-002, REL-003; provisional mock |
| MOCK-BK-006 | `booking_delayed` plus explicit delay below timeout | Confirms loading behavior and a single attempt without nondeterminism. | FR-025, REL-002; provisional mock |

## Dummy-service fixture rules

Both entries originate from the non-production catalog and are not clinic offerings.

| Service key | Explicit mock validation | Expected deterministic outcome | Source / status |
| --- | --- | --- | --- |
| `dummy_male_only_service` | `gender: "Female"` | Reject as `validation_error` for `patient.gender`; no adapter booking acceptance. | Service catalog; FR-015; confirmed fixture rule |
| `dummy_age_16_plus_service` | numeric `age < 16` | Reject as `validation_error` for `patient.age`; no adapter booking acceptance. | Service catalog; FR-016; confirmed fixture rule |

The server owns these checks; a manipulated browser request must not bypass them (SEC-018–SEC-020). They do not establish real service eligibility (BLK-003).

## Replacement checklist after CRM discovery

Before any real adapter is approved, replace or remove every mock-only element below and record evidence in `crm-api-mapping.md`:

1. Replace neutral operation inputs with documented real authentication, endpoint, request, response, and TLS requirements.
2. Replace mock service keys and mappings with the approved service catalog and stable CRM mappings.
3. Replace opaque mock `slotId`, local date-time convention, states, horizon, and time-zone assumptions with verified CRM semantics.
4. Map documented CRM statuses/errors to the approved safe public categories; preserve raw details only in redacted logs.
5. Verify real revalidation/create atomicity, duplicate matching, idempotency, timeout behavior, rate limits, and ambiguity procedure; update REL/UX decisions where needed.
6. Replace mock acceptance copy with CRM-approved lifecycle/status/reference content.
7. Run contract tests against sandbox data; remove all mock selection from production settings and prove no fallback path exists.

**Blocked dependencies:** BLK-001, BLK-002, BLK-003, OQ-005, OQ-007, DM-OQ-001–DM-OQ-005, ADR-P-001–ADR-P-003.
