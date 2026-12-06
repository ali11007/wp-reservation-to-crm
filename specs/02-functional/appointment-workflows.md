# Appointment Workflows

**Last updated:** 2026-12-06

## WF-001: Successful booking

1. Visitor chooses an active service.
2. WordPress shows active doctors assigned to it; visitor selects one.
3. WordPress renders every local grid slot for today plus the next 29 calendar dates; only available slots are selectable.
4. Visitor selects a slot; WordPress creates a ten-minute hold.
5. Visitor supplies valid first/last name, normalized mobile, age, gender, applicable text fields, terms, CAPTCHA, and reviews the booking.
6. WordPress verifies the exact unexpired hold/availability and atomically converts it to a database-backed `booking_in_progress` commit lease before looking up the Person by mobile; it reuses exactly one Person or creates one on no result.
7. WordPress creates the Deal with configured shared owner/pipeline/stage and developer-mapped custom fields. `SourceId` is omitted. Title uses the Persian service name and Jalali Persian numerals; date/time are separate Deal `TextBox` fields; description is omitted.
8. A non-empty Deal `Response.Id` marks the slot booked and shows “appointment booked.” If local update fails/interruption prevents confirmation, the already-unavailable commit lease recovers to needs-review locked and the visitor still sees success.

## WF-002: Hold/availability loss

If the hold expires, is invalidated by service/doctor/assignment/grid change, or another visitor/admin makes the slot unavailable, submission is rejected safely and the visitor must choose another slot. Once submit has atomically transitioned the slot to `booking_in_progress`, a later visitor cannot reclaim it; if execution is interrupted or the 120-second commit lease expires before resolution, recovery moves it to `needs_review_locked` rather than making it available.

## WF-003: Didar failure, handled ambiguity, or interrupted commit

- **Handled failure or ambiguous Didar response (worker still running):** If Person lookup/create or Deal creation fails or returns an ambiguous/timed-out outcome to the active worker, WordPress releases the matching `booking_in_progress` commit lease back to `available` without automatic replay (accepting the documented duplicate/orphan risk) and presents safe retry. A retry rechecks local availability; if another visitor booked it, show a slot-unavailable message. Unverified success is never shown.
- **Interrupted worker or expired commit lease (unresolved outcome):** If the PHP process terminates or the 120-second commit lease expires while the external outcome is unknown (or if confirmed-Deal local persistence fails), recovery transitions `booking_in_progress` to `needs_review_locked`, never automatically makes the slot available, persists no customer or CRM payload for recovery, and allows an administrator only to finalize it as `booked` or `unavailable`.

```mermaid
flowchart TD
 A[Select service] --> B[Select assigned doctor]
 B --> C[Read local doctor slots]
 C --> D[Select slot / create 10-minute hold]
 D --> E[Customer data, terms, CAPTCHA]
 E --> F{Hold and slot still valid?}
 F -- No --> C
 F -- Yes --> K[Acquire 120s booking_in_progress lease]
 K --> G[Resolve/create Didar Person]
 G --> J[Create Didar Deal]
 J -- Confirmed ID --> H[Mark booked / appointment booked]
 G -- Worker handled failure/ambiguity --> I[Release commit lease / safe retry]
 J -- Worker handled failure/ambiguity --> I
 G -- Worker crash or lease expiry --> L[Recover to needs_review_locked]
 J -- Worker crash or lease expiry --> L
 I --> F
```
