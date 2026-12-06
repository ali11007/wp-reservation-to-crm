# Didar API Mapping

**Status:** Official endpoints verified; clinic-specific mapping and production runtime behavior pending
**Last updated:** 2026-12-03

| Plugin operation | Officially documented Didar operation | Required request/result rule | Remaining input |
| --- | --- | --- | --- |
| Find Person | `POST https://app.didar.me/api/contact/getbyphonenumber?apikey=...` | Body contains stored-format mobile; use exactly one `Response[].Id`. | E.164 compatibility, zero/multiple/error behavior; runtime behavior remains unverified. |
| Create Person | `POST https://app.didar.me/api/contact/save?apikey=...` | `Contact` body; documented required `LastName`/`OwnerId`; use `Type=Person`, first name, mobile. Require `Response.Id`. | Owner ID and duplicate/error behavior; synthetic production testing is prohibited. |
| Create Deal | `POST https://app.didar.me/api/deal/save_v2?apikey=...` | Documented required `Title`, `PersonId`, `PipelineId`, `PipelineStageId`; plugin sets owner/fixed mapped fields and omits optional source. Require `Response.Id`. | Owner/pipeline/stage IDs, service-extra maps, validation/timeout/idempotency behavior. |
| Discover field metadata | `POST https://app.didar.me/api/customfield/GetCustomfieldList?apikey=...` | No body; developer identifies non-deleted, `FieldType=Deal`, compatible keys/types. | Clinic metadata response and approved map. |

The API key is a query parameter in documented calls; implementation must prevent it from appearing in logs, errors, browser traffic, or telemetry. A missing/invalid key is documented as HTTP 401, but the exact error body is unknown. `Deal.Description` is intentionally omitted; title is `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}`. Every fixed customer/booking value and published service extra requires an approved Deal custom-field mapping; a local extra remains unpublished until that mapping exists.
