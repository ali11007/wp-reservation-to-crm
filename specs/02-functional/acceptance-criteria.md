# Acceptance Criteria and Traceability

**Status:** Draft for Phase 3 review  
**Last updated:** 2026-11-25

## End-to-end acceptance scenarios

### AC-001: Eligible guest can submit a booking request

Given a guest has opened the form in a supported language,  
When they select a service, select a CRM-provided available slot, provide valid required data, pass eligibility validation, accept terms, and solve CAPTCHA,  
Then the plugin sends one booking request to the CRM and displays success only if the CRM accepts it.

**Traces to:** FR-001 through FR-025.

The successful result may retain the entered values during the active browser view; immediate client-side clearing is not required.

### AC-002: Service change invalidates a slot

Given a guest selected a slot for Service A,  
When they return and select Service B,  
Then the prior slot is cleared and availability is fetched for Service B.

**Traces to:** FR-010, FR-011.

### AC-003: Ineligible visitor cannot submit

Given a selected service is limited by age and/or gender,  
When the visitor supplies an ineligible value,  
Then the form prevents submission and explains the invalid field without calling the CRM to create a booking.

**Traces to:** FR-015, FR-016.

### AC-004: Availability failure is safe

Given the CRM availability request fails,  
When the visitor has selected a service,  
Then the form displays no selectable substitute availability and provides an error/retry action.

**Traces to:** FR-023.

### AC-005: Concurrent slot loss is safe

Given a visitor selects a displayed slot,  
When the CRM rejects final submission because another booking took it,  
Then the form does not show success and directs the visitor to choose another slot.

**Traces to:** FR-024, FR-025.

### AC-006: CRM submission outage is safe

Given a valid completed form,  
When the CRM cannot accept the booking request,  
Then the visitor sees a retry-later/retry result, no appointment is queued in WordPress, and the incident is eligible for technical logging.

**Traces to:** FR-026; BR-018.

### AC-007: Localization and calendar rules apply

Given Polylang supplies the active page language,  
When the form renders,  
Then Persian uses Jalali and Saturday-first weeks, while Arabic/English use Gregorian and Monday-first weeks; all times use 24-hour notation.

**Traces to:** FR-007, FR-009, FR-028, FR-029.

## Unverifiable until CRM discovery

- Exact request/response payloads and response classifications.
- Definition of CRM acceptance and status transitions.
- CRM-provided booking reference behavior.
- CRM booking horizon and week-query parameters.
- CRM concurrency/reservation guarantees.
