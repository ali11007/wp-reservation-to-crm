# UX Requirements

**Last updated:** 2026-12-06

- Mobile-first guided flow: service → assigned doctor → local slot → customer details → terms/CAPTCHA → summary → result.
- The date/time control displays today plus the next 29 local calendar dates and every global grid time; available slots are selectable and all other states are disabled without reason detail. It never indicates CRM retrieval.
- After selection, clearly show a ten-minute hold countdown and that expiry requires reselection. Explicit in-flow cancel/change releases it; page refresh preserves it; an unreported close/loss expires it.
- Summary identifies service, doctor, and clinic-local date/time.
- Confirmed result says “appointment booked.” Worker-handled failure or ambiguous outcome never claims success and offers retry.
- Administrators receive a prominent confirmation/warning before global schedule changes and doctor/service deletion/deactivation.
- Existing localization, RTL/LTR, error-summary, focus, disabled-control, Jalali/Gregorian, and 24-hour-time requirements remain applicable.
