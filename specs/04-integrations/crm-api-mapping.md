# Didar API Mapping

**Status:** Partially verified; clinic-specific mapping pending
**Last updated:** 2026-12-02

| Plugin operation | Verified Didar operation | Required request/result rule | Remaining input |
| --- | --- | --- | --- |
| Find Person | `POST /api/contact/getbyphonenumber?apikey=...` | Body contains exact normalized mobile; reuse exactly one `Response[].Id`. | Zero/multiple/error HTTP semantics in sandbox. |
| Create Person | `POST /api/contact/save?apikey=...` | `Contact.Type=Person`, `LastName`, `OwnerId`; plugin also sends first name and mobile. Require `Response.Id`. | Actual base URL/owner ID and validation/error behavior. |
| Create Deal | `POST /api/deal/save_v2?apikey=...` | `Title`, `PersonId`, `PipelineId`, `PipelineStageId` required; plugin also sets owner/source and mapped fields. Require `Response.Id`. | Actual IDs, custom fields/types, error/idempotency behavior. |
| Discover field metadata | `POST /api/customfield/GetCustomfieldList?apikey=...` | Developer identifies non-deleted, `FieldType=Deal`, compatible keys/types for all fixed/published values. | Clinic field inventory and approved map. |

The API key is a query parameter in documented calls; implementation must prevent it from appearing in logs, errors, browser traffic, or telemetry. `Deal.Description` is intentionally omitted; title is `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}`. Every fixed customer/booking value and published service extra requires an approved Deal custom-field mapping; a local extra remains unpublished until that mapping exists.
