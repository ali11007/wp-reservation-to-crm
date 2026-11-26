# Business Requirements

**Status:** Provisional; derived from Discovery Phase 1  
**Last updated:** 2026-11-25

## Confirmed requirements

| ID | Requirement | Status | Acceptance intent |
| --- | --- | --- | --- |
| BR-001 | The solution shall support one clinic location in Release 1. | Confirmed | A booking has no branch-selection step. |
| BR-002 | The solution shall support an initial catalog of approximately ten services defined by a developer in code. | Confirmed | No WordPress admin screen is needed to create or edit a service. |
| BR-003 | A service definition shall support duration, required patient data, scheduling availability, and eligibility rules. | Confirmed | A developer can adjust those values for a service without changing unrelated booking behavior. |
| BR-004 | The visitor shall not choose a clinician. | Confirmed | The public form presents no clinician selector. |
| BR-005 | Booking shall be accessible to guests without a WordPress account or OTP verification. | Confirmed | A visitor can reach the booking submission flow without authentication or OTP. |
| BR-006 | The form shall collect name, mobile number, numeric age, and gender. | Confirmed | The form captures those values before a booking request is sent. |
| BR-007 | Gender shall be selected from `Male` and `Female`. | Confirmed | Only the defined values are accepted. |
| BR-008 | The plugin shall enforce configured service eligibility before submission. | Confirmed | A visitor ineligible for a service cannot submit that service; facial-hair transplant is an example male-only service. |
| BR-009 | The CRM shall be the source of truth for appointment availability. | Confirmed business ownership | WordPress does not independently create availability schedules. |
| BR-010 | The requested slot shall be revalidated at booking submission. | Confirmed | If the slot has become unavailable, the visitor is told to select another slot. |
| BR-011 | The booking form shall show a success result only after the CRM accepts the request. | Confirmed | A failed/unreachable CRM request never produces a success result. |
| BR-012 | When the CRM is unavailable, the form shall reject the request and ask the visitor to try later. | Confirmed | No patient booking is queued locally for later retry. |
| BR-013 | The CRM shall be the staff workspace, reporting system, and sender of patient and internal notifications. | Confirmed business ownership | Release 1 has no corresponding WordPress operational UI or notification sender. |
| BR-014 | The form shall support Persian, Arabic, and English. Persian shall use Jalali; Arabic and English shall use Gregorian. | Confirmed | The calendar matches the active Polylang language. |
| BR-015 | The interface shall be mobile-first. | Confirmed | Later UX acceptance criteria will include a mobile view. |
| BR-016 | The form shall require acceptance of booking terms. | Confirmed | Submission is prevented until terms are accepted. |
| BR-017 | The form shall use a plugin-generated localized arithmetic CAPTCHA. | Confirmed | An invalid CAPTCHA prevents submission. |
| BR-018 | Technical booking/CRM incidents shall be retained in rotating logs for 30 days. | Confirmed | Later technical design defines a secure writable destination and cleanup behavior. |
| BR-019 | The general booking form shall use a single guided flow in which the visitor selects a service before viewing dates and times for that service. | Confirmed | Availability is requested only after a service has been selected. |
| BR-020 | Availability shall be displayed as selectable times in a calendar-style weekly view. | Confirmed | The visitor sees one week of CRM-provided available times. |
| BR-021 | Patient details, terms acceptance, and CAPTCHA shall be completed after a slot is selected. | Confirmed | The submission controls occur after slot selection in the guided flow. |
| BR-022 | The visitor may move backward in the guided flow. Changing service clears the selected slot and refreshes availability. | Confirmed | A slot for one service is never carried into another service. |
| BR-023 | Selected-service eligibility shall restrict available gender choices and validate age before submission. | Confirmed | Ineligible values cannot be submitted. |
| BR-024 | CRM availability errors shall show an error and retry action, without a cached or guessed alternative. | Confirmed | The calendar is not populated from non-CRM availability when CRM lookup fails. |
| BR-025 | Visitors shall be able to navigate forward between weekly calendar views; the CRM determines the bookable horizon. | Confirmed | No locally configured forward-date limit is required. |
| BR-026 | The calendar shall initially show the current clinic-local week and no earlier dates; backward navigation is limited to weeks previously visited in the current session. | Confirmed | The initial previous-week control is unavailable. |
| BR-027 | Calendar weeks shall start Saturday in Persian and Monday in Arabic and English. | Confirmed | The start day matches the active Polylang language. |
| BR-028 | Unavailable calendar dates and time slots shall be visible but disabled. | Confirmed | Visitors cannot select unavailable options. |
| BR-029 | Appointment times shall use 24-hour format in every language. | Confirmed | A 2:30 PM slot is displayed as `14:30`. |
| BR-030 | Release 1 shall not use appointment types separate from services; a consultation, if offered, is a service. | Confirmed | No appointment-type selector exists. |
| BR-031 | Mobile numbers shall use a single E.164-style international format field. | Confirmed | A leading `+` and country code are required. |
| BR-032 | Terms acceptance shall not be sent to the CRM. | Confirmed | The CRM booking payload excludes a terms acceptance/version field. |
| BR-033 | The visitor shall see a selected service/time summary immediately before submission. | Confirmed | The review step includes service and slot details. |
| BR-034 | The browser need not immediately clear submitted patient data after CRM acceptance. | Confirmed | Values may remain visible during the active success-result view. |
| BR-035 | WordPress shall provide a restricted settings page for CRM integration configuration. | Confirmed | Authorized administrators can configure CRM connection settings without an appointment-management UI. |

## Open business decisions

| ID | Decision to resolve | Why it matters |
| --- | --- | --- |
| OQ-002 | Whether Release 1 includes appointment types beyond the selected service. | Determines the booking model and CRM mapping. |
| OQ-003 | Exact Release 1 service catalog, duration, extra patient fields, availability category, and eligibility rules. | Required before the form and validation rules can be finalized. |
| OQ-004 | Final terms text. | Placeholder text must be replaced before launch. |
| OQ-005 | Exact CRM acceptance, confirmation, approval, rejection, and modification lifecycle. | Determines visitor messaging and lifecycle modeling. |
| OQ-007 | Exact successful-submission content, including CRM reference numbers if available. | Determines final confirmation UX. |

## Deferred CRM discovery

| ID | Unknown | Constraint until resolved |
| --- | --- | --- |
| CRM-D-001 | CRM product and version. | No product-specific design may be assumed. |
| CRM-D-002 | API, authentication, endpoints, rate limits, webhooks, and sandbox. | No final API mapping or synchronization design may be approved. |
| CRM-D-003 | Availability query and reservation/appointment creation semantics. | Prevents final concurrent-booking, error, and status designs. |
| CRM-D-004 | CRM notification triggers and templates. | Confirms the CRM-only notification boundary. |

## Assumptions register

No unstated feature assumptions are approved. Any temporary design choice must be labeled as provisional and traceable to an open question above.
