# Stakeholders and Roles

**Last updated:** 2026-12-06

| Role | Responsibility |
| --- | --- |
| Visitor | Selects service, assigned doctor, locally available slot, and submits customer data. |
| WordPress administrator | Has `manage_options`; manages doctors, services, assignments, global schedule/settings, slots, plain-text localized terms, and Didar runtime IDs (owner/pipeline/stage). |
| Developer / maintainer | Maintains plugin code and developer-managed Didar field mapping (fixed-field metadata is documented; production writability remains unverified). |
| WordPress plugin | Owns local availability/holds, resolves/creates a Didar Person, creates one Deal, and marks the slot unavailable only after confirmed creation. |
| Didar CRM | Receives and stores customer and booking information in a Deal. It is not queried for appointment configuration or availability. |

Deactivation removes an item from new bookings but preserves its configuration/slots. Deletion permanently removes its configuration and unbooked slots. Both are allowed despite future booked slots; administrators must notify affected customers. There is no separate staff scheduler role in Release 1.
