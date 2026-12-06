# Project Overview

**Status:** Specification complete; production Didar activation pending
**Last updated:** 2026-12-06

## Release 1 outcome

A guest selects an active service, an active doctor assigned to that service, and one locally available doctor slot from today through the next 29 clinic-local calendar dates. After collecting and validating customer data, terms acceptance, and CAPTCHA, WordPress resolves a Didar Person by normalized E.164 mobile (creates one only when absent) and creates a Didar Deal. A successful response with `Response.Id` means the visitor sees **“appointment booked.”**

## Ownership and scope

- WordPress is the source of truth for doctors, services, doctor-service assignments, global scheduling settings, slots, holds, and local availability.
- Administrators with `manage_options` manage this data and booking-terms content in WordPress.
- Didar is the destination for customer and booking data in a newly created Deal. WordPress does not retrieve availability, schedules, doctors, or services from Didar and does not synchronize them.
- One doctor/time slot has capacity one. Slots belong to doctors, not doctor-service pairs.
- The public horizon is today plus the next 29 clinic-local calendar dates; dates beyond it are not shown.
- WordPress retains no customer or booking record after Deal creation; it marks the local slot unavailable. Past slots, holds, statuses, and tombstones are automatically removed after slot end time.

## In scope

- Public guest booking through `[mahan_clinic_booking]`.
- Service → doctor → date/time → customer details → terms/CAPTCHA → summary → Deal creation.
- Active/inactive doctors and services with explicit Persian, Arabic, and English names (no fallback); services additionally support age/gender eligibility and text-only optional extra fields with stable keys/localized labels/required state.
- Many-to-many service-to-doctor assignment, configured from the service editor.
- Global administrator-configured 30–90 minute slot length in 15-minute increments and global daily start/end times aligned to that grid; a per-doctor calendar grid lets administrators individually enable slots and save availability. Unsaved edits warn on navigation and are never public.
- Ten-minute server-side holds from slot selection; one hold per browser/form context survives refresh. Explicit in-UI selection change/cancel releases it; close/crash/network loss expires it; administrative disabling/deactivation/global-grid change invalidates it. Administrators see holds separately; public users see disabled non-selectable entries.

If Didar confirms a Deal but WordPress cannot persist the booked state, the slot stays locked/unavailable (`needs_review_locked`), the visitor still sees “appointment booked,” and the admin calendar shows a separate needs-review state. Similarly, if the booking worker terminates or the commit lease expires while the external outcome is unknown, recovery transitions the slot to `needs_review_locked` without persisting customer or CRM payloads. Resolution can only finalize booked/unavailable; it cannot reopen the slot.
- Persian, Arabic, and English; Persian Jalali presentation, Arabic/English Gregorian presentation, and WordPress site timezone semantics.
- Restricted administrator-managed Didar API key/base URL, shared Person/Deal owner, pipeline, and stage settings; `SourceId` is not used. Incomplete/disabled integration exposes only a localized booking-unavailable message. Developer-managed custom-field mapping controls whether a local extra field is public.
- Existing security controls, HTTPS/TLS, rate limiting, localized arithmetic CAPTCHA, administrator-managed booking-terms content, and redacted incident logging. Only encrypted normalized mobile may be logged for manual Didar-failure follow-up, for 30 days. One mobile may hold/book multiple different future appointments.

## Out of scope

- CRM-owned availability, calendar, appointment, doctor, service, or schedule retrieval/synchronization.
- WordPress customer/booking history, reporting, cancellation, rescheduling, notifications, payments, OTP, or accounts.
- Configurable slot capacity, group bookings, per-service/per-doctor duration, or staff roles beyond `manage_options`.
- Administrator-maintained Didar field mapping.

## Open dependencies

Didar Create Person, Get Person by Mobile, Create Deal, and Get Custom Fields endpoints and the fixed Deal-field metadata/mapping are documented (Release 1 has no service-specific extras). No Didar Sandbox or separate CRM test account exists. Restricted production credentials, owner/pipeline/stage runtime IDs, actual production field writability/value formats, production runtime response/error semantics, rate limits, and idempotency remain unresolved/unverified and are required/accepted only for production activation. When a still-running worker receives a definite failure or handled ambiguous response, it releases the matching commit lease/slot for retry without automatic replay (accepted duplicate/orphan risk); if the worker terminates or the commit lease expires before resolution, recovery transitions the slot to `needs_review_locked`. Automated integration tests use `MockDidarAdapter` and controlled HTTP fakes/mocks; synthetic production CRM tests are prohibited.
