# Booking Rules

**Status:** Confirmed rules plus explicitly open catalog data  
**Phase:** 02 — Business Process Modeling  
**Last updated:** 2026-11-25

## Service and availability rules

| ID | Rule |
| --- | --- |
| BRL-001 | Services are defined by a developer in code; clinic staff do not create or edit them through WordPress. |
| BRL-002 | A service definition supports duration, scheduling availability, required patient fields, and eligibility rules. |
| BRL-003 | A visitor chooses a service before the plugin requests availability. |
| BRL-004 | Availability is supplied by the CRM and displayed in a weekly calendar-style interface. |
| BRL-005 | WordPress must not calculate, cache as authoritative, or guess availability when the CRM cannot supply it. |
| BRL-006 | A previously selected slot is cleared when the visitor changes service. |
| BRL-007 | The requested slot is revalidated at submission. A slot lost to another booking is not bookable. |
| BRL-007a | The calendar initially opens on the current clinic-local week and does not expose earlier weeks/dates. |
| BRL-007b | Visitors may navigate forward between weekly calendar views. They may return only to a week previously visited in the current session. The CRM determines the available booking horizon. |
| BRL-007c | Weekly calendar views start Saturday in Persian and Monday in Arabic and English. |
| BRL-007d | Dates and times without CRM availability remain visible but disabled. |
| BRL-007e | Appointment times are displayed in 24-hour format in every language. |

## Patient-data and eligibility rules

| ID | Rule |
| --- | --- |
| BRL-008 | Every service requires name, one mobile-number field, numeric age, and gender. |
| BRL-009 | The gender field's globally allowed values are `Male` and `Female`. |
| BRL-010 | A service may restrict gender eligibility. The form shows only genders eligible for the selected service; it does not preselect a sole allowed value. |
| BRL-011 | A service may restrict age eligibility. The form prevents an age outside the selected service's configured range from being submitted. |
| BRL-012 | Future service-specific fields are additive to the four base fields and remain an open catalog input. |
| BRL-013 | Mobile numbers may be international. Release 1 uses a single input field; the precise validation standard remains to be decided. |

## Submission rules

| ID | Rule |
| --- | --- |
| BRL-014 | Booking is public and guest-based; no account or OTP verification is used. |
| BRL-015 | The visitor must accept terms before submission. Terms are provided by plugin code, initially using placeholder text, and are opened by a form link/button. |
| BRL-016 | The visitor must pass a plugin-generated localized arithmetic CAPTCHA before submission. |
| BRL-017 | A successful-submission result is shown only after CRM acceptance. |
| BRL-018 | If CRM availability or submission fails, the visitor receives an error/retry action. No booking is queued locally. |

## Required service-catalog inputs

For every Release 1 service, the project must provide:

1. Stable internal identifier and localized display names.
2. Duration.
3. CRM mapping identifier(s), once the CRM contract is known.
4. Required extra patient fields, if any.
5. Age and gender eligibility rules, if any.
6. Availability category/mapping required by the CRM.

These inputs are prerequisites for final functional acceptance criteria and implementation.
