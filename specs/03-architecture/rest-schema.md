# REST Schema to the Didar Adapter Boundary

**Last updated:** 2026-12-03

Public machine data uses Gregorian ASCII `YYYY-MM-DD`/`HH:mm` local grid fields and UTC instants as ISO 8601 values with `Z` (never timezone-free timestamps). Local values are interpreted only in the validated WordPress IANA timezone; Jalali is presentation/input conversion only. The complete contract is [timezone/date handling](timezone-and-date-handling.md).

| Endpoint | Input | Safe output |
| --- | --- | --- |
| `GET /services` | none | Active local services. |
| `GET /services/{serviceId}/doctors` | allowlisted service ID | Active assigned doctors. |
| `GET /doctors/{doctorId}/slots` | allowlisted doctor ID; today plus 29-date horizon | Every local grid slot normalized as `selectable` or `disabled`, with `localDate`, `localStartTime`, `siteTimezone` (IANA), and explicit UTC `startsAt`/`endsAt` where exposed. |
| `POST /holds` | selected local slot ID | Opaque hold ID and expiry as explicit UTC ISO instant, maximum ten minutes. |
| `POST /captcha` | locale | Existing localized CAPTCHA response. |
| `POST /bookings` | service ID, doctor ID, slot ID, hold ID, customer `{firstName,lastName,mobile,age,gender,extras}`, CAPTCHA, terms accepted | `{"submission":"booked"}` only after non-empty Didar Deal ID. |

The booking controller validates assignment, local slot, horizon, and active hold/context. The adapter sends normalized E.164 mobile to Didar lookup, reuses exactly one Person or creates one, then sends every customer/booking value in mapped Deal custom fields. It never sends terms/CAPTCHA.

All Didar operations use configurable 15-second timeouts. Documented endpoints and API-key query authentication are known; actual clinic IDs, custom-field keys/types, production runtime behavior, error schema, and idempotency remain pending. Mock-based tests cover the plugin behavior; synthetic production CRM tests are prohibited.
