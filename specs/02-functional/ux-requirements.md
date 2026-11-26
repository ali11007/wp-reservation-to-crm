# UX Requirements

**Status:** Approved rules to date; detailed visual design is out of scope  
**Phase:** 06 — UX & API Specification  
**Last updated:** 2026-11-26

## Booking form

- The form is embedded with `[mahan_clinic_booking]`.
- It is a public, mobile-first, guided flow: service → weekly availability → patient details → terms/CAPTCHA/summary → submission.
- The weekly calendar initially opens on the current clinic-local week, permits forward navigation to the CRM-defined horizon, and permits return only to weeks previously visited in the session.
- Persian is Jalali with a Saturday-first calendar; Arabic and English are Gregorian with Monday-first calendars.
- All languages use 24-hour times.
- Unavailable days/times remain visible but disabled.
- Changing service clears the selected time and fetches new availability.

## Validation and recovery

- When validation fails, show an error summary at the top of the active step.
- Show a clear localized inline error beside each affected field.
- Move keyboard focus to the summary after failed submission.
- Preserve valid previous input while the visitor corrects errors.
- CRM availability/submission failure offers a safe error and retry action without claiming a booking succeeded.

## Booking summary

- Immediately before submission, show the selected service and appointment time.
- The successful result may retain submitted values for the active browser view; immediate clearing is not required.

## Localization and direction

- The plugin receives active language from Polylang.
- Plugin-owned WordPress i18n catalogs provide UI messages in Persian, Arabic, and English.
- Persian and Arabic layouts must support right-to-left direction; English must support left-to-right direction.
- Localized CAPTCHA wording follows the active language.
