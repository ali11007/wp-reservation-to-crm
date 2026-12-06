# Performance and Reliability Requirements

**Last updated:** 2026-12-06

| ID | Requirement | Acceptance criterion |
| --- | --- | --- |
| PERF-001 | Local slot reads shall serve only the selected doctor’s grid for today plus 29 dates. | No CRM call is made for availability. |
| PERF-002 | Slot hold creation and final availability/hold validation shall use database-level atomic constraints. | Two requests cannot obtain/use the same capacity-one slot. |
| PERF-003 | Holds shall expire after ten minutes and release resources. | Expired holds cannot block new selections. |
| PERF-004 | Didar calls occur only after local validation; an exact active hold is atomically converted to one database-backed commit lease before adapter work; public rate limits reject abuse. | No unnecessary or concurrent duplicate Didar request occurs, including after hold expiry. |
| PERF-005 | Confirmed Deal creation updates local slot state; worker-handled Person-resolution/create or Deal failure/ambiguity releases the matching commit lease without automatic replay; interrupted/expired commit leases recover to `needs_review_locked`. | No false success, automatic replay, or local queue occurs, and interrupted commits never reopen automatically. |
| REL-001 | Person lookup, Person creation, and Deal creation time out after configurable 15-second values. | A worker-handled timeout releases the matching commit lease safely and never automatically replays Deal creation; if execution terminates or the lease expires before resolution, recovery transitions to `needs_review_locked`. |

No CRM availability caching or availability performance dependency exists in Release 1.
