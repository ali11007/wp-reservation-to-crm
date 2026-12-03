# Performance and Reliability Requirements

**Last updated:** 2026-12-02

| ID | Requirement | Acceptance criterion |
| --- | --- | --- |
| PERF-001 | Local slot reads shall serve only the selected doctor’s grid for today plus 29 dates. | No CRM call is made for availability. |
| PERF-002 | Slot hold creation and final availability/hold validation shall use database-level atomic constraints. | Two requests cannot obtain/use the same capacity-one slot. |
| PERF-003 | Holds shall expire after ten minutes and release resources. | Expired holds cannot block new selections. |
| PERF-004 | Didar calls occur only after local validation; public rate limits reject abuse before the adapter; one active hold permits only one in-flight booking submission. | No unnecessary or concurrent duplicate Didar request occurs. |
| PERF-005 | Confirmed Deal creation updates local slot state; Person-resolution/create or Deal failure/ambiguity releases it without automatic replay. | No false success or local queue occurs. |
| REL-001 | Person lookup, Person creation, and Deal creation time out after configurable 15-second values. | A timeout is safe failure/release and never automatically replays Deal creation. |

No CRM availability caching or availability performance dependency exists in Release 1.
