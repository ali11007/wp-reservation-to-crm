# Appointment Workflows

**Last updated:** 2026-12-03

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

If the hold expires, is invalidated by service/doctor/assignment/grid change, or another visitor/admin makes the slot unavailable, submission is rejected safely and the visitor must choose another slot. Once submit has atomically begun booking, a later visitor cannot reclaim it.

## WF-003: Didar failure or ambiguity

If Person lookup/create or Deal creation fails/cannot be verified, WordPress releases the held slot and presents retry. A retry rechecks local availability; if another visitor booked it, show a slot-unavailable message. No automatic replay or unverified success is shown.

```mermaid
flowchart TD
 A[Select service] --> B[Select assigned doctor]
 B --> C[Read local doctor slots]
 C --> D[Select slot / create 10-minute hold]
 D --> E[Customer data, terms, CAPTCHA]
 E --> F{Hold and slot still valid?}
 F -- No --> C
 F -- Yes --> G[Resolve/create Didar Person]
 G --> J[Create Didar Deal]
 J -- Confirmed ID --> H[Mark local slot unavailable / appointment booked]
 G -- Failure or unknown --> I[Release slot / retry]
 J -- Failure or unknown --> I
 I --> F
```
