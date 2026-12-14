# Specification Review

**Status:** Official Didar documentation and fixed Deal-field map reviewed; implementation active under execution backlog; production-only launch activation pending
**Last updated:** 2026-12-06

## Consistent current baseline

- WordPress owns appointment configuration and local availability; Didar only receives a new Deal after submission.
- The visitor chooses active service, assigned doctor, and a locally available capacity-one slot across today plus 29 calendar dates.
- Dedicated custom tables/database constraints protect ten-minute holds and booked states; stale calendar saves are rejected.
- WordPress resolves/creates a Didar Person, then creates a Deal; confirmed Deal with local-persistence failure and interrupted/expired `booking_in_progress` commits recover to `needs_review_locked` (never automatically reopened), while definite failures or worker-handled ambiguous Didar outcomes release the matching commit lease/slot without automatic replay.
- WordPress stores no customer/booking record after the result; all past slot/hold/status/tombstone data cleans up after end time.
- Admins use `manage_options`, configure doctors/services/assignments/Jalali grid/slots, and receive warnings for high-impact changes.
- Didar Person/Deal/custom-field endpoints, base URL, API-key transport, required creation fields, and Release 1 fixed Deal-field metadata/mapping are documented (Release 1 has no service-specific extras); restricted production credentials/runtime IDs, actual production field writability/value formats, and production runtime behavior remain unverified.

## Production launch blockers (do not block local implementation)

1. Restricted production API key and owner/pipeline/stage runtime IDs, plus unverified production behavior (field writability, accepted value formats, error/idempotency contract, rate limits, legacy mobile compatibility). No Didar Sandbox or CRM test account exists; automated integration tests use `MockDidarAdapter` and controlled HTTP fakes/mocks, synthetic production CRM tests are prohibited, and the clinic owner must accept those production-only risks before enablement.
2. Initial real doctor/service launch data and explicit localized terms text (operational launch configuration, not code implementation blockers).

Implementation proceeds immediately under [Implementation Breakdown](../06-implementation/implementation-breakdown.md) using `MockDidarAdapter` and controlled HTTP fakes/mocks; no document assumes unverified Didar runtime capabilities or authorizes synthetic production CRM tests. Local `AC-001`–`AC-012` acceptance evidence and remaining production-only / offline-CI caveats are recorded in [Release-Candidate Local Acceptance & Evidence Status](release-candidate-evidence.md).
