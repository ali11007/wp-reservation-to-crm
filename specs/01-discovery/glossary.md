# Glossary

**Last updated:** 2026-12-02

| Term | Meaning |
| --- | --- |
| Doctor slot | A locally stored, doctor-owned date/time opportunity with capacity one. |
| Available slot | An enabled, unbooked, unheld doctor slot within the rolling 30-day horizon. |
| Hold | A server-side ten-minute reservation created when a visitor selects a slot. It is not a booking record. |
| Booked slot | A local slot made unavailable only after Didar confirms Deal creation. Customer/booking details remain only in Didar. |
| Needs-review lock | Non-bookable local slot state after Didar confirms a Deal but booked-state persistence fails; an administrator may only finalize it as booked/unavailable. |
| Service-doctor assignment | A local many-to-many relationship configured from a service editor. |
| Scheduling grid | The per-doctor calendar divided by the global slot length between global start/end times. |
| Deal | The Didar CRM record created with customer and booking data. Clinic-specific IDs, custom-field map, and runtime evidence remain pending. |
| Didar Person resolution | Exact E.164 mobile lookup; zero result creates a Person, one result is reused, multiple results are not selected automatically. |
| Ambiguous Didar outcome | A timeout/connection loss where Deal creation cannot be verified; WordPress releases the slot for retry under the accepted duplicate-risk policy. |
