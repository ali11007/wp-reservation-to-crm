# Public REST Schema up to the Adapter Boundary

**Status:** Plugin-owned contract; CRM mapping explicitly blocked  
**Last updated:** 2026-11-26  
**Traceability:** ADR-003, ADR-018–ADR-021, ADR-028–ADR-030; FR-002–FR-026; SEC-001–SEC-008, SEC-016, SEC-018–SEC-021; REL-001–REL-003; AC-001–AC-006.

## Scope and shared transport rules

All routes are under `/wp-json/mahan-clinic/v1/`. These schemas stop at the internal adapter boundary; they do not define a CRM request, authentication scheme, payload, endpoint, slot format, or status.

| Rule | State | Source / unresolved dependency |
| --- | --- | --- |
| HTTPS is mandatory; a non-SSL request is rejected before processing. | Confirmed | SEC-016, ADR-028 |
| Every request carries a short-lived opaque form token and matching plugin-issued `HttpOnly`, `Secure`, `SameSite=Lax` cookie. | Confirmed | SEC-005a, ADR-021; token header/form name is proposed below |
| Validate `Origin`/`Referer` where present/expected; reject unauthorized origins. | Confirmed | SEC-005b |
| Responses use the safe common envelope and localized visitor messages. | Confirmed | ADR-019 |
| Exact token issuance/refresh bootstrap and expiry duration. | Proposed requirement requiring review | No existing requirement defines the mechanism/duration |

**Proposed header convention (review required):** `X-Mahan-Clinic-Form-Token: <opaque token>`. The matching cookie is never readable by JavaScript. If the header/cookie is missing, expired, mismatched, or origin validation fails, return safe `validation_error` with no CRM call. The concrete status code is deliberately not prescribed.

Success envelope:

```json
{"success": true, "data": {}}
```

Error envelope:

```json
{
  "success": false,
  "error": {
    "code": "validation_error",
    "message": "Localized safe visitor message",
    "retryable": false,
    "fields": {"patient.mobile": "Localized safe field message"}
  }
}
```

`fields` appears only for field-level validation and maps stable plugin field keys to safe localized messages. Do not include credentials, raw CRM responses, IP-derived identifiers, tokens, CAPTCHA answers, stack traces, or internal scenario names (SEC-005, SEC-009, SEC-021).

## Canonical representations and validation

| Name | Schema / rule | State and source |
| --- | --- | --- |
| `serviceKey` | A configured code-defined key, strict server allowlist. Dummy keys are test fixtures only. | Confirmed: FR-002, SEC-019; real catalog blocked BLK-003 |
| `weekStart` | ISO Gregorian `YYYY-MM-DD`, representing the locale-defined clinic-local week start. | Confirmed convention: ADR-018; client week-start calculation is UI-owned |
| Date/time | Browser ↔ plugin dates are ISO Gregorian; Jalali is presentation only. Times display 24-hour. | Confirmed: ADR-018, FR-009, FR-029 |
| `slotId` | Non-empty opaque value emitted by current availability response; exact format is never parsed or constructed by the client. | Confirmed opacity; real format blocked DM-OQ-003 |
| `name` | Required non-empty locally validated string; exact length/character policy is **proposed and pending review**. | FR-013, SEC-018 |
| `mobile` | Required E.164-style string beginning `+` and country code. | Confirmed: FR-014, SEC-020 |
| `age` | Required numeric value; must satisfy selected service range. | Confirmed: FR-013, FR-016 |
| `gender` | Required `Male` or `Female`, then selected-service allowlist. | Confirmed: FR-007, FR-015, SEC-019 |
| Extra patient fields | Only configured service-defined fields; field names/schema are blocked by catalog/CRM discovery. | FR-017, BLK-002/003 |

No local schema asserts that a value is accepted by the future CRM. Patient values are collected and validated locally, then forwarded only according to the future adapter mapping. Terms acceptance and CAPTCHA answer/challenge are local controls and are not CRM-bound (FR-021).

## `GET /availability`

**Purpose:** retrieve CRM-backed availability for one selected service/week. **Rate limit:** 60 requests per HMAC-derived `REMOTE_ADDR` identity per minute (SEC-002, SEC-005c). It never returns cached/fabricated availability (FR-023, PERF-001).

Query schema:

```json
{"serviceKey": "configured_service_key", "weekStart": "YYYY-MM-DD"}
```

`serviceKey` and `weekStart` are required. The server verifies valid ISO date syntax, permitted service, no past calendar date/week exposure, and the applicable locale week convention before adapter invocation. It does not impose a local forward horizon (FR-004–FR-007). Exact treatment of a CRM horizon/rejection is blocked.

Success `data` schema (plugin-normalized, CRM-independent):

```json
{
  "weekStart": "YYYY-MM-DD",
  "slots": [
    {"slotId": "opaque", "startAt": "YYYY-MM-DDTHH:mm:ss", "endAt": "YYYY-MM-DDTHH:mm:ss", "state": "selectable|unavailable"}
  ]
}
```

`slots` may be empty. `clinicTimeZone` and offset handling are pending CRM/site decision (DM-OQ-003); no real CRM schema is implied. Malformed adapter data is not returned; return `crm_unavailable` safely.

## `POST /captcha`

**Purpose:** issue a localized arithmetic challenge with server-side opaque, short-lived, single-use state containing no patient data (FR-022; SEC-006–SEC-008). **Rate limit:** 10 requests per HMAC-derived `REMOTE_ADDR` identity per 10 minutes (SEC-003, SEC-005c).

Request body:

```json
{"locale": "fa|ar|en"}
```

`locale` is validated against supported Polylang language context; a mismatch/unsupported value is `validation_error`. Whether locale is sent or inferred is a **proposed request-shape detail requiring review**; it does not affect CRM.

Success `data` schema:

```json
{"challengeToken": "opaque", "prompt": "localized arithmetic prompt", "expiresAt": "ISO-8601 timestamp"}
```

Token syntax and lifetime are intentionally unspecified pending a security design decision. The prompt contains no patient data; answer is never returned. A new challenge does not make an old solved/expired challenge reusable.

## `POST /bookings`

**Purpose:** validate one locally complete attempt and synchronously call the future adapter for revalidation/submission. **Rate limit:** 5 requests per HMAC-derived `REMOTE_ADDR` identity per 10 minutes, checked before CRM communication (SEC-004; PERF-003).

Request body:

```json
{
  "serviceKey": "configured_service_key",
  "slotId": "opaque availability-derived value",
  "patient": {"name": "...", "mobile": "+...", "age": 16, "gender": "Male"},
  "captcha": {"challengeToken": "opaque", "answer": "localized numeric answer"},
  "termsAccepted": true
}
```

All shown fields are required except future configured `patient` extras. `termsAccepted` must be literal `true`; it is not sent to the adapter/CRM. CAPTCHA is verified server-side and consumed on success/expiry rules. The following field keys are reserved for safe errors: `serviceKey`, `weekStart`, `slotId`, `patient.name`, `patient.mobile`, `patient.age`, `patient.gender`, `patient.extra.<key>`, `captcha.challengeToken`, `captcha.answer`, `termsAccepted`.

On accepted adapter result, success data is deliberately minimal:

```json
{"submission": "accepted"}
```

This means the adapter accepted under its contract; it must not claim a confirmed appointment, status, reference, or notification. The production success schema/content is blocked by OQ-005, OQ-007, and DM-OQ-004/005.

## Errors, rate limits, and pending items

| Code | When used | `retryable` | Required handling / source |
| --- | --- | --- | --- |
| `validation_error` | Token/origin/schema/eligibility/terms failure | false | Summary plus fields where applicable; no adapter call. FR-013–FR-020, SEC-018 |
| `captcha_invalid` | Missing/invalid/expired/used CAPTCHA | true | Request/solve a fresh challenge; no adapter call. FR-022, SEC-006–008 |
| `slot_unavailable` | Adapter classifies final slot loss | false | Return to selection/reload availability. FR-024 |
| `crm_unavailable` | Adapter outage, malformed normalized result, transient error, or timeout | true | Safe retry later; no success/cache/queue/replay. FR-023, FR-026, REL-001–003 |
| `rate_limited` | Endpoint threshold exceeded | true | Localized safe retry-later response; no counters/CRM details. SEC-002–005 |
| `internal_error` | Unexpected plugin failure | true | Generic safe error and redacted incident log. ADR-019 |

The response may optionally include a safe retry indication, but exact `Retry-After` header/value and HTTP status mapping are **proposed requirements requiring review**; existing requirements require safe retryability, not a concrete wire representation. The real CRM auth, request fields, response mapping, time zone, slot identity, pagination/horizon, status/reference fields, idempotency, and provider/service mappings remain blocked by BLK-001/002/003 and ADR-P-001–003.
