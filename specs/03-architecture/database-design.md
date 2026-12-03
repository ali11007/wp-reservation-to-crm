# Data Model and Storage Design

**Last updated:** 2026-12-02

## Local WordPress-owned custom tables

| Entity | Required data / rule |
| --- | --- |
| `Doctor` | Immutable plugin-generated UUID, explicit Persian/Arabic/English names, active state. No locale fallback. |
| `Service` | Immutable plugin-generated UUID, explicit Persian/Arabic/English names, active state, optional gender/inclusive whole-year age eligibility, configured text fields with stable keys, localized labels, and required state. No locale fallback. |
| `ServiceDoctor` | Many-to-many service-to-doctor assignment, maintained from service administration. |
| `SchedulingSettings` | Global 30–90 minute duration in 15-minute increments, global 24-hour `HH:mm` start/end, WordPress site timezone; end > start and span exactly divisible by duration. |
| `BookingTermsSettings` | Administrator-managed plain-text terms for Persian, Arabic, and English. |
| `DoctorSlot` | Stable ID, doctor ID, site-timezone start/end, state (`unconfigured`, `available`, `held`, `booked/unavailable`, `needs_review_locked`). Capacity is exactly one; database constraints prevent concurrent active hold/booked states. Public API reduces every nonavailable state to disabled; admin UI distinguishes state. |
| `SlotHold` | Slot ID, opaque browser/form association, issued/expiry timestamp (ten minutes). One active hold per context survives refresh; explicit release is used on in-flow cancel/change, otherwise close/crash/loss expires it. Global grid changes invalidate active holds. It contains no customer data. |
| Calendar draft state | Administrator-only unsaved slot selections. Its client/server storage mechanism is intentionally unspecified; it never feeds public availability and is discarded/retained only through explicit editor behavior. |
| `BookedTombstone` | Minimal immutable deleted doctor/service display name(s) and booked slot marker retained after deletion only until scheduled-time cleanup; no customer/Deal data. |
| `DidarSettings` | Encrypted API key/base URL plus administrator-entered Person/Deal owner ID, pipeline ID, and stage ID; all are required for a saved/enabled integration. `SourceId` is omitted. |
| `DidarFieldMap` | Developer-maintained mapping from all fixed local/customer keys plus publishable extras to verified, non-deleted, compatible Didar Deal custom-field keys/types. Required fixed keys: first/last/mobile, Latin-digit age, Persian gender, Persian service/doctor names, immutable UUIDs, Jalali date, Persian-numeral time. |

`DoctorSlot` status is updated to unavailable after confirmed Didar Deal creation. No local customer, Deal, or booking record is persisted. Past slots, statuses, holds, and tombstones are automatically removed after slot end time.

## Scheduling-change rules

Global setting changes require a high-impact warning and invalidate active holds. Booked/unavailable slots representing confirmed bookings retain their time. On a day containing a booked slot, remaining unbooked slots become unavailable. Future days containing no booked slot are cleared and must be reconfigured. Deactivation preserves configuration/slots while removing new-booking visibility; deletion removes configuration and unbooked slots. Both are allowed with warning; administrators handle customer notification. A confirmed Deal followed by failed local persistence results in `needs_review_locked`; it is never publicly selectable and can only be finalized booked/unavailable.

## External data boundary

The ephemeral customer object contains first/last name, normalized E.164 mobile, age, canonical gender, and mapped/published text extras. The adapter queries Didar by E.164 then, for Iranian numbers only, local `09xxxxxxxxx` form; zero result creates a Person, exactly one result is reused, and multiple results fail safely. If a Person-create duplicate race occurs, it performs one fresh lookup and can reuse exactly one result. Person creation requires non-empty `Response.Id`. The Deal duplicates every customer/booking value into developer-mapped custom fields: Latin-digit age, Persian `مرد`/`زن`, Persian service/doctor names plus immutable WordPress UUIDs, separate Jalali Persian-numeral date/time `TextBox` values, and title `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}`. Description and optional `SourceId` are omitted; Deal requires non-empty `Response.Id`. Terms/CAPTCHA are excluded. Didar data is not copied into WordPress.
