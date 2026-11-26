# Data Model and Storage Design

**Status:** Approved local ownership model; CRM mapping pending  
**Phase:** 05 — Data Model & Integration Design  
**Last updated:** 2026-11-26

## Ownership model

| Data domain | System of record | WordPress treatment |
| --- | --- | --- |
| Service definitions | Plugin code | Developer-maintained configuration; no database service manager. |
| Availability and working schedule | CRM | Retrieved on demand; never locally calculated or treated as authoritative. |
| Appointment/booking record and status | CRM | Not persisted as a WordPress appointment record. |
| Patient record and duplicate matching | CRM, exact behavior unknown | WordPress does not create a local patient database. |
| CRM connection settings | WordPress restricted settings | Non-autoloaded encrypted configuration. |
| CAPTCHA challenge | WordPress transient | Opaque-token-keyed, short-lived, single-use state; no patient data. |
| Technical incidents | Protected runtime log file | Redacted, rotating, 30-day retention. A CRM booking-submission failure may include only an encrypted E.164 mobile number for manual follow-up. |

## Local conceptual entities

### ServiceDefinition (code configuration)

| Field | Status | Purpose |
| --- | --- | --- |
| `key` | Required | Stable developer-defined internal identifier. |
| `localized_name` | Required | Display name per supported language. |
| `duration` | Required | Service duration used in the CRM availability/booking mapping. |
| `eligibility` | Required when applicable | Age range and allowed gender values. |
| `required_extra_fields` | Optional | Service-specific patient fields. |
| `crm_mapping` | Required before launch | Explicit stable CRM identifier/configuration. Localized display names must never be used as integration keys. Exact shape is unknown. |

### AvailabilitySlot (CRM response, transient UI data)

| Field | Status | Purpose |
| --- | --- | --- |
| `service_key` | Required locally | Associates displayed data with selected service. |
| `slot_identifier` | Required from CRM | Opaque value required for final booking/revalidation; exact name/format unknown. |
| `start_at` / display date-time | Required from CRM | Slot time, interpreted in clinic/site time zone. Exact canonical format is pending CRM documentation. |
| `availability state` | Required from CRM | Drives selectable/disabled presentation. |

### BookingSubmission (ephemeral request model)

No database row is created. The browser submits a request that can contain a selected service, selected slot, and locally collected form values. The exact CRM-bound subset and field names are unresolved.

The following values are **not** sent to the CRM by approved requirement: CAPTCHA answer/challenge data and terms acceptance/version data.

## Constraints

- Booking/patient values must not be stored in long-lived transients, local queues, WordPress posts, or custom tables. Logs exclude patient data except the encrypted E.164 mobile exception for qualifying CRM booking-submission failures.
- The plugin must not infer a slot identifier, schedule, or appointment status.
- A CRM rejection or outage leaves no local appointment artifact.

## Open data-model questions

| ID | Question |
| --- | --- |
| DM-OQ-001 | Which base and service-specific patient fields does the CRM accept/require for a booking? |
| DM-OQ-002 | Does the CRM identify/match an existing patient by mobile number, and what should happen when it finds one? |
| DM-OQ-003 | What service and slot identifiers, date/time format, and time-zone semantics does the CRM require? |
| DM-OQ-004 | Does the CRM create an appointment, a request, a lead, or another record at submission? |
| DM-OQ-005 | Which CRM result fields may be safely shown to the visitor? |
