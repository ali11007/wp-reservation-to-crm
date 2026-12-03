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

## Acquire, reuse, or replace a hold

The caller supplies the selected stable `slot_id`, requested doctor UUID, its context cookie, and, when it claims a current hold, its raw hold token. Server derives `context_hash`; it generates a cryptographically random token only on a successful new or replacement lease. A replacement never temporarily creates a second hold for a context: `UNIQUE(context_hash)` makes that invalid.

Every public hold operation uses this order: (1) lock its `HoldContext`; (2) lock every involved `DoctorSlot` in ascending binary `slot_id`; (3) lock the corresponding `SlotHold` rows, also in that slot order. The locked context's `current_slot_id` identifies a possible old slot before hold rows are read. A stale pointer is not proof of ownership.

1. Begin. `INSERT ... HoldContext(context_hash, created_at, updated_at) VALUES (...) ON DUPLICATE KEY UPDATE updated_at=updated_at`; then `SELECT ... FROM HoldContext WHERE context_hash=? FOR UPDATE`. This serializes duplicate browser requests. Read `current_slot_id` from that locked context.
2. Lock the requested `DoctorSlot` and, when `current_slot_id` is non-NULL and differs, that possible old `DoctorSlot`, in ascending binary `slot_id` order. Lock the hold rows for those slot IDs in the same order. Validate all required booking/scheduling prerequisites for the requested slot: exact doctor, `available` state, `enabled=1`, `starts_at_utc > now`, in-horizon configured grid, active doctor/service/assignment, and current scheduling version. Reject every other state.
3. Classify the context's hold only after those locks. A row is valid only when its `slot_id` equals the locked context pointer, its `context_hash` equals this context, `expires_at > UTC_TIMESTAMP(6)`, and the supplied raw token hashes to `hold_token_hash`. An unexpired context-owned row with a missing or mismatched claimed token is `hold_invalid`, not a new-acquisition path. A hold row found for the requested slot that is expired is deleted under its slot lock without locking/updating its other context; its stale pointer is harmless and will clear on that context's next action or orphan cleanup. A non-expired requested-slot hold owned by another context causes rollback with `slot_unavailable`.
4. **Same-slot reuse.** If the context owns a valid hold on the requested slot, return that existing token and expiry. Do not extend or rotate it. Commit without changing the hold.
5. **Valid cross-slot replacement.** If the context owns a valid hold on a different slot, retain the old row and validate its ownership and expiry under lock. Generate a new token, then atomically move that one row: update its `slot_id` to the requested slot, replace `hold_token_hash`, and set `issued_at` to database UTC now and `expires_at` to database UTC now plus exactly 10 minutes. Require exactly one affected row, then update the locked context's `current_slot_id` to the requested slot and require exactly one affected row. Commit. There is no delete-then-insert, insert-then-delete, or temporary second hold row.
6. **No valid hold.** If the context has an expired old hold, delete it and clear the locked context pointer before taking the normal new-hold insertion path. If a pointer is stale and no context-owned hold row exists, clear it. Insert exactly one new row for the requested slot, require one affected row, update the context pointer, require one affected row, and commit.

Any unavailable requested slot, failed validation, affected-row mismatch, duplicate-key error, or other replacement failure rolls back the entire transaction. It never releases a previous valid hold as fallback; rollback restores its original slot, token hash, and expiry. A database deadlock is rolled back and retried once from step 1; a further deadlock returns safe `retry`, and a duplicate-key conflict returns `slot_unavailable`.

The slot locks serialize every contender for a requested slot before it can inspect or change that slot's hold. The subsequent hold-row lock and `PRIMARY KEY(slot_id)` independently prevent two hold rows for the slot; `UNIQUE(context_hash)` permits the move because it updates the existing unique-index entry rather than adding another. On MySQL 5.7+/MariaDB 10.3+, the single-row `UPDATE` may briefly require index-record locks for both old and new primary-key values, but all public operations already hold both slot rows first in ascending binary order and lock hold rows only afterward in the same order. Thus an A→B/B→A replacement does not introduce a reverse application lock order or a uniqueness race. InnoDB may still choose a deadlock victim for unavoidable interactions (for example with cleanup); the required rollback-and-bounded-retry rule is the safe resolution, never an unlock of the old hold.

The response contains only a new opaque hold token (or the caller's token confirmed valid), UTC expiry, and display expiry; never `context_hash`, owner identity, or other hold details. Cookie SameSite/secure binding and token hash comparison mean a different context cannot reuse it. A stale release includes slot ID and token; `DELETE ... WHERE slot_id=? AND context_hash=? AND hold_token_hash=?` protects a newer lease.

## Release, expiry, and invalidation

Explicit cancel/change releases in a transaction after locking `HoldContext`, then `DoctorSlot`, and deletes only the exact matching token row. Refresh reuses without extension. Service/doctor/date changes invoke this exact release before changing UI state. Form abandonment requires no action: expiry is authoritative.

Administrative invalidation locks affected slot rows in ascending ID, deletes their holds, then changes durable configuration/status in the same transaction. It deliberately does **not** lock or update hold-context rows: public paths lock context then slot, and reversing that order would deadlock. A context whose pointer references a deleted hold is harmless and clears it on its next context-serialized action; orphan contexts are later deleted only when no hold references them. Doctor/service deactivation, assignment removal, global grid change, and slot disablement all use this operation. Plugin deactivation stops routes; it does not delete data or relax a lock. Reactivation applies normal expiry/recovery before publishing availability.

Cleanup deletes holds in bounded batches where `expires_at <= UTC_TIMESTAMP(6)`, locking the affected slot rows in ascending ID before their hold rows, but never locking contexts (same lock-order rule); it subsequently removes orphan context rows only when `NOT EXISTS` a hold for that context. It is an optimization; acquisition always ignores/deletes an expired hold. Cleanup must never touch an unexpired hold.

## Booking commit lease and Didar

The ten-minute visitor hold is not assumed to cover external calls. Before the first Didar request, start a short transaction, lock context then slot, validate exact unexpired hold token and all booking prerequisites, then delete the hold and change the slot `available` to `booking_in_progress`, setting `commit_token_hash`, `commit_started_at`, and `commit_expires_at = UTC_TIMESTAMP(6) + INTERVAL 120 SECOND`. Commit. One context can have no active hold while its booking is in progress. The 120 seconds covers the documented three 15-second external calls plus controlled overhead; it is a safety lease, not an automatic release deadline.

No public acquisition accepts `booking_in_progress`. The worker owns the commit only by its random commit token. On confirmed non-empty Didar Deal ID, it starts a transaction, locks slot, and updates only `WHERE slot_id=? AND state='booking_in_progress' AND commit_token_hash=?` to `booked`, clearing commit fields; then commit. If that update/transaction fails after confirmed Deal, the pre-existing `booking_in_progress` state remains unavailable. The worker retries this local transition safely while it has the commit token. If it cannot establish local success, it returns visitor `booked` and recovery converts the expired commit lease to `needs_review_locked`; it is never reopened automatically.

On a definitely failed/ambiguous Didar sequence (including timeout), the worker locks the slot and only with its matching commit token changes it to `available`, clears commit data, and commits. There is no automatic Didar replay. If the PHP process dies or the lease expires before an outcome is known, recovery changes `booking_in_progress` to `needs_review_locked`, never available, because a Deal may have been created. A late worker may move its matching in-progress row to `booked`; it may not unlock a needs-review row. Administrators may only finalize `needs_review_locked -> booked/unavailable` after out-of-band CRM investigation.

## SQL-shaped pseudocode

```sql
-- Acquire/reuse/replace.  Every error below issues ROLLBACK.
START TRANSACTION;
INSERT INTO wp_mc_hold_contexts(context_hash,created_at,updated_at)
VALUES (:ctx,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
ON DUPLICATE KEY UPDATE updated_at=updated_at;
SELECT current_slot_id INTO :old FROM wp_mc_hold_contexts
WHERE context_hash=:ctx FOR UPDATE;                         -- context first
SELECT UTC_TIMESTAMP(6) INTO :now;

-- :lock_ids is :new plus non-NULL :old, de-duplicated and sorted as binary slot_id.
SELECT * FROM wp_mc_doctor_slots WHERE slot_id IN (:lock_ids)
ORDER BY slot_id FOR UPDATE;                                -- all slots second
-- Require every requested lock row; validate :new prerequisites while locked.
SELECT * FROM wp_mc_slot_holds WHERE slot_id IN (:lock_ids)
ORDER BY slot_id FOR UPDATE;                                -- hold rows last

-- If a requested-slot row belongs to another context and is unexpired: ROLLBACK slot_unavailable.
-- If it is expired, delete it while :new remains locked and require ROW_COUNT() = 1;
-- do not update its other context.  Validate any :old row is exactly
-- (:old,:ctx,HASH(:presented_old_token)) and expires_at > :now; an unexpired
-- token mismatch is hold_invalid and rolls back, never a new acquisition.

-- IF same valid hold and :old = :new: return existing token/expiry; COMMIT; RETURN; no UPDATE.

-- ELSE IF valid replacement and :old <> :new.  :replacement_token_hash is freshly generated.
UPDATE wp_mc_slot_holds
SET slot_id=:new,
    hold_token_hash=:replacement_token_hash,
    issued_at=:now,
    expires_at=DATE_ADD(:now,INTERVAL 10 MINUTE)
WHERE slot_id=:old AND context_hash=:ctx
  AND hold_token_hash=HASH(:presented_old_token)
  AND expires_at > :now;
-- Require ROW_COUNT() = 1; otherwise ROLLBACK hold_expired/hold_invalid.
UPDATE wp_mc_hold_contexts
SET current_slot_id=:new, updated_at=:now
WHERE context_hash=:ctx AND current_slot_id=:old;
-- Require ROW_COUNT() = 1; otherwise ROLLBACK.
COMMIT;
-- RETURN. The following branch is mutually exclusive and runs instead of this one.

-- ELSE (no context-owned unexpired old hold): if an expired matching old row exists, delete it
-- and require ROW_COUNT() = 1, then clear the locked context pointer and require
-- ROW_COUNT() = 1. A stale pointer with no context-owned row is cleared the same way.
-- Then use this normal insertion path (same transaction):
DELETE FROM wp_mc_slot_holds
WHERE slot_id=:old AND context_hash=:ctx AND expires_at <= :now;
-- Execute only for the identified expired-old-row branch; require ROW_COUNT() = 1.
UPDATE wp_mc_hold_contexts
SET current_slot_id=NULL, updated_at=:now
WHERE context_hash=:ctx AND current_slot_id=:old;
-- Require ROW_COUNT() = 1 before the insertion branch.
INSERT INTO wp_mc_slot_holds(slot_id,context_hash,hold_token_hash,issued_at,expires_at)
VALUES (:new,:ctx,:new_token_hash,:now,DATE_ADD(:now,INTERVAL 10 MINUTE));
-- Require ROW_COUNT() = 1; duplicate-key/error => ROLLBACK.
UPDATE wp_mc_hold_contexts
SET current_slot_id=:new, updated_at=:now
WHERE context_hash=:ctx;
-- Require ROW_COUNT() = 1; otherwise ROLLBACK.
COMMIT;
-- RETURN.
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
