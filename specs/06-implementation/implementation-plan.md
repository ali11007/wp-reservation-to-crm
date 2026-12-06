# Implementation Plan

**Status:** High-level roadmap; see [Implementation Breakdown](implementation-breakdown.md) for the authoritative execution backlog, task IDs, dependencies, and execution order
**Last updated:** 2026-12-06

| Phase | Work | Dependency / completion evidence |
| --- | --- | --- |
| 1 | Implement versioned custom tables, explicit idempotent schema migrations, and `manage_options` UX for catalog/settings, private per-tab drafts, complete-grid saves, and conflict warnings. | MySQL 5.7+/MariaDB 10.3+ InnoDB preflight; verified with test fixtures (real clinic catalog/terms are launch configuration inputs, not code blockers). |
| 2 | Implement public selection/read endpoints and the specified database-atomic hold/commit-lease lifecycle. | Tests prove capacity one, refresh/expiry/invalidation, crash recovery, and today-plus-29 horizon. |
| 3 | Implement customer validation, terms/CAPTCHA, review, localization, and final hold recheck. | Tested with local catalog/terms fixtures (real clinic catalog/terms are launch configuration inputs). |
| 4 | Implement Didar adapter interface, `MockDidarAdapter`, HTTP transport (tested via controlled HTTP fakes/mocks), Person resolution, and Deal payload mapper using documented API contracts and the fixed Deal-field map. | No Didar Sandbox, CRM test account, production credentials, or runtime IDs are required for implementation or automated tests. |
| 5 | Connect confirmed Person/Deal results to local `booked`/worker-handled release/`needs_review_locked` behavior and visitor messaging. | `MockDidarAdapter` outcome matrix and interrupted-commit recovery tests; production runtime response/error/field-writability/idempotency behavior remains an explicit launch risk. |
| 6 | Test scheduling changes, revision conflicts/drafts, deletion/deactivation, cleanup/recovery, concurrency, security, and mock-based end-to-end acceptance; complete production-only launch gate separately before enabling production Didar. | Local acceptance passes with `MockDidarAdapter`; production enablement requires restricted credentials/runtime IDs, clinic-owner risk acceptance, and explicit admin activation. |

The plan deliberately excludes CRM availability retrieval/synchronization, local customer/booking history, and any unverified Didar API capability.
