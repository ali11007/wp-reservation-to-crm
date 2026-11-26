# Security Requirements

**Status:** Draft; approved controls recorded below  
**Phase:** 07 — Security, Performance & Reliability Requirements  
**Last updated:** 2026-11-26

## Public endpoint abuse controls

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| SEC-001 | The plugin shall enforce rate limits internally, without an external infrastructure dependency. | Limits operate with the plugin and WordPress hosting alone. |
| SEC-002 | Availability requests shall be limited to 60 requests per IP per minute. | The 61st request inside a rolling/fixed configured one-minute window returns a safe `rate_limited` response. |
| SEC-003 | CAPTCHA creation shall be limited to 10 requests per IP per 10 minutes. | The 11th request in the configured period returns `rate_limited`. |
| SEC-004 | Booking submissions shall be limited to 5 requests per IP per 10 minutes. | The 6th request in the configured period returns `rate_limited` before calling the CRM. |
| SEC-005 | Rate-limit responses shall be localized, safe for visitors, and retryable. | The response exposes no internal counter, CRM, or infrastructure detail. |
| SEC-005c | Rate-limit identities shall be transient keys derived from an HMAC hash of `REMOTE_ADDR`; raw IP addresses shall not be retained for this control. Forwarded-IP headers are ignored in Release 1. | Rate-limit storage contains no readable IP address, and unverified forwarded headers cannot alter the limit identity. |
| SEC-005a | Public REST requests shall require a plugin-issued short-lived opaque form token bound to the visitor browser by an `HttpOnly`, `Secure`, `SameSite=Lax` cookie. | A request without a valid, unexpired token and matching cookie is rejected before CRM communication. |
| SEC-005b | The plugin shall enforce same-origin `Origin`/`Referer` validation for public REST requests where those headers are present/expected. | A request from an unauthorized origin is rejected before processing. |

## CAPTCHA

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| SEC-006 | CAPTCHA validation shall be server-side. | A client-provided answer alone cannot bypass server validation. |
| SEC-007 | CAPTCHA challenges shall be opaque-token-keyed, short-lived, and single-use. | A successful or expired challenge cannot be used again. |
| SEC-008 | CAPTCHA state shall contain no patient data. | Inspection of stored challenge state reveals no name, mobile number, age, or gender. |

## Secrets, data, and logs

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| SEC-009 | CRM credentials shall never be exposed in browser assets, REST responses, or logs. | Repository/build output and public responses contain no usable CRM secret. |
| SEC-010 | CRM credentials stored through settings shall be non-autoloaded and encrypted using a `wp-config.php`-supplied key. | Stored option data is not plaintext usable credentials. |
| SEC-011 | The plugin shall not persist patient or appointment data in WordPress databases, posts, queues, or long-lived transients. Technical logs are also excluded except for the tightly scoped SEC-014 exception. | Search/review of storage confirms no prohibited persistence. |
| SEC-012 | Runtime incident logs shall reside in `wp-content/uploads/mahan-clinic-logs/`, not the plugin directory, and retain entries for 30 days. | The plugin creates an `index.php` and Apache `.htaccess` deny rule; direct HTTP access is verified as blocked on the production host before launch, and old entries are removed by scheduled cleanup. |
| SEC-013 | CRM settings access shall require the WordPress `manage_options` capability. | A user without `manage_options` cannot view or update CRM settings. |
| SEC-014 | For a CRM booking-submission failure that may require clinic follow-up, the incident log may contain the visitor's full E.164 mobile number and no other patient field. The number shall be encrypted at rest and retained no longer than 30 days. | Availability, CAPTCHA, validation, and rate-limit events log no mobile number. A qualifying booking failure records only an encrypted mobile field in addition to non-PII incident metadata. |
| SEC-015 | Runtime logs shall use JSON Lines format: one structured JSON incident object per line. | Each entry can be parsed independently and includes only approved safe fields and the SEC-014 exception where applicable. |
| SEC-016 | The site and all public booking REST requests shall use HTTPS; the plugin shall refuse booking REST processing when WordPress does not detect SSL. | An HTTP booking request is rejected before form/CRM processing. |
| SEC-017 | CRM calls shall use HTTPS with TLS certificate verification enabled. | An invalid/untrusted CRM certificate results in a safe CRM-unavailable error and a redacted incident log. |
| SEC-018 | Every public REST field shall receive server-side schema validation before business processing or CRM communication. | Invalid/missing/malformed values are rejected with safe field errors; client-side validation alone cannot permit a request. |
| SEC-019 | Service keys, gender values, and slot data shall be validated against strict server-side allowlists/expected formats. | A value not valid for the selected service cannot reach the CRM adapter. |
| SEC-020 | Mobile input shall be validated as E.164-style international format on the server. | A nonconforming mobile value cannot be submitted to the CRM adapter. |
| SEC-021 | All rendered output shall use context-appropriate WordPress escaping. | Test/review verifies user- or CRM-derived text cannot render as executable markup/script. |

## CRM reliability requirements

| ID | Requirement | Acceptance criteria |
| --- | --- | --- |
| REL-001 | CRM availability requests shall time out after a configurable code constant, initially 10 seconds. | A request exceeding the configured limit returns a safe retryable CRM-unavailable result. |
| REL-002 | CRM booking-submission requests shall time out after a configurable code constant, initially 15 seconds. | A request exceeding the configured limit never produces a success result. |
| REL-003 | The plugin shall not automatically retry or replay an ambiguous CRM booking-submission timeout. | One timed-out submission yields no automatic second CRM create attempt. |
| REL-004 | Constants controlling CRM timeout values shall be clearly named with the project prefix and documented for developer tuning. | A developer can change timeout values centrally without modifying adapter logic. |

## Pending security design

- Input sanitization/validation and output escaping matrix.
- Security headers/content security policy responsibility.
- Production verification that the shared host blocks direct HTTP access to the log directory.
