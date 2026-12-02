# REST Schema to the Didar Adapter Boundary

**Last updated:** 2026-12-02

Public data uses ISO Gregorian date/time values with the WordPress site timezone; Jalali is presentation-only.

| Endpoint | Input | Safe output |
| --- | --- | --- |
| `GET /services` | none | Active local services. |
| `GET /services/{serviceId}/doctors` | allowlisted service ID | Active assigned doctors. |
| `GET /doctors/{doctorId}/slots` | allowlisted doctor ID; today plus 29-date horizon | Every local grid slot normalized as `selectable` or `disabled`. |
| `POST /holds` | selected local slot ID | Opaque hold ID and expiry, maximum ten minutes. |
| `POST /captcha` | locale | Existing localized CAPTCHA response. |
| `POST /bookings` | service ID, doctor ID, slot ID, hold ID, customer `{firstName,lastName,mobile,age,gender,extras}`, CAPTCHA, terms accepted | `{"submission":"booked"}` only after non-empty Didar Deal ID. |

The booking controller validates assignment, local slot, horizon, and active hold/context. The adapter sends normalized E.164 mobile to Didar lookup, reuses exactly one Person or creates one, then sends every customer/booking value in mapped Deal custom fields. It never sends terms/CAPTCHA.

All Didar operations use configurable 15-second timeouts. Documented endpoints and API-key query authentication are known; actual clinic IDs, custom-field keys/types, sandbox behavior, error schema, and idempotency remain pending.
