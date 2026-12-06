# Implementation Plan

**Status:** Documentation planning only; implementation requires final specification approval
**Last updated:** 2026-12-03

| Phase | Work | Dependency / completion evidence |
| --- | --- | --- |
| 1 | Implement versioned custom tables, explicit idempotent schema migrations, and `manage_options` UX for catalog/settings, private per-tab drafts, complete-grid saves, and conflict warnings. | Approved specification; MySQL 5.7+/MariaDB 10.3+ InnoDB preflight; initial catalog/terms required. |
| 2 | Implement public selection/read endpoints and the specified database-atomic hold/commit-lease lifecycle. | Tests prove capacity one, refresh/expiry/invalidation, crash recovery, and today-plus-29 horizon. |
| 3 | Implement customer validation, terms/CAPTCHA, review, localization, and final hold recheck. | Initial catalog and terms content. |
| 4 | Implement Didar Person lookup/create then Deal-create adapter against the documented mock. | Credentials, runtime IDs, and developer custom-field map; no CRM test account is required. |
| 5 | Connect confirmed Person/Deal results to local booked/release/needs-review-lock behavior and visitor messaging. | Mock outcome matrix; production runtime response/error/idempotency behavior remains an explicit launch risk. |
| 6 | Test scheduling changes, revision conflicts/drafts, deletion/deactivation, cleanup/recovery, concurrency, security, and end-to-end workflow. | All prior phases and acceptance evidence. |

The plan deliberately excludes CRM availability retrieval/synchronization, local customer/booking history, and any unverified Didar API capability.
