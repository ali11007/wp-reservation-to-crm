# Didar CRM Integration Boundary

**Status:** Official-documentation baseline; production-only launch decision pending
**Last updated:** 2026-12-03

## Confirmed boundary

WordPress owns all appointment configuration and local availability. Didar is called only after WordPress validates the selected local slot and active hold. No CRM availability, schedule, doctor, service, appointment, or calendar data is retrieved or synchronized.

The required server-side sequence is:

1. `POST /api/contact/getbyphonenumber?apikey=...` using normalized E.164 mobile; for Iranian `+98` input only, retry lookup with local `09xxxxxxxxx` format after an E.164 zero result.
2. Reuse exactly one returned Person ID; on zero result, `POST /api/contact/save?apikey=...` with `Contact.Type="Person"`, first/last name, mobile, and configured owner ID. A duplicate-mobile create race may trigger one fresh lookup and reuse exactly one resulting Person.
3. Empty Person lookup result proceeds to Person creation; exactly one result is reused. Require a non-empty Person `Response.Id`; multiple results, malformed response, missing `Response`, failure, or unknown outcome releases the local slot and prevents Deal creation.
4. `POST /api/deal/save_v2?apikey=...` with Person ID and administrator-configured owner, pipeline, and stage IDs. `SourceId` is omitted because it is optional and out of project scope.
5. Send all customer/booking values in developer-mapped, non-deleted compatible `Deal.Fields`: first/last/mobile, Latin-digit age, Persian `مرد`/`زن` gender, Persian service/doctor names plus immutable WordPress UUIDs, separate Jalali Persian-numeral date/time `TextBox` values, and every published extra. The existing `شرح خدمت` `TextArea` maps service Persian name; other required fields need provisioning. Title is `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}` and description is omitted.
6. Only a syntactically valid non-empty Deal `Response.Id` marks the local slot unavailable and shows “appointment booked.” If that state cannot persist, the slot stays needs-review locked and visitor success remains. Any non-2xx response, malformed/missing response field, API error, or unknown result is a safe `didar_unavailable` outcome: release the slot, offer retry, expose no raw Didar error, and never auto-replay.

Official documentation fixes the base URL at `https://app.didar.me`, uses an `apikey` query parameter, and documents HTTP 401 for a missing/invalid key. It documents neither validation-error bodies, rate limits, timeout behavior, idempotency, nor a reliable ambiguous-create reconciliation operation. API key/base URL and runtime IDs are restricted encrypted settings; base URL, API key, owner, pipeline, and stage are mandatory before integration can save/enable. Custom-field mapping is developer-managed, and local service extras must not be public until mapped. API keys, raw responses, and raw errors never reach browser/logs.

## Remaining verified-contract work

Each Person lookup/create and Deal-create request has a project-configured 15-second timeout; this is not a Didar-published timeout guarantee. The documented endpoints establish request shapes but not this clinic’s API key, owner/pipeline/stage IDs, Deal custom-field keys/types, API error/HTTP semantics, rate limits, runtime behavior, or idempotency. See `didar-api-contract.md`, `didar-clinic-configuration.md`, and `didar-deal-field-mapping.md`. The mock adapter is the automated test boundary; no synthetic production CRM write is authorized.

The missing runtime behavior is a launch risk to be accepted explicitly by the clinic owner before production booking is enabled. It is not an implementation prerequisite and cannot be inferred from mocks.

Didar rate limits are unknown. The plugin permits only one in-flight booking submission for an active hold and performs no automatic retry. Ambiguous Person or Deal creates release the local slot and offer retry; potential orphan/duplicate Person and duplicate Deal outcomes are accepted risks.
