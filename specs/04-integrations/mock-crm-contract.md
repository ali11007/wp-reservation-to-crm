# Mock Didar Adapter Contract

**Status:** Development/test-only
**Last updated:** 2026-12-03

| Mock operation/result | Plugin behavior |
| --- | --- |
| `findPerson.none` | Call `createPerson`. |
| `findPerson.one(id)` | Reuse the ID. |
| `findPerson.multiple`, failure, unknown | Release slot; no Person/Deal call; safe retry. |
| `createPerson.created(id)` | Call `createDeal`. |
| `createPerson.duplicate_mobile_race` | Perform one fresh lookup; continue only on exactly one result. |
| `createPerson` failure/unknown/no ID | Release slot; no Deal call; safe retry. |
| `createDeal.created(id)` | Mark slot unavailable; show “appointment booked.” If persistence fails, retain needs-review lock and still show success. |
| `createDeal` rejection/failure/unknown/no ID | Release slot; safe retry; no automatic replay. |

The mock validates the required order and local effects only. It does not claim actual Didar error/status/idempotency behavior. It is the required automated CRM test boundary because synthetic production CRM tests are prohibited.
