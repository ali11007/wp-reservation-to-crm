# Performance Requirements

**Status:** Draft; approved baseline  
**Phase:** 07 — Security, Performance & Reliability Requirements  
**Last updated:** 2026-11-26

## Operating assumptions

- Expected maximum booking attempts: approximately 1,000 per day.
- The public flow runs on shared hosting.
- CRM availability and booking calls are synchronous.

## Requirements

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| PERF-001 | The plugin shall not locally cache CRM availability in Release 1. | Every availability request invokes the CRM adapter; a CRM failure never displays a locally cached availability result. |
| PERF-002 | Final booking submission shall always revalidate through the CRM, regardless of how recently availability was displayed. | A displayed slot is not treated as a reservation by WordPress. |
| PERF-003 | Plugin-internal rate limiting shall reject excessive requests before unnecessary CRM communication. | A rate-limited booking request does not invoke the CRM adapter. |
| PERF-004 | React shall use WordPress-provided packages rather than bundle a duplicate React runtime. | Build review confirms WordPress packages are declared as externals/dependencies. |
| PERF-005 | The plugin shall avoid persistent local appointment/patient storage and background booking queues. | No appointment database writes or booking replay jobs occur. |

## Deferred measurements

Page and API response targets cannot be finalized until hosting capacity, CRM latency/rate limits, and actual service catalog/API behavior are known.
