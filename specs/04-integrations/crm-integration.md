# Didar CRM Integration Boundary

**Status:** Documented API sequence; clinic configuration and runtime evidence pending
**Last updated:** 2026-12-02

## Confirmed boundary

WordPress owns all appointment configuration and local availability. Didar is called only after WordPress validates the selected local slot and active hold. No CRM availability, schedule, doctor, service, appointment, or calendar data is retrieved or synchronized.

The required server-side sequence is:

1. `POST /api/contact/getbyphonenumber?apikey=...` using normalized E.164 mobile.
2. Reuse exactly one returned Person ID; on zero result, `POST /api/contact/save?apikey=...` with `Contact.Type="Person"`, first/last name, mobile, and configured owner ID. A duplicate-mobile create race may trigger one fresh lookup and reuse exactly one resulting Person.
3. Require a non-empty Person `Response.Id`; multiple lookup results, failure, or unknown outcome releases the local slot and prevents Deal creation.
4. `POST /api/deal/save_v2?apikey=...` with Person ID and administrator-configured owner, pipeline, stage, and mandatory website-source IDs.
5. Send all customer/booking values in developer-mapped, non-deleted compatible `Deal.Fields`: first/last/mobile/age, Persian gender, Persian service/doctor names plus stable IDs, separate Jalali Persian-numeral date/time `TextBox` values, and every published extra. Title is `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}` and description is omitted.
6. Only a non-empty Deal `Response.Id` marks the local slot unavailable and shows “appointment booked.” If that state cannot persist, the slot stays needs-review locked and visitor success remains. Any other failure/unknown result releases it; no automatic replay occurs.

API key/base URL and runtime IDs are restricted encrypted settings; base URL, API key, owner, pipeline, stage, and website source are mandatory before integration can save/enable. Custom-field mapping is developer-managed, and local service extras must not be public until mapped. API keys, raw responses, and raw errors never reach browser/logs.

## Remaining verified-contract work

Each Person lookup/create and Deal-create request has a configurable 15-second timeout. The documented endpoints establish request shapes but not this clinic’s actual base URL/API key, owner/pipeline/stage/source IDs, Deal custom-field keys/types, API error/HTTP semantics, rate limits, sandbox evidence, or idempotency. These remain mandatory pre-implementation inputs.
