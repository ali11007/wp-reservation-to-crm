# Glossary

**Last updated:** 2026-12-06

| Term | Meaning |
| --- | --- |
| Doctor slot | A locally stored, doctor-owned date/time opportunity with capacity one. |
| Available slot | An enabled, unbooked, unheld doctor slot within the rolling 30-day horizon. |
| Hold | A server-side ten-minute reservation created when a visitor selects a slot. It is not a booking record. |
| Booked slot | A local slot made unavailable only after Didar confirms Deal creation. Customer/booking details remain only in Didar. |
| Needs-review lock | Non-bookable local slot state (`needs_review_locked`) after Didar confirms a Deal and booked-state persistence fails, or when a `booking_in_progress` worker terminates/commit lease expires with an unresolved external outcome; no customer or CRM payload is persisted for recovery, and an administrator may only finalize it as `booked` or `unavailable`. |
| Service-doctor assignment | A local many-to-many relationship configured from a service editor. |
| Scheduling grid | The per-doctor calendar divided by the global slot length between global start/end times. |
| Deal | The Didar CRM record created with customer and booking data. Fixed Deal-field metadata and approved mapping are documented (no Release 1 service extras); restricted owner/pipeline/stage runtime IDs and production runtime write/error/idempotency evidence remain pending/unverified. |
| Didar Person resolution | Exact E.164 mobile lookup; zero result creates a Person, one result is reused, multiple results are not selected automatically. |
| Ambiguous Didar outcome | A timeout or unverified response returned to a still-running worker, which releases the matching commit lease/slot for retry without automatic replay under the accepted duplicate/orphan-risk policy. By contrast, if the worker dies or the commit lease expires before resolution, recovery transitions the slot to `needs_review_locked`. |
