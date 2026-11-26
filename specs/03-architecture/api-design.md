# Public API Design

**Status:** Approved plugin-facing contract; CRM mapping remains pending  
**Phase:** 06 — UX & API Specification  
**Last updated:** 2026-11-26

## Naming and shortcode

- The conflict-avoidance prefix is `mahan_clinic` where underscores are valid, and `mahan-clinic` where WordPress/URL conventions require hyphens.
- The single Release 1 shortcode is `[mahan_clinic_booking]`.
- The prefix applies to PHP symbols, option keys, transient keys, hook names, asset handles, CSS classes, REST routes, and other conflict-prone identifiers, subject to the syntax rules of the target platform.

## Public REST namespace

All public endpoints are under:

```text
/wp-json/mahan-clinic/v1/
```

| Endpoint | Method | Purpose | Authentication |
| --- | --- | --- | --- |
| `/availability` | `GET` | Retrieve CRM-backed availability for a selected service/week. | Public; plugin-internal abuse controls required. |
| `/captcha` | `POST` | Create a localized server-side CAPTCHA challenge. | Public; plugin-internal abuse controls required. |
| `/bookings` | `POST` | Validate and submit one booking attempt through the CRM adapter. | Public; CAPTCHA and plugin-internal abuse controls required. |

No endpoint exposes CRM credentials, raw CRM responses, or appointment-management operations.

All public endpoint requests require a short-lived plugin-issued opaque form token bound to an `HttpOnly`, `Secure`, `SameSite=Lax` browser cookie, and are subject to same-origin checks. This public-form protection is independent of logged-in WordPress nonces.

## Canonical plugin API data convention

- Browser-to-WordPress calendar dates use ISO Gregorian `YYYY-MM-DD` and clinic/site time-zone semantics.
- Jalali presentation is strictly a browser/UI concern for Persian.
- The CRM adapter may transform those canonical values into Jalali or another CRM-required representation after the CRM contract is known.
- Exact endpoint parameters and schemas are deferred until the CRM contract, service catalog, and security rules are finalized.

## Response envelope

Every endpoint returns one of the following JSON envelopes:

```json
{
  "success": true,
  "data": {}
}
```

```json
{
  "success": false,
  "error": {
    "code": "slot_unavailable",
    "message": "Localized safe visitor message",
    "retryable": false,
    "fields": {}
  }
}
```

`fields` is present only for field-level validation and maps safe field keys to localized messages. `message` must be safe for visitors; raw CRM or internal error details are never returned.

## Error categories

| Code category | Visitor behavior |
| --- | --- |
| `validation_error` | Show top-of-step summary and inline field errors. |
| `captcha_invalid` | Show retryable CAPTCHA error. |
| `slot_unavailable` | Return to/reload slot selection. |
| `crm_unavailable` | Show a retry-later/retry result. |
| `rate_limited` | Show a safe retry-later message. |
| `internal_error` | Show a generic retry-later message; log a redacted incident. |

## Open API items

- Rate-limit storage/keying behavior and proxy/IP trust policy.
- Request schemas, slot identity shape, pagination/week navigation parameters.
- CRM response-to-error classification.
- CSRF/request-origin protections appropriate to public endpoints.
- Idempotency behavior pending CRM support.
