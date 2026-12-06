# Public and Administrative API Design

**Last updated:** 2026-12-06

All public routes remain under `/wp-json/mahan-clinic/v1/` and use safe localized envelopes, form-token/cookie binding, origin checks, HTTPS, rate limits, and server validation. Instant fields are explicit UTC ISO 8601 values; local dates/times are separate values in the validated WordPress IANA timezone. See [timezone/date handling](timezone-and-date-handling.md).

| Route purpose | Method | Local responsibility |
| --- | --- | --- |
| Services | `GET` | List active local services. |
| Doctors | `GET` | List active doctors assigned to selected service. |
| Slots | `GET` | List selected doctor’s local grid slots for today plus 29 dates, normalized as selectable/disabled. |
| Hold slot | `POST` | Atomically create/reuse/replace a ten-minute hold; returns opaque token/expiry only. |
| CAPTCHA | `POST` | Create local challenge. |
| Book | `POST` | Validate active hold/customer data, resolve/create Didar Person, then create one Deal. |

No public endpoint retrieves CRM availability or exposes CRM data/credentials. If integration is disabled/incomplete, no booking endpoint creates holds and the shortcode renders only a localized unavailable message. Administrative management uses WordPress-admin endpoints/screens restricted to `manage_options`. Calendar loads return `revision` and `scheduling_revision`; complete-grid saves supply both and receive `409 calendar_conflict` without partial writes if stale. Draft endpoints require owner plus tab secret and are never public. See [calendar versioning](calendar-versioning.md) and [atomic hold protocol](atomic-hold-protocol.md).

`Book` returns only safe plugin outcomes: `booked`, `slot_unavailable`, `hold_expired`, `didar_unavailable`, `validation_error`, `captcha_invalid`, `rate_limited`, or `internal_error`. A `booked` result requires confirmed Deal creation; if local booked-state persistence fails, it still returns the same visitor-safe booked result while internal state becomes `needs_review_locked`. When handled by a still-running worker, non-2xx Didar replies, timeouts, malformed/missing expected response fields, API errors, and ambiguous outcomes release the matching commit lease without automatic replay and map to `didar_unavailable`; raw Didar details are never exposed. If the worker terminates or the commit lease expires before resolution, recovery transitions `booking_in_progress` to `needs_review_locked` (never automatically `available`).
