# Business Requirements

**Status:** Refactored through interview decisions
**Last updated:** 2026-12-02

| ID | Requirement | Acceptance intent |
| --- | --- | --- |
| BR-001 | WordPress shall be the source of truth for doctors, services, assignments, schedule settings, availability slots, and holds. | No public/admin workflow retrieves these domains from Didar. |
| BR-002 | Users with `manage_options` shall manage doctors, services, assignments, global scheduling settings, doctor-slot calendars, and booking-terms content. | Unauthorized users cannot manage appointment configuration. |
| BR-003 | Doctors shall have explicit Persian, Arabic, and English names plus active state. | There is no automatic locale fallback; only active doctors are bookable. |
| BR-004 | Services shall have explicit Persian, Arabic, and English names, active state, optional age/gender eligibility, and optional required text fields. | There is no automatic locale fallback; only active services are bookable. |
| BR-005 | A service editor shall maintain its assigned doctors. | A visitor selecting a service sees only active assigned doctors; removing an assignment invalidates holds for that service-doctor pair while preserving that doctor's other-service slots. |
| BR-006 | A global administrator-configured slot length (15-minute increments, min 30/max 90) and 24-hour `HH:mm` global start/end times shall determine the scheduling grid for every doctor/service. | End is later than start and span is exactly divisible by slot length; no partial trailing slot. |
| BR-007 | Administrators shall enable local slots through a per-doctor calendar grid only for today plus the next 29 calendar dates. | Public UI shows all in-horizon dates/grid times; available is selectable, while unconfigured/held/booked/unavailable/past-today slots are disabled; later dates are absent. |
| BR-008 | Each doctor slot shall have capacity one and be shared across all services assigned to that doctor. | A successful booking makes that doctor/time unavailable for every service. |
| BR-009 | Selecting a slot shall create a ten-minute server-side hold. | One hold per browser/form context survives refresh; explicit selection change/cancel releases it, close/crash/network loss expires it, and deactivation/admin disable/global-grid change invalidates it. |
| BR-010 | Before Deal creation, WordPress shall validate current local availability and ownership of the active hold. | An expired/lost hold requires the visitor to select another slot. |
| BR-011 | After confirmed Didar Deal creation, WordPress shall mark the slot unavailable and show “appointment booked.” | No local customer/booking record is retained; state cleanup occurs after slot end time. |
| BR-012 | If Didar creation fails or is ambiguous, WordPress shall release the slot and offer retry. | A subsequent unavailable slot produces a clear selection-again message. |
| BR-013 | WordPress shall look up a Didar Person by normalized E.164 mobile, then for Iranian `+98` input only try the equivalent `09xxxxxxxxx` format if the E.164 lookup has no result; it reuses exactly one result or creates a Person if absent. | Zero/one/multiple/failure outcomes follow the integration rules. |
| BR-014 | Every customer-provided field plus selected service, doctor, date, and time shall be stored in mapped Deal custom fields; first/last name and mobile are also sent to the Person. | Required maps include first/last/mobile, Latin-digit age, Persian gender, Persian service/doctor names, immutable UUIDs, Jalali date, Persian-numeral time, and each published extra. |
| BR-015 | Customer data shall include required first name, last name, E.164-style mobile, whole-number age, and gender; services may require text-only extra fields. | Age limits are inclusive; server-side validation rejects invalid fields. |
| BR-016 | Terms acceptance and localized arithmetic CAPTCHA remain mandatory and are not sent to Didar. | Terms are plain-text settings per supported locale. |
| BR-017 | Persian, Arabic, and English booking UI remains supported; WordPress site timezone is authoritative. | Persian is Jalali/Saturday-first; Arabic/English Gregorian/Monday-first; times use 24-hour format. |
| BR-018 | Changing global start/end/slot length shall prominently warn administrators. | Booked slots retain their time; availability reset rules are applied. |
| BR-019 | A global scheduling change shall make remaining unbooked slots unavailable on a day with any booked slot; future days without booked slots are cleared for reconfiguration. | Existing booked slots are unchanged. |
| BR-020 | Doctors/services may be deactivated or deleted even with future booked slots; administrators are responsible for notifying affected customers. | Deactivation preserves configuration/slots but removes new-booking visibility and active holds; deletion removes configuration/unbooked slots but retains a minimal immutable name/slot tombstone until booked time passes. Both warn of impact. |
| BR-021 | Deal title shall be `رزرو نوبت — {first name} {last name} — {service} — {Jalali YYYY/MM/DD HH:mm}`. | Date/time uses clinic timezone and 24-hour time. |
| BR-022 | Appointment date/time Deal custom fields shall be separate Deal `TextBox` fields using Jalali Persian-numeral date and 24-hour Persian-numeral time. | Developer mapping records the compatible fields. |
| BR-023 | A local service-specific field shall not appear publicly until a developer maps it to a compatible Didar Deal custom field. | Every collected field can be stored in Didar. |
| BR-024 | Required Didar settings shall be complete before saving: base URL, API key, Person/Deal owner ID, pipeline ID, and stage ID. | `SourceId` is optional in Didar and omitted by the plugin; incomplete required configuration prevents booking integration enablement. |
| BR-025 | The admin calendar shall visually distinguish active holds from available, disabled/unconfigured, and booked/unavailable slots. | An administrator can recognize that a visitor is completing a booking. |
| BR-026 | If Person creation reports a concurrent duplicate mobile after a no-result lookup, WordPress may perform one fresh lookup and reuse exactly one result. | It then proceeds once to Deal creation; no Deal create is replayed. |
| BR-027 | The same normalized mobile may hold/book multiple different future appointments. | No local cross-booking limit or history is required. |
| BR-028 | A confirmed Didar Deal whose booked local-slot update cannot persist shall leave a needs-review locked slot unavailable. | Visitor sees success; admin can only resolve it to booked/unavailable, never reopen it. |
| BR-029 | Admin calendar edits are committed only by Save. | Navigation warns of unsaved edits; public booking reads last successfully saved availability. |
| BR-030 | Didar Person lookup, Person creation, and Deal creation shall each have a configurable 15-second timeout. | Timeout releases the slot and never replays Deal creation. |
| BR-031 | Incident logging for Person/Deal failures may retain only encrypted normalized mobile for manual follow-up, for 30 days. | No other customer field, API key, raw response, or raw error is logged. |
| BR-032 | Dedicated custom WordPress database tables and database-level atomic constraints shall store/guard scheduling data. | Concurrent requests cannot create more than one active hold/booked state for a capacity-one slot. |
| BR-033 | Concurrent calendar saves shall reject conflicting stale edits and require reload. | One administrator cannot silently overwrite another's saved availability. |

## External integration blocker

The documented API uses API-key query authentication and Create Person/Get Person by Mobile/Create Deal/Get Custom Fields endpoints. Clinic-specific settings/keys, custom-field IDs/types, production runtime behavior, and idempotency remain unresolved. Automated integration tests use the mock adapter; synthetic production CRM tests are prohibited.
