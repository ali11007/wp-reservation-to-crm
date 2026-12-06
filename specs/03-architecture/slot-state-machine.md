# Slot State Machine

**Status:** Authoritative state semantics.
**Last updated:** 2026-12-06

| Effective state | Meaning / public view | Allowed transition and actor | Forbidden / cleanup |
| --- | --- | --- | --- |
| `unconfigured` | No saved `DoctorSlot`; disabled. | Calendar save creates `available` or ordinary `unavailable` configuration. | A hold cannot exist; no row cleanup needed. |
| `available` | Enabled, future, valid configured capacity row; selectable. | Public acquire produces effective `held`; booking start produces `booking_in_progress`; admin disable/global change produces `unavailable`; calendar save may remove configuration. | Cannot become `booked` without matching commit lease. |
| `held` | `available` row with one unexpired hold; public disabled. | Exact release/expiry/invalidation returns `available`; booking start returns `booking_in_progress`; admin invalidation returns `unavailable`/unconfigured. | Admin never directly edits hold ownership; stale token cannot release. |
| `booking_in_progress` | Durable external-commit lease; public disabled. | Matching worker confirmed Deal -> `booked`; matching worker definite failure or handled ambiguous response -> `available`; expired/interrupted unknown -> `needs_review_locked`. | No acquire, calendar reopening, or automatic availability recovery. |
| `booked` / `unavailable` | Confirmed Deal (`booked`) or durable administrator/global unavailable configuration; both public disabled. | A revision-checked calendar save may change ordinary `unavailable` to `available` or remove it only if not subject to the booked-day/global-reset rule; it may set `available` to `unavailable`. `booked` is terminal until past-slot cleanup. | `booked` never becomes publicly available by ordinary edit. |
| `needs_review_locked` | Confirmed/potentially confirmed external operation cannot be safely represented otherwise; public disabled. | Authorized incident workflow may only finalize -> `booked`/`unavailable`. | Cannot release, delete early, or reopen; cleanup only after end time. |

Persisted `DoctorSlot.state` values are `available`, `unavailable`, `booking_in_progress`, `booked`, and `needs_review_locked`; `unconfigured` and `held` are derived. Every transition locks the slot row `FOR UPDATE`; multi-slot administration locks ascending ID and calendar revision first as specified in the companion documents.

Invariants: capacity is one (one slot row plus unique active hold); at most one active hold per slot and context (`UNIQUE(slot_id)`, `UNIQUE(context_hash)`); expired rows do not block (`expires_at` predicate under lock); exact token hash protects release; confirmed booking cannot reopen; needs-review cannot reopen; drafts are separate tables/public queries exclude them; revision comparison precedes all calendar writes; no schema stores customer, Deal ID, payload, or booking history. Terminal/past rows are deleted after `ends_at_utc`, never earlier.
