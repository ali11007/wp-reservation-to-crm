# Specification Review

**Status:** Interview-refactored; final implementation inputs pending
**Last updated:** 2026-12-02

## Consistent current baseline

- WordPress owns appointment configuration and local availability; Didar only receives a new Deal after submission.
- The visitor chooses active service, assigned doctor, and a locally available capacity-one slot across today plus 29 calendar dates.
- Dedicated custom tables/database constraints protect ten-minute holds and booked states; stale calendar saves are rejected.
- WordPress resolves/creates a Didar Person, then creates a Deal; confirmed Deal/local-persistence failure stays needs-review locked, while other failure/ambiguity releases the slot.
- WordPress stores no customer/booking record after the result; all past slot/hold/status/tombstone data cleans up after end time.
- Admins use `manage_options`, configure doctors/services/assignments/Jalali grid/slots, and receive warnings for high-impact changes.
- Didar Person/Deal/custom-field endpoints are documented; required custom-field map/runtime IDs and sandbox evidence remain pending.

## Current blockers

1. Didar runtime IDs, custom-field types/keys, error/idempotency contract, credentials, and sandbox access.
2. Initial real doctor/service data, explicit localized terms text, and approved Developer Deal-field map.

No document authorizes implementation code or assumes unverified Didar capabilities.
