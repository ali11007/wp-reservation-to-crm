# Acceptance Criteria

**Last updated:** 2026-12-02

| ID | Scenario | Expected outcome |
| --- | --- | --- |
| AC-001 | Guest selects active service, assigned doctor, enabled slot, valid first/last name/mobile/details, terms, CAPTCHA. | WordPress holds slot, resolves/creates Person, then creates Deal; non-empty Deal ID marks slot unavailable and shows “appointment booked.” |
| AC-002 | Visitor chooses a service. | Only active assigned doctors appear. |
| AC-003 | Two visitors select the same slot. | Only one valid ten-minute hold exists; the other cannot submit it. |
| AC-004 | Hold expires, selection changes, or an admin disables the slot. | Submission requires a new available slot. |
| AC-005 | Person lookup/create or Deal creation fails/has unknown result. | Slot is released, no success shown, retry is offered; later loss is reported clearly. |
| AC-006 | Administrator changes global grid settings. | Warning is shown; booked slots remain; days with a booked slot lose remaining availability and other future days are cleared. |
| AC-007 | Administrator deletes/deactivates doctor/service with future booked slots. | Warning is shown and action is allowed. |
| AC-008 | Supported locale renders. | Correct calendar/direction/time display uses WordPress site timezone. |
| AC-009 | Didar confirms Deal creation but WordPress cannot persist booked state. | Visitor sees booked; slot remains needs-review locked and admin cannot reopen it. |
| AC-010 | Administrator edits calendar but does not save. | Navigation warns; visitors continue to see last saved availability. |
| AC-011 | Two administrators save conflicting edits to the same doctor/calendar data. | Later stale save is rejected and requires reload. |
| AC-012 | Integration is disabled/incomplete or a required fixed field map is missing. | Public shortcode shows localized unavailable message and creates no hold. |

Endpoint/request shapes are documented; clinic runtime IDs, custom-field map, production runtime error/timeout behavior, and idempotency assertions remain unverified. Mock-based acceptance is required; synthetic production CRM tests are prohibited.
