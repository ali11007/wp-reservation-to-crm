# CRM Integration Boundary

**Status:** Black-box contract; not implementation-ready  
**Phase:** 05 — Data Model & Integration Design  
**Last updated:** 2026-11-26

## Confirmed integration rules

1. The CRM is the source of truth for availability, appointment records/status, staff operations, reporting, and notifications.
2. WordPress communicates with the CRM server-to-server through the WordPress HTTP API.
3. Availability is requested synchronously after service selection and for later weekly navigation.
4. Final submission synchronously revalidates/attempts booking through the CRM.
5. WordPress shows success only after CRM acceptance.
6. CRM unavailability produces a visitor retry error; WordPress neither queues nor automatically replays a booking.
7. Automatic replay after an ambiguous booking timeout is prohibited until CRM idempotency behavior is verified.
8. CRM credentials are configured through the restricted settings page and are never exposed to the browser or logs.
9. Every code-defined service will use an explicit CRM mapping identifier/configuration; localized service names are never used for CRM matching.
10. In Release 1, clinician/provider identifiers remain CRM-internal. The plugin neither presents nor sends clinician selection or assignment data.
11. CRM timeouts are developer-tunable code constants: initially 10 seconds for availability and 15 seconds for booking submission.
12. Release 1 does not locally cache CRM availability; every availability request calls the CRM adapter.

## Required adapter contract

The plugin will depend on an internal adapter interface rather than a CRM product directly. Its conceptual operations are:

| Operation | Input known today | Output required by WordPress | CRM details pending |
| --- | --- | --- | --- |
| `getAvailability` | Selected internal service key; requested weekly range | Available slots or a classified error | Endpoint, service mapping, date format, time zone, pagination/horizon, auth. |
| `submitBooking` | Selected internal service key; selected CRM slot identifier; locally valid booking values | Accepted, slot unavailable, rejected, or transient-failure classification | Endpoint, payload fields, create semantics, duplicate matching, response/status/error schema, idempotency. |

## Explicit non-assumptions

- No claim is made that the CRM has a REST API, webhooks, appointment endpoints, availability endpoints, or an idempotency feature.
- No CRM endpoint, request field, response field, authentication method, rate limit, or retry behavior is specified until supported by documentation/test access.
- No automated synchronization exists beyond the immediate synchronous interactions described above.

## CRM discovery checklist

Before this integration can be designed or implemented, obtain:

1. Product name, version, vendor, and technical contact.
2. API documentation and a sandbox/test environment.
3. Authentication method and credential lifecycle.
4. Availability, service, provider, branch, and working-hours ownership/endpoints.
5. Booking create/read/update/cancel semantics and supported fields.
6. Patient matching/duplicate behavior.
7. Status lifecycle and notification triggers.
8. Concurrency/reservation/idempotency guarantees.
9. Rate limits, timeouts, webhooks, and outage/error conventions.
10. Test data, access policy, and go-live process.
