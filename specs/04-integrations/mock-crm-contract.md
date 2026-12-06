# Mock Didar Adapter Contract (`MockDidarAdapter`)

**Status:** Development/test-only; required automated integration test boundary
**Last updated:** 2026-12-06

| `MockDidarAdapter` operation/result | Plugin behavior |
| --- | --- |
| `findPerson.none` | Call `createPerson`. |
| `findPerson.one(id)` | Reuse the ID. |
| `findPerson.multiple`, failure, unknown | Running worker releases matching commit lease/slot; no Person/Deal call; safe retry. |
| `createPerson.created(id)` | Call `createDeal`. |
| `createPerson.duplicate_mobile_race` | Perform one fresh lookup; continue only on exactly one result. |
| `createPerson` failure/unknown/no ID | Running worker releases matching commit lease/slot without automatic replay; no Deal call; safe retry. |
| `createDeal.created(id)` | Mark slot `booked`; show “appointment booked.” If local persistence fails, retain `needs_review_locked` and still show success. |
| `createDeal` rejection/failure/unknown/no ID | Running worker releases matching commit lease/slot without automatic replay; safe retry (accepted duplicate-Deal risk). |

`MockDidarAdapter` validates the required call order and local effects when the booking worker receives an outcome and finishes its local operation. It does not claim actual Didar runtime writability, error/status, rate-limit, or idempotency behavior. Because no Didar Sandbox or separate CRM test environment exists and synthetic production CRM tests are prohibited, `MockDidarAdapter` is the required automated CRM boundary for integration tests (paired with controlled HTTP fakes/mocks for HTTP transport tests).

Distinct from a worker-handled failure or ambiguous response above, if the PHP worker terminates or the 120-second `booking_in_progress` commit lease expires before an external outcome is resolved, recovery must transition the slot to `needs_review_locked` (never automatically `available`), persist no customer or CRM payload for recovery, and allow only administrator finalization to `booked` or `unavailable`.
