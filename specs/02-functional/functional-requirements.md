# Functional Requirements

**Status:** Approved baseline
**Last updated:** 2026-12-06

| ID | Requirement | Acceptance criterion |
| --- | --- | --- |
| FR-001 | Render a public guided form through `[mahan_clinic_booking]`. | Guest access requires no account/OTP. |
| FR-002 | Require selection of an active service first. | Inactive services cannot be selected. |
| FR-003 | Show only active doctors assigned to the selected service. | An unassigned/inactive doctor cannot be selected. |
| FR-004 | Show every selected doctor’s grid slot across the next 30 clinic-local days. | Available slots are selectable; unconfigured/held/booked/unavailable and past-today slots are visible but disabled; dates beyond horizon are absent. |
| FR-005 | Create a ten-minute server-side hold immediately on slot selection. | A second visitor cannot select/submit it; one hold per browser/form context survives refresh. |
| FR-006 | Invalidate a hold on changed service, doctor, date/time, expiry, doctor/service deactivation, administrative disable, or global-grid change. | A stale slot cannot be submitted. |
| FR-007 | Validate availability and active-hold ownership immediately before Didar submission. | Lost/expired slot returns a select-another-slot error. |
| FR-008 | Collect first name, last name, normalized E.164 mobile, whole-number age, gender, and configured text extras. | Server validates all fields and inclusive eligibility limits. |
| FR-009 | Require terms acceptance and localized arithmetic CAPTCHA. | Neither value is sent to Didar. |
| FR-010 | Show a review containing service, doctor, date, and time before submission. | It reflects the held slot. |
| FR-011 | Resolve a Didar Person: lookup E.164 mobile, then for Iranian input only lookup local `09xxxxxxxxx` after an E.164 zero result; reuse exactly one result, create Person when absent, and stop safely on multiple/failure/unknown outcomes. | On duplicate-mobile race after create, one new lookup may reuse exactly one result; Person requires non-empty `Response.Id` before Deal creation. |
| FR-012 | Create a Deal with its required configured Person/owner/pipeline/stage data and mapped Deal custom fields. | `SourceId` is omitted; title is `رزرو نوبت — {first name} {last name} — {service} — {Jalali YYYY/MM/DD HH:mm}`; description is omitted. |
| FR-013 | On confirmed Deal `Response.Id`, mark the local slot unavailable and show “appointment booked.” | No local customer/booking record is created. |
| FR-014 | When a still-running worker receives a definite Person/Deal failure or handled ambiguous response (including timeout), release the matching commit lease/slot without automatic replay and offer safe retry; if the worker terminates or the commit lease expires while the outcome is unknown, recovery moves `booking_in_progress` to `needs_review_locked` rather than releasing it. | Under handled failure/ambiguity (accepted duplicate/orphan risk), if another booking succeeds before retry, the retry reports slot unavailable; interrupted/expired commits never reopen automatically. |
| FR-015 | Provide `manage_options` administration for doctors, services, assignments, global settings, doctor slot calendars, plain-text localized booking terms, and Didar runtime IDs. | Unauthorized management is denied. |
| FR-016 | Allow deactivation and deletion of doctors/services with an impact warning. | Deactivation preserves configuration/slots but removes new-booking visibility; deletion removes configuration and unbooked slots. |
| FR-017 | Warn prominently before changing global slot length/start/end. | Booked slots stay unchanged; reset rules apply to future availability. |
| FR-018 | Publish a local service extra only after its stable key has compatible developer-managed Deal-field mapping. | No collected extra lacks a Didar destination. |
| FR-019 | Validate all required Didar settings before allowing integration configuration to save/enable. | Base URL, API key, owner, pipeline, and stage are mandatory; `SourceId` is not configured. |
| FR-020 | Allow one mobile to hold/book multiple distinct future doctor slots. | No cross-booking limit/history is imposed. |
| FR-021 | Distinguish active holds in the administrator calendar without exposing hold-owner/customer data. | Public UI presents all nonselectable states simply as disabled. |
| FR-022 | Transition a slot to `needs_review_locked` without persisting customer or CRM payloads when Didar Deal creation is confirmed and persisting booked state fails, or when a `booking_in_progress` worker terminates/commit lease expires with an unresolved external outcome. | Visitor sees success only when Deal creation was confirmed to the worker; recovery never automatically makes the slot available and allows only admin finalization to `booked` or `unavailable`. |
| FR-023 | Keep calendar edits draft-only until Save succeeds. | Warn before discarding unsaved edits; public slot reads use last saved data. |
| FR-024 | Support Persian, Arabic, English; Jalali/Saturday-first Persian and Gregorian/Monday-first Arabic/English. | All times use 24-hour display and site timezone. |
