# Functional Requirements

**Status:** Draft for Phase 3 review  
**Last updated:** 2026-11-25

## Booking flow

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| FR-001 | The plugin shall render a public guided booking form through its shortcode. | An unauthenticated visitor can open the form and progress without a WordPress account. |
| FR-002 | The form shall require selection of one code-defined service before availability is requested. | No availability request is made before a valid service is selected. |
| FR-003 | The form shall request and display availability for the selected service as a weekly calendar with selectable times. | CRM-provided available slots are selectable in the weekly view. |
| FR-004 | The calendar shall initially show the current clinic-local week and no past dates. | A visitor cannot select a date before the current clinic-local date. |
| FR-005 | The calendar shall permit navigation to later weeks and only permit return to weeks already visited in the current session. | A visitor can move forward; the initial previous-week control is unavailable. |
| FR-006 | The CRM shall determine the booking horizon. | The plugin applies no independent future-date limit. |
| FR-007 | Persian week views shall begin Saturday; Arabic and English week views shall begin Monday. | The rendered first day reflects the shortcode language. |
| FR-008 | Dates/times without availability shall remain visible but disabled. | A disabled option cannot be selected or submitted. |
| FR-009 | Appointment times shall use 24-hour format in every language. | An afternoon slot renders as, for example, `14:30`. |
| FR-010 | The form shall allow the visitor to return to an earlier step before submitting. | The visitor can use Back without losing valid earlier choices unless a dependency changes. |
| FR-011 | Changing the selected service shall clear the prior slot and fetch availability for the new service. | A slot selected for Service A cannot remain selected after Service B is chosen. |
| FR-012 | After selecting a slot, the visitor shall provide patient data, accept terms, complete CAPTCHA, review a booking summary, and submit. | The review shows the selected service and time before submission. |

## Patient and eligibility requirements

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| FR-013 | Every service shall require name, mobile number, numeric age, and gender. | Submission fails locally if any base field is missing or invalid. |
| FR-014 | The mobile field shall accept a single E.164-style international number. | A number without leading `+` and country code is rejected before CRM submission. |
| FR-015 | Gender choices shall be constrained by the selected service's eligibility rules. | A male-only service shows `Male` as the only gender option, unselected. |
| FR-016 | Age shall be validated against the selected service's configured eligibility range. | An out-of-range age cannot be submitted. |
| FR-017 | A service may declare extra patient fields in addition to the four base fields. | A service definition can require those fields without affecting other services. |
| FR-018 | Release 1 shall not model appointment types separate from services. | The submitted booking has one selected service and no type selector. |

## Terms and abuse protection

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| FR-019 | The form shall provide a link/button that opens plugin-provided booking terms. | A visitor can open the terms without leaving the guided flow. |
| FR-020 | The visitor shall explicitly accept the terms before submission. | Submission is blocked until the acceptance control is selected. |
| FR-021 | Terms acceptance shall not be sent to the CRM. | The outbound booking payload excludes terms acceptance/version fields. |
| FR-022 | The form shall require successful completion of a plugin-generated localized arithmetic CAPTCHA. | Incorrect or missing CAPTCHA prevents CRM submission. |

## CRM-dependent booking behavior

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| FR-023 | The plugin shall show availability only when the CRM returns it. | If availability lookup fails, an error and retry action are shown; no cached or guessed slots are displayed. |
| FR-024 | The plugin shall revalidate the requested slot during final booking submission. | A CRM response that the slot is unavailable returns the visitor to slot selection with an explanatory message. |
| FR-025 | The plugin shall show success only after CRM acceptance of the booking request. | No network/CRM error produces a success result. |
| FR-026 | On CRM unavailability or non-acceptance, the plugin shall show a retry-later/retry result and create no local booking queue. | Repeated server-side processing cannot later create an appointment from the failed request. |
| FR-027 | The exact final appointment status, CRM request/response mapping, and success-result content shall be specified only after CRM discovery. | These items remain traceable open dependencies rather than implementation assumptions. |
| FR-027a | After a CRM-accepted submission, the browser need not immediately clear entered patient data while the visitor views the successful result. | The success state may retain the submitted form values for the active page view. |

## Localization requirements

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| FR-028 | The plugin shall derive the active language from Polylang. | The plugin renders Persian, Arabic, or English according to the current Polylang page language without requiring a shortcode language attribute. |
| FR-029 | Persian shall use Jalali calendar presentation; Arabic and English shall use Gregorian presentation. | The same clinic-local date is represented in the applicable calendar system. |
| FR-030 | The localized form shall be mobile-first. | Later UX validation verifies the primary booking flow on a mobile viewport. |
