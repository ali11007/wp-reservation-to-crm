# Public and Administrative API Design

**Last updated:** 2026-12-02

All public routes remain under `/wp-json/mahan-clinic/v1/` and use safe localized envelopes, form-token/cookie binding, origin checks, HTTPS, rate limits, and server validation.

| Route purpose | Method | Local responsibility |
| --- | --- | --- |
| Services | `GET` | List active local services. |
| Doctors | `GET` | List active doctors assigned to selected service. |
| Slots | `GET` | List selected doctor’s local grid slots for today plus 29 dates, normalized as selectable/disabled. |
| Hold slot | `POST` | Atomically create/replace a ten-minute hold. |
| CAPTCHA | `POST` | Create local challenge. |
| Book | `POST` | Validate active hold/customer data, resolve/create Didar Person, then create one Deal. |

No public endpoint retrieves CRM availability or exposes CRM data/credentials. If integration is disabled/incomplete, no booking endpoint creates holds and the shortcode renders only a localized unavailable message. Administrative management uses WordPress-admin endpoints/screens restricted to `manage_options`.

`Book` returns only safe plugin outcomes: `booked`, `slot_unavailable`, `hold_expired`, `didar_unavailable`, `validation_error`, `captcha_invalid`, `rate_limited`, or `internal_error`. A `booked` result requires confirmed Deal creation; if local booked-state persistence fails, it still returns the same visitor-safe booked result while internal state becomes needs-review locked. Non-2xx Didar replies, malformed/missing expected response fields, API errors, and unknown outcomes map to `didar_unavailable`; raw Didar details are never exposed.
