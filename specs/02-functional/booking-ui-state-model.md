# Booking UI State Model

**Status:** Testable plugin UI behavior; CRM outcome semantics remain blocked  
**Last updated:** 2026-11-26  
**Traceability:** FR-001–FR-030; BRL-003–BRL-018; SEC-002–SEC-008, SEC-016, SEC-018; REL-001–REL-003; AC-001–AC-007.

## State conventions

The UI is a public mobile-first guided flow rendered by `[mahan_clinic_booking]`. It is driven by safe REST envelopes in `03-architecture/rest-schema.md`; CRM raw data/errors are never displayed. “Accepted” means only adapter acceptance until CRM lifecycle discovery resolves OQ-005/OQ-007.

| State | Entry / behavior | Exit / testable transition | Source / status |
| --- | --- | --- | --- |
| `initial_loading` | Render shell, derive Polylang language/direction, obtain/validate form protection context. Form controls requiring REST remain unavailable. | Valid form context → `service_selection`; failure → `generic_error` with safe refresh/retry action. | FR-001, FR-028, SEC-005a; token bootstrap detail proposed |
| `service_selection` | Show code-defined services; no availability request before valid selection. | Select valid service → `availability_loading`; changing service clears slot and downstream review state. | FR-002, FR-011, AC-002; confirmed |
| `availability_loading` | Show selected service/week and non-selectable loading state. | Response → `availability_success`/`availability_empty`; safe error → `availability_error`; rate limit → `rate_limited`. | FR-003, FR-023; confirmed |
| `availability_success` | Render week, all returned dates/times; selectable state enabled and unavailable state disabled. | Choose selectable slot → `slot_selected`; navigate → `availability_loading`; Back → `service_selection`. | FR-003–FR-010; confirmed |
| `availability_empty` | Render selected week with an explicit localized no-availability message and no selectable slot. | Forward/allowed backward navigation or retry → `availability_loading`; Back → service selection. | FR-003, FR-006, FR-023; empty representation provisional |
| `availability_error` | Show no stale/guessed slots, a safe localized message, and retry. | Retry same request → `availability_loading`; service change → service selection. | FR-023, AC-004, PERF-001; confirmed |
| `slot_selected` | Preserve selected opaque slot and show patient-details step. | Back → availability success; valid details → `details_valid`; invalid → `details_invalid`; service change clears slot. | FR-010–FR-013; confirmed |
| `details_invalid` | Retain valid input, top summary plus inline localized field errors; focus summary after submit attempt. | Correct fields → `details_valid`; Back → slot selection. | FR-013–FR-017, UX requirements, AC-003; confirmed |
| `details_valid` | Details meet local schema and fixture/service eligibility. | Continue → `terms_captcha`; Back retains valid data. | FR-013–FR-017; CRM field mapping blocked |
| `terms_captcha` | Offer terms link/modal, unselected acceptance control, localized arithmetic CAPTCHA. | Open/close terms remains state; accept terms + valid CAPTCHA → `summary`; invalid/missing CAPTCHA → inline `captcha_invalid`. | FR-019–FR-022; confirmed |
| `summary` | Show selected service and clinic-local displayed time; allow back without needless data loss. Submission disabled if prerequisites are no longer valid. | Submit → `submitting`; Back → terms/CAPTCHA or details. | FR-012; BR-033; confirmed |
| `submitting` | Disable duplicate submit/navigation that changes payload; show progress. One request is issued. | Accepted → `accepted`; slot loss → `slot_unavailable`; transient/ambiguous → `transient_error`; rate limit → `rate_limited`; other → `generic_error`. | FR-024–FR-026, REL-002–003; confirmed routing, real mapping blocked |
| `accepted` | Show safe accepted result. Submitted browser values may remain visible in active view. | New flow/reload begins fresh flow. | FR-025, FR-027a; final content/status blocked |
| `slot_unavailable` | Explain that slot is no longer available; do not claim booking. Clear selected slot and direct/reload availability. | Choose a new slot → details; availability reload error → error state. | FR-024, AC-005; confirmed |
| `transient_error` | Safe retry-later result after CRM unavailable/error/ambiguous timeout. No queue, cached success, or automatic replay. | Visitor-initiated retry begins a new submission only after final CRM contract; selection correction is allowed. | FR-026, REL-002–003, AC-006; confirmed safety, final retry UX blocked |
| `rate_limited` | Safe localized retry-later message without counters/infrastructure detail. | After limit window/new allowed action, retry relevant operation. | SEC-002–005; confirmed |
| `generic_error` | Safe generic error and recovery action; preserve non-sensitive in-browser entries where appropriate. | Retry/refresh or navigate backward. | ADR-019, SEC-021; confirmed |

## Transition diagram

```mermaid
stateDiagram-v2
    [*] --> initial_loading
    initial_loading --> service_selection: form context valid
    initial_loading --> generic_error: safe setup failure
    service_selection --> availability_loading: choose service
    availability_loading --> availability_success: slots
    availability_loading --> availability_empty: no slots
    availability_loading --> availability_error: CRM-safe error
    availability_loading --> rate_limited: limit
    availability_success --> slot_selected: selectable slot
    availability_success --> availability_loading: week navigation
    slot_selected --> details_invalid: invalid submit
    slot_selected --> details_valid: valid details
    details_valid --> terms_captcha
    terms_captcha --> summary: terms + CAPTCHA valid
    summary --> submitting: submit
    submitting --> accepted
    submitting --> slot_unavailable
    submitting --> transient_error
    submitting --> rate_limited
    submitting --> generic_error
    slot_unavailable --> availability_loading
```

## Weekly navigation and selection rules

| Behavior | Testable rule | Source / status |
| --- | --- | --- |
| Initial week | Current clinic-local week; past dates cannot be selected. Previous control initially disabled. | FR-004–FR-005, BRL-007a; confirmed |
| Forward | Always request next week; plugin has no local future cutoff. CRM determines horizon. | FR-005–FR-006; real horizon blocked |
| Back | Enabled only for a week recorded as visited in this browser session. It never exposes an earlier unvisited week. | FR-005, BRL-007b; confirmed |
| Week starts | Saturday in Persian; Monday in Arabic/English. | FR-007; confirmed |
| Date representation | REST uses ISO Gregorian `YYYY-MM-DD`; Persian converts only presentation to Jalali. | FR-029, ADR-018; confirmed |
| Slot choice | Only `selectable` opaque slot IDs are selectable; disabled/unavailable items never become payload values. | FR-008, SEC-019; confirmed |

## Patient, terms, and CAPTCHA behavior

Name, E.164-style mobile, numeric age, and `Male`/`Female` are required before summary. Gender options are filtered to the selected service but never preselected; age is checked against the selected service range. Fixture tests must reject `Female` for `dummy_male_only_service` and age `<16` for `dummy_age_16_plus_service`. These fixtures are non-production and not real clinic rules (FR-013–FR-017; service catalog).

Terms opens in a modal or accessible in-flow panel without leaving the guided flow; acceptance is explicit. CAPTCHA prompt and validation follow active locale and require a server-issued, single-use, unexpired challenge. Failed validation shows top summary and inline fields, moves focus to summary, and preserves valid input (FR-019–FR-022; SEC-006–SEC-008; UX requirements).

## Presentation and accessibility constraints

- Persian and Arabic use RTL layout; English uses LTR. Polylang selects language; plugin i18n owns messages (FR-028; UX requirements).
- Persian presents Jalali/Saturday-first; Arabic and English Gregorian/Monday-first; all use 24-hour time (FR-007, FR-009, FR-029; AC-007).
- Mobile is the primary layout; errors, disabled state, focus movement, and modal operation must remain usable by keyboard and assistive technology (FR-030; detailed accessibility criteria are proposed test requirements).
- Error/success wording must not state a final appointment status, reference, or notification result until CRM discovery (FR-027, OQ-005, OQ-007).

## Open dependencies

CRM acceptance lifecycle, final success content, real field mapping, slot/time-zone semantics, and retry/idempotency procedures are blocked by BLK-001/002/003, OQ-005/OQ-007, and DM-OQ-001–005. This model defines UI recovery only; it does not approve implementation.
