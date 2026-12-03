# Atomic Slot Hold and Booking-Commit Protocol

**Status:** Authoritative for capacity, hold, invalidation, booking commit, cleanup, and recovery.
**Last updated:** 2026-12-03

## Database contract and terminology

Release 1 supports MySQL 5.7+ and MariaDB 10.3+ (the conservative WordPress deployment baseline), with **InnoDB** required for every plugin table and a UTC-capable database connection. MySQL 8 / MariaDB 10.5+ are preferred, but this protocol deliberately does not use partial indexes, `SKIP LOCKED`, check constraints, CTEs, JSON indexes, or generated-column uniqueness. `DATETIME(6)` is UTC; site timezone is used only to generate/validate grid boundaries and present a slot.

`slot_id` is the binary UUID of one doctor + site-local start time. A `SlotHold` is the one current visitor lease, never a history record. `context_hash` is `BINARY(32)`, an HMAC/SHA-256 of a random, secure-cookie-bound opaque context secret; raw context and raw hold token are never stored. `hold_token_hash` is likewise `BINARY(32)`. A `HoldContext` is a non-customer, lease-serialization row. It is eligible for deletion once no hold references it; orphan cleanup removes it without reversing the context-then-slot lock order. A `booking_in_progress` slot has a database-backed commit lease, not a visitor hold.

All shown statements run on one `$wpdb` connection inside `START TRANSACTION` / `COMMIT` (rollback on every error), using `READ COMMITTED` if the hosting database permits setting it per transaction; otherwise default InnoDB `REPEATABLE READ` is safe because every decision row is explicitly locked. Never use PHP mutexes, transients, cache locks, or a SELECT-then-INSERT as correctness controls. SQL timestamps use `UTC_TIMESTAMP(6)` so application-server clocks cannot decide expiry.

## Constraints that make capacity one enforceable

`mc_doctor_slots` is the durable capacity row. `mc_slot_holds` has `UNIQUE(slot_id)` and `UNIQUE(context_hash)`. Therefore an active hold can exist for one slot and one context only. Holds are deleted when inactive; historical holds are intentionally not retained. `mc_hold_contexts.context_hash` is primary key, serializing all actions for the same browser/form context. The protocol locks the target `DoctorSlot` before deciding its availability. `booking_in_progress`, `booked`, `unavailable`, and `needs_review_locked` are persisted slot states; `held` is an *effective* state derived from a non-expired `SlotHold`, never an independently mutable status.

Partial unique indexes are unavailable on the baseline. The final choice is unique active-hold rows plus slot-row `FOR UPDATE` locking; it is portable, easy to audit, and also protects booking transitions. No generated-column workaround is needed.

## Acquire or reuse a hold

The caller supplies the selected stable `slot_id`, requested doctor UUID, and its context cookie. Server derives `context_hash`; it generates a cryptographically random token only on a successful new/replaced lease.

1. Begin. `INSERT ... HoldContext(context_hash, created_at, updated_at) VALUES (...) ON DUPLICATE KEY UPDATE updated_at=updated_at`; then `SELECT ... FROM HoldContext WHERE context_hash=? FOR UPDATE`. This serializes duplicate browser requests.
2. Read that context's hold `FOR UPDATE`. If expired (`expires_at <= UTC_TIMESTAMP(6)`), delete it and clear `current_slot_id` on the locked context. This is logical expiry even if cron is late.
3. Lock the requested `DoctorSlot` `FOR UPDATE`; if replacing, lock both old and requested slot rows in ascending binary `slot_id` order. Validate exact doctor, `available` state, `enabled=1`, `starts_at_utc > now`, in-horizon configured grid, active doctor/service/assignment, and current scheduling version. Reject every other state. For the same requested slot, a valid owned hold returns its existing token expiry (the raw token is supplied by the cookie/form and its hash must match); it is not extended or rotated.
4. Read `SlotHold WHERE slot_id=? FOR UPDATE`. If present and expired, delete it but do not lock/update its other context (it will clear its harmless stale pointer on its next action, or orphan cleanup); this preserves the context-then-slot lock order. If present and owned by another context, rollback `slot_unavailable`.
5. For a replacement, do **not** remove the old hold yet. First insert the new `SlotHold(slot_id, context_hash, hold_token_hash, expires_at=UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE)` and set the locked context's `current_slot_id` to the new slot. The unique slot index is the final race backstop. Then delete the old hold with `WHERE slot_id=? AND context_hash=? AND hold_token_hash=?`; set old effective state back to available by absence of hold. Commit.

If the new acquisition fails, rollback preserves the prior valid hold. A replacement is one transaction. Lock order is always context first, then every involved slot ordered by `slot_id`; all paths that need two slot rows use that order. This prevents the A→B/B→A deadlock. A database deadlock/duplicate-key error is rolled back and retried once from step 1; further conflict returns safe `slot_unavailable`/`retry`.

The response contains only a new opaque hold token (or the caller's token confirmed valid), UTC expiry, and display expiry; never `context_hash`, owner identity, or other hold details. Cookie SameSite/secure binding and token hash comparison mean a different context cannot reuse it. A stale release includes slot ID and token; `DELETE ... WHERE slot_id=? AND context_hash=? AND hold_token_hash=?` protects a newer lease.

## Release, expiry, and invalidation

Explicit cancel/change releases in a transaction after locking `HoldContext`, then `DoctorSlot`, and deletes only the exact matching token row. Refresh reuses without extension. Service/doctor/date changes invoke this exact release before changing UI state. Form abandonment requires no action: expiry is authoritative.

Administrative invalidation locks affected slot rows in ascending ID, deletes their holds, then changes durable configuration/status in the same transaction. It deliberately does **not** lock or update hold-context rows: public paths lock context then slot, and reversing that order would deadlock. A context whose pointer references a deleted hold is harmless and clears it on its next context-serialized action; orphan contexts are later deleted only when no hold references them. Doctor/service deactivation, assignment removal, global grid change, and slot disablement all use this operation. Plugin deactivation stops routes; it does not delete data or relax a lock. Reactivation applies normal expiry/recovery before publishing availability.

Cleanup deletes holds in bounded batches where `expires_at <= UTC_TIMESTAMP(6)`, locking the hold/slot but not context (same lock-order rule); it subsequently removes orphan context rows only when `NOT EXISTS` a hold for that context. It is an optimization; acquisition always ignores/deletes an expired hold. Cleanup must never touch an unexpired hold.

## Booking commit lease and Didar

The ten-minute visitor hold is not assumed to cover external calls. Before the first Didar request, start a short transaction, lock context then slot, validate exact unexpired hold token and all booking prerequisites, then delete the hold and change the slot `available` to `booking_in_progress`, setting `commit_token_hash`, `commit_started_at`, and `commit_expires_at = UTC_TIMESTAMP(6) + INTERVAL 120 SECOND`. Commit. One context can have no active hold while its booking is in progress. The 120 seconds covers the documented three 15-second external calls plus controlled overhead; it is a safety lease, not an automatic release deadline.

No public acquisition accepts `booking_in_progress`. The worker owns the commit only by its random commit token. On confirmed non-empty Didar Deal ID, it starts a transaction, locks slot, and updates only `WHERE slot_id=? AND state='booking_in_progress' AND commit_token_hash=?` to `booked`, clearing commit fields; then commit. If that update/transaction fails after confirmed Deal, the pre-existing `booking_in_progress` state remains unavailable. The worker retries this local transition safely while it has the commit token. If it cannot establish local success, it returns visitor `booked` and recovery converts the expired commit lease to `needs_review_locked`; it is never reopened automatically.

On a definitely failed/ambiguous Didar sequence (including timeout), the worker locks the slot and only with its matching commit token changes it to `available`, clears commit data, and commits. There is no automatic Didar replay. If the PHP process dies or the lease expires before an outcome is known, recovery changes `booking_in_progress` to `needs_review_locked`, never available, because a Deal may have been created. A late worker may move its matching in-progress row to `booked`; it may not unlock a needs-review row. Administrators may only finalize `needs_review_locked -> booked/unavailable` after out-of-band CRM investigation.

## SQL-shaped pseudocode

```sql
-- Target-slot serialization, after context serialization and expiry cleanup
SELECT * FROM wp_mc_doctor_slots WHERE slot_id IN (:old,:new) ORDER BY slot_id FOR UPDATE;
SELECT * FROM wp_mc_slot_holds WHERE slot_id=:new FOR UPDATE;
INSERT INTO wp_mc_slot_holds(slot_id,context_hash,hold_token_hash,issued_at,expires_at)
VALUES (:new,:ctx,:token,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE));
-- unique(slot_id), unique(context_hash) are mandatory
UPDATE wp_mc_hold_contexts SET current_slot_id=:new, updated_at=UTC_TIMESTAMP(6) WHERE context_hash=:ctx;
DELETE FROM wp_mc_slot_holds WHERE slot_id=:old AND context_hash=:ctx AND hold_token_hash=:old_token;
```

```sql
-- Start booking, after exact token and expiry validation under locks
DELETE FROM wp_mc_slot_holds WHERE slot_id=:slot AND context_hash=:ctx AND hold_token_hash=:token;
UPDATE wp_mc_doctor_slots
SET state='booking_in_progress', commit_token_hash=:commit,
    commit_started_at=UTC_TIMESTAMP(6), commit_expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 120 SECOND)
WHERE slot_id=:slot AND state='available';
-- require affected rows = 1, then COMMIT before HTTP

-- Finalize confirmed Deal
UPDATE wp_mc_doctor_slots SET state='booked', commit_token_hash=NULL, commit_started_at=NULL, commit_expires_at=NULL
WHERE slot_id=:slot AND state='booking_in_progress' AND commit_token_hash=:commit;
```

## Recovery and retention

Every operation is all-or-nothing. A connection loss rolls back an uncommitted transaction; a committed in-progress lease stays unavailable. A bounded recovery job locks expired `booking_in_progress` rows and transitions them to `needs_review_locked`, recording no CRM/customer value. It cannot race finalization because both lock the slot; if finalization wins, recovery sees `booked`; if recovery wins, finalization is an idempotent no-op and an internal alert is raised. Past slots and all terminal state rows are deleted only after `ends_at_utc`; future `booked`, `unavailable`, `needs_review_locked`, and valid holds are never deleted by cleanup.
