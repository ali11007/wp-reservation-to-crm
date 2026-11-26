# Appointment Workflows

**Status:** Approved provisional workflow model  
**Phase:** 02 — Business Process Modeling  
**Last updated:** 2026-11-25

## WF-001: Guest guided booking

**Actor:** Visitor/patient  
**Preconditions:**

- The shortcode renders a booking form with a valid language context.
- The CRM is reachable when availability is requested.
- The selected service is available in the code-defined service catalog.

**Main flow:**

1. The visitor opens the public general booking form.
2. The visitor chooses a service.
3. The plugin requests availability for that service from the CRM.
4. The plugin displays CRM-supplied availability in a weekly calendar-style UI with selectable times. It initially opens on the current clinic-local week and does not expose earlier weeks/dates. The visitor can navigate forward between weeks and can navigate back only to weeks previously visited in that session; the CRM determines the bookable horizon. A week starts Saturday in Persian and Monday in Arabic and English. Unavailable dates/times remain visible but disabled. All locales use 24-hour time format.
5. The visitor selects a time slot.
6. The visitor supplies name, mobile number, numeric age, and gender.
7. The plugin restricts and validates age and gender using the selected service's eligibility rules.
8. The visitor opens/reviews the booking terms, accepts them, and completes the localized arithmetic CAPTCHA.
9. The visitor submits the request.
10. The plugin validates all local inputs and revalidates/reserves the slot through the CRM according to the future CRM contract.
11. If the CRM accepts the request, the plugin displays a successful-submission result. Exact wording and reference data depend on the CRM response contract.

```mermaid
flowchart TD
    A[Open public booking form] --> B[Choose service]
    B --> C[Request service availability from CRM]
    C --> D[Show weekly calendar and available times]
    D --> E[Choose slot]
    E --> F[Enter patient details]
    F --> G[Validate service eligibility]
    G --> H[Accept terms and solve arithmetic CAPTCHA]
    H --> I[Submit booking request]
    I --> J[CRM revalidates / accepts request]
    J --> K[Show successful-submission result]
```

## WF-002: CRM availability is unavailable

1. The visitor has selected a service.
2. The CRM fails to return availability.
3. The plugin shows an error and a retry action.
4. The plugin does not show cached, fabricated, or locally calculated availability.

## WF-003: Slot is no longer available at submission

1. The visitor has selected a slot and completed the form.
2. The CRM rejects the final request because the slot is no longer available.
3. The plugin clearly tells the visitor to choose another slot.
4. The plugin must not show a success result or create a local queued booking.

## WF-004: CRM submission failure

1. The visitor submits a locally valid booking request.
2. The CRM cannot be reached or returns a non-acceptance error.
3. The plugin shows a retry-later/retry action.
4. The plugin writes a technical incident log without turning WordPress into a durable booking queue.
5. The plugin must not claim that an appointment was created.

## WF-005: Change service before submission

1. The visitor uses Back to return to service selection.
2. The visitor chooses another service.
3. The plugin clears the prior slot selection.
4. The plugin requests and displays availability for the newly selected service.

## Workflow diagram including exceptional paths

```mermaid
flowchart TD
    A[Select service] --> B{CRM availability returned?}
    B -- Yes --> C[Show weekly times]
    B -- No --> D[Show error and retry]
    D --> A
    C --> E[Select slot]
    E --> F[Enter patient details]
    F --> G{Eligibility valid?}
    G -- No --> F
    G -- Yes --> H[Terms + CAPTCHA]
    H --> I[Submit]
    I --> J{CRM accepts request?}
    J -- Yes --> K[Show CRM-dependent success]
    J -- Slot unavailable --> C
    J -- Unavailable/error --> L[Show retry error]
    L --> I
```

## Open workflow decisions

| ID | Decision |
| --- | --- |
| OQ-002 | Whether Release 1 includes appointment types beyond the selected service. |
| OQ-005 | Exact CRM acceptance, confirmation, approval, rejection, and modification lifecycle. |
| OQ-007 | Exact successful-submission content, including whether a CRM reference number is shown. |
