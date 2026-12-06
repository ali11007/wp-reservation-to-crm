# Didar API Contract

**Status:** Official-documentation baseline; no Didar Sandbox exists and no production runtime execution evidence exists
**Last reviewed:** 2026-12-06

## Evidence legend

| Label | Meaning |
| --- | --- |
| Officially documented | Supported by the named Didar developer-documentation page. |
| Production runtime observed | Observed only during an authorized real booking, never a test. No claims currently carry this label; synthetic or negative production tests are prohibited. |
| Inferred | A project implementation conclusion, not a Didar guarantee. |
| Unknown | Not documented and not tested. |

## Shared transport and authentication

| Item | Contract | Evidence |
| --- | --- | --- |
| Base URL | `https://app.didar.me` | Officially documented: [Start API](https://developers.didar.me/start-API.md). |
| Authentication | `apikey` query parameter, e.g. `?apikey={{API_KEY}}`. | Officially documented: Start API. |
| Invalid/missing key | HTTP `401` and an authentication error. Exact body/code is not published. | Officially documented: Start API. |
| Body content type | `Content-Type: application/json` for documented JSON-body operations. | Officially documented: Start API and operation pages. |
| Success envelope | JSON; primary value is commonly `Response`, which may be an object or array depending on operation. | Officially documented: Start API. |
| TLS | Base URL is HTTPS. | Officially documented: Start API. |
| Other HTTP statuses, validation body, API error code schema, rate limit, timeout | Unknown. | Not documented in reviewed pages; Not Tested. |

API keys are server-only secrets. Because Didar places the key in the URL, implementation must redact request URLs before logs, error reports, traces, or support evidence are stored.

## 1. Find Person by mobile

| Item | Contract | Evidence |
| --- | --- | --- |
| Method and path | `POST /api/contact/getbyphonenumber?apikey=...` | Officially documented: [Get Person By Mobile](https://developers.didar.me/Get-Person-By-Mobile.md). |
| Request body | `{"MobilePhone":"<string>"}`; `MobilePhone` is required. | Officially documented. |
| Lookup comparison | Send the mobile in the same format in which it is stored in Didar. | Officially documented. |
| Example response | `{"Response":[{"Id":"<person-id>","PhoneNumber":"<mobile>","Code":"<code>"}]}`. | Officially documented. |
| Zero/multiple result behavior | Unknown. The response is an array, but no official zero/multiple example or policy was found. | Not Tested. |
| Retry safety | Unknown. It is a read operation, but Didar publishes no retry contract. | Not documented. |

No optional lookup-body properties are listed on the reviewed operation page.

The confirmed plugin policy is: empty `Response[]` proceeds to Person creation; exactly one result is reused; multiple results, malformed JSON, a missing `Response`, or any API error releases the local slot and does not create a Deal.

## 2. Create Person

| Item | Contract | Evidence |
| --- | --- | --- |
| Method and path | `POST /api/contact/save?apikey=...` | Officially documented: [Create Person](https://developers.didar.me/Create-Person.md). |
| Required top-level body | `Contact` object. | Officially documented. |
| Required documented Contact properties | `Contact.LastName` and `Contact.OwnerId`. | Officially documented. |
| Person discriminator | Use `Contact.Type: "Person"` when creating a person. | Officially documented. |
| Project-required submitted values | `FirstName`, `LastName`, normalized mobile, configured owner ID, and `Type: "Person"`. | Project policy; field support documented, production runtime success unverified. |
| Mobile property | `Contact.MobilePhone`; documentation says it should be unique. | Officially documented. |
| Optional documented properties | Includes `FirstName`, `Title`, company fields, birth date, phones, email, visibility, `Fields`, and other contact metadata. Their project use is not approved unless explicitly mapped. | Officially documented. |
| Success evidence | Documentation example returns `Response` object including non-empty `Id`, `OwnerId`, `FirstName`, `LastName`, and `MobilePhone`. | Officially documented example; exact stable response schema is not guaranteed. |
| Duplicate-mobile error shape | Unknown. | Not documented; Not Tested. |
| Retry/idempotency | Unknown; no documented idempotency key or replay guarantee. | Not documented. |

The reviewed Create Person page lists these additional optional `Contact` properties: `FirstName`, `Title`, `CompanyName`, `CompanyId`, `BirthDate`, `BirthDateMessageId`, `MobilePhone`, `WorkPhone`, `WorkPhoneExtension`, `Fax`, `Email`, `IsVIP`, `BackgroundInfo`, `Position`, `CustomerCode`, `NationalCode`, `ZipCode`, `CityId`, `ProvinceId`, `VisibilityType`, `Fields`, `OtherPhones`, `OtherEmails`, `Websites`, `BankAccounts`, and `Addresses`; top-level `SegmentIds` is also documented. The page does not state a generic nullable/length/error contract for these properties. The plugin sends only its approved subset above.

The plugin requires a non-empty `Response.Id` before a Deal call. On a duplicate-mobile response after a no-result lookup, it may perform exactly one fresh lookup; this is project policy, not a documented Didar retry guarantee. When handled by a still-running worker, an ambiguous Person-create outcome releases the matching commit lease/slot, offers a visitor retry, and is never automatically replayed (an orphan/duplicate Person is an accepted risk); if the worker dies or the commit lease expires before resolution, recovery transitions `booking_in_progress` to `needs_review_locked`.

## 3. Create Deal

| Item | Contract | Evidence |
| --- | --- | --- |
| Method and path | `POST /api/deal/save_v2?apikey=...` | Officially documented: [Create Deal](https://developers.didar.me/Create-Deal.md). |
| Required top-level body | `Deal` object. | Officially documented. |
| Required documented Deal properties | `Deal.Title`, `Deal.PersonId`, `Deal.PipelineId`, `Deal.PipelineStageId`. | Officially documented. |
| Person linkage | `PersonId` must be the ID of an existing Didar Person; name/mobile is not accepted in its place. | Officially documented. |
| Optional project-used properties | `OwnerId` and `Fields` are documented properties. `SourceId` is documented but intentionally omitted. | Officially documented; project decision. |
| Custom fields | `Deal.Fields` is an object keyed by technical custom-field keys. Only fields defined for Deals may be sent. | Officially documented. |
| Omitted project properties | `Description`, company fields, status, prices, labels, items, and unrelated metadata are omitted unless later expressly approved. | Project scope. |
| Deal items | If `DealItems` is supplied, each item requires `ProductId` and `Quantity`; the plugin sends no Deal items. | Officially documented; project scope. |
| Success evidence | Documentation example returns `Response` object including a non-empty `Id`, `PersonId`, `OwnerId`, pipeline/stage fields, source fields, and `Fields`. | Officially documented example; production runtime behavior unverified. |
| Validation/error/duplicate semantics | Unknown. | Not documented; Not Tested. |
| Retry/idempotency | Unknown; official documentation reviewed does not describe an idempotency key or reliable create-result lookup. | Not documented. |

The reviewed Create Deal page lists these additional optional `Deal` properties: `Description`, `CompanyId`, `OwnerId`, `Status`, `Price`, `LabelIds`, `SourceId`, `SourceOther`, `ReferrerId`, `ExpectedCloseDate`, `LostReasonId`, `LostReasonNote`, `LostReasonOther`, `VisibilityType`, `CurrencyId`, `Fields`, `CreatorId`, `OtherContactIds`, `IsPaid`, `UserLosing`, `ChangeToWonTime`, and `ChangeToLossTime`. `DealItems` is optional, but each included item requires `ProductId` and `Quantity`; its documented optional members are `UnitPrice`, `Price`, `Discount`, `DiscountPercent`, `TaxPercent`, `Description`, and `VariantId`. The page documents conditional use for the loss/won-related properties, but does not publish a generic nullable/length/error contract. The plugin sends only the approved subset above and no `DealItems`.

The plugin accepts success only when a syntactically valid response has a non-empty `Response.Id`. When handled by a still-running worker, any non-2xx response, timeout, malformed JSON, missing `Response`, missing expected `Response.Id`, or API error is normalized to the safe visitor-facing `didar_unavailable` outcome: release the matching commit lease/slot and offer retry without exposing Didar error content, and never auto-replay Deal creation. This release-slot policy carries an accepted duplicate-Deal risk unless Didar support provides a reliable idempotency/reconciliation mechanism. If the PHP worker terminates or the 120-second commit lease expires while the external outcome is unknown (or if local booked-state persistence fails after a confirmed Deal), recovery moves `booking_in_progress` to `needs_review_locked` rather than making the slot available. The project does not use a Sandbox or create synthetic production Deals to investigate runtime behavior.

Didar rate limits remain unknown. The plugin-side policy is one in-flight booking submission per active hold and no automatic retry, which limits duplicate traffic without asserting a Didar rate-limit value.

## 4. Get custom-field metadata

| Item | Contract | Evidence |
| --- | --- | --- |
| Method and path | `POST /api/customfield/GetCustomfieldList?apikey=...` | Officially documented: [Get Custom Fields](https://developers.didar.me/Get-Custom-Fields.md). |
| Body | No request body. | Officially documented. |
| Response shape | `Response` object keyed by custom-field ID. | Officially documented example. |
| Documented metadata | `Id`, `Key`, `BizDomainId`, `Type`, `FieldType`, `ControlType`, `Order`, `IsSearchable`, `Title`, `DefaultValue`, `Options`, `ViewOptions`, `IsDeleted`, `ExcludedPipeLineIds`, `RequiredPipeLineStageIds`. | Officially documented example. |
| Writability, length, value validation, requiredness | Cannot be determined generically from the reviewed page. `RequiredPipeLineStageIds` is metadata, not a documented write-validation contract. | Unknown; requires clinic-supplied metadata or Didar support. Synthetic production tests are prohibited. |

## Known compatibility issue

Didar lookup requires the stored mobile format. The plugin standardizes on E.164. This is compatible for Persons created by the plugin if Didar accepts/stores that exact value, but it may fail to find legacy Didar Persons stored in local Iranian formatting. This is an **inferred migration risk** requiring clinic-owner acceptance before launch; it is not tested by synthetic production lookups.

## Sanitized examples

Examples below use synthetic values and are documentation-derived, not executed test transcripts.

```http
POST https://app.didar.me/api/contact/getbyphonenumber?apikey=REDACTED
Content-Type: application/json

{"MobilePhone":"+989990001234"}
```

```json
{"Response":[{"Id":"11111111-1111-1111-1111-111111111111","PhoneNumber":"+989990001234","Code":"90001"}]}
```

```http
POST https://app.didar.me/api/contact/save?apikey=REDACTED
Content-Type: application/json

{"Contact":{"Type":"Person","FirstName":"نمونه","LastName":"آزمایشی","MobilePhone":"+989990001234","OwnerId":"22222222-2222-2222-2222-222222222222"}}
```

```http
POST https://app.didar.me/api/deal/save_v2?apikey=REDACTED
Content-Type: application/json

{"Deal":{"Title":"رزرو نوبت — نمونه آزمایشی — خدمت نمونه — ۱۴۰۵/۰۹/۱۲ ۱۴:۳۰","PersonId":"11111111-1111-1111-1111-111111111111","OwnerId":"22222222-2222-2222-2222-222222222222","PipelineId":"33333333-3333-3333-3333-333333333333","PipelineStageId":"44444444-4444-4444-4444-444444444444","Fields":{"FIELD_KEY_PLACEHOLDER":"synthetic value"}}}
```
