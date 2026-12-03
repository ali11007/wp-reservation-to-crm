# Testing Strategy

**Last updated:** 2026-12-02

## Local behavior tests

1. Active service returns only its active assigned doctors; assignment removal invalidates affected holds but not unrelated doctor slots.
2. A doctor returns every local grid slot for today plus 29 dates, in site timezone; public output reveals only selectable/disabled state.
3. Two simultaneous selection attempts yield one valid ten-minute hold.
4. Hold expiry, explicit change/cancel, deactivation, assignment removal, global-grid change, and administrator disable invalidate the hold; refresh preserves it.
5. Final submission requires matching service, doctor, slot, active hold, first/last name/mobile/details, terms, and CAPTCHA.
6. Person lookup no/one/multiple/failure cases enforce reuse/create/no-Deal sequencing; Person and Deal require non-empty IDs.
7. `deal_created` marks slot unavailable and shows “appointment booked”; persistence failure yields non-reopenable needs-review lock with same visitor success; no customer/booking row persists.
8. Non-2xx, API-error, malformed/missing response, or unknown Person/Deal operation, including configurable 15-second timeout, releases the slot, offers retry, and never claims success/replays automatically; raw Didar content never reaches visitors.
9. Incomplete Didar settings cannot save/enable; an unmapped local service extra is absent from the public form.
10. Locale-name completeness, exact grid divisibility, Jalali admin calendar, Persian-numeral title/date/time, Persian gender, Person/Deal mapping gate, duplicate-mobile Person-create race recovery, and multiple future bookings per mobile are covered.
11. Global grid changes invalidate holds; unsaved calendar drafts never leak to public reads; confirmed Deal/local-persistence failure produces non-reopenable needs-review lock and visitor success.
12. Concurrent calendar saves reject stale conflict; deletion tombstones and all past slot/hold states clean up only after slot end time.
13. Localization, accessibility, public endpoint protections, encrypted settings, encrypted-mobile-only failure logging, and rate limits continue to meet baseline requirements.

## Blocked integration tests

Sandbox contract tests must prove documented Person lookup/create and Deal-create requests, API-key redaction, actual runtime IDs, custom-field keys/types for all customer/booking data, success proof, errors/timeouts, rate limits, stored-mobile-format compatibility, and idempotency/duplicate handling. `04-integrations/didar-sandbox-test-report.md` is the required sanitized evidence record. No mock passes as evidence of Didar support.
