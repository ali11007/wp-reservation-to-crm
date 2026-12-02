# Implementation Plan

**Status:** Documentation planning only; implementation requires final specification approval
**Last updated:** 2026-12-02

| Phase | Work | Dependency / completion evidence |
| --- | --- | --- |
| 1 | Implement dedicated custom tables and `manage_options` admin UX for doctors, services, assignments, booking terms, global settings, Jalali doctor-slot calendars, drafts, and conflict warnings. | Approved specification; initial catalog/terms required. |
| 2 | Implement public selection/read endpoints and database-atomic ten-minute hold lifecycle. | Tests prove capacity one, refresh/expiry/invalidation, and today-plus-29 horizon. |
| 3 | Implement customer validation, terms/CAPTCHA, review, localization, and final hold recheck. | Initial catalog and terms content. |
| 4 | Implement Didar Person lookup/create then Deal-create adapter. | Credentials, runtime IDs, developer custom-field map, sandbox. |
| 5 | Connect confirmed Person/Deal results to local booked/release/needs-review-lock behavior and visitor messaging. | Verified response/error/idempotency mapping. |
| 6 | Test scheduling changes, admin warnings, deletion/deactivation, cleanup, concurrency, security, and end-to-end workflow. | All prior phases and acceptance evidence. |

The plan deliberately excludes CRM availability retrieval/synchronization, local customer/booking history, and any unverified Didar API capability.
