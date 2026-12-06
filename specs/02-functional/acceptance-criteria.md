# Acceptance Criteria

**Last updated:** 2026-12-06

| ID | Scenario | Expected outcome |
| --- | --- | --- |
| AC-001 | Guest selects active service, assigned doctor, enabled slot, valid first/last name/mobile/details, terms, CAPTCHA. | WordPress holds slot, resolves/creates Person, then creates Deal; non-empty Deal ID marks slot unavailable and shows “appointment booked.” |
| AC-002 | Visitor chooses a service. | Only active assigned doctors appear. |
| AC-003 | Two visitors select the same slot. | Only one valid ten-minute hold exists; the other cannot submit it. |
| AC-004 | Hold expires, selection changes, or an admin disables the slot. | Submission requires a new available slot. |
| AC-005 | Still-running worker receives a definite Person lookup/create or Deal creation failure, or a handled ambiguous Didar response (e.g., timeout or malformed reply). | Matching commit lease/slot is released without automatic replay (accepted duplicate/orphan risk), no success is shown, and safe retry is offered; later loss is reported clearly. |
| AC-006 | Administrator changes global grid settings. | Warning is shown; booked slots remain; days with a booked slot lose remaining availability and other future days are cleared. |
| AC-007 | Administrator deletes/deactivates doctor/service with future booked slots. | Warning is shown and action is allowed. |
| AC-008 | Supported locale renders. | Correct calendar/direction/time display uses WordPress site timezone. |
| AC-009 | Didar confirms Deal creation to the worker but WordPress cannot persist booked state, OR the worker terminates/commit lease expires while the external outcome is unknown. | Confirmed-Deal persistence failure still shows visitor booked; crashed/expired commit never claims success. In both cases recovery moves `booking_in_progress` to `needs_review_locked` (never automatically available), stores no customer/CRM payload, and allows only admin finalization to `booked` or `unavailable`. |
| AC-010 | Administrator edits calendar but does not save. | Navigation warns; visitors continue to see last saved availability. |
| AC-011 | Two administrators save conflicting edits to the same doctor/calendar data. | Later stale save is rejected and requires reload. |
| AC-012 | Integration is disabled/incomplete or a required fixed field map is missing. | Public shortcode shows localized unavailable message and creates no hold. |

Endpoint/request shapes and fixed Deal-field metadata/mapping are documented (Release 1 has no service-specific extras); no Didar Sandbox or separate CRM test account exists. Restricted production credentials, owner/pipeline/stage runtime IDs, actual production field writability/value formats, production runtime error/timeout behavior, and idempotency assertions remain unverified. Automated acceptance uses `MockDidarAdapter` and controlled HTTP fakes/mocks; synthetic production CRM tests are prohibited.
