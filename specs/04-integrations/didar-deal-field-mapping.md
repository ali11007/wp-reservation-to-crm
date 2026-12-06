# Didar Deal Field Mapping

**Status:** Fixed-field metadata and approved mapping complete/documented; production writability and value-format behavior unverified
**Last reviewed:** 2026-12-06

## Mapping rule

Every value collected by WordPress must have a developer-managed map to an active, non-deleted Didar field whose `FieldType` is `Deal` and whose `ControlType`/options accept the proposed value. A missing or incompatible fixed-field map keeps the public booking flow disabled; a missing map for a service-specific field keeps that field unpublished. Didar fields are intentionally optional; WordPress enforces booking completeness.

The clinic metadata response confirms the following active, non-deleted Deal fields. All have empty `ExcludedPipeLineIds` and `RequiredPipeLineStageIds`; all are optional in Didar. `ShowInAddDeal: false` is UI visibility metadata only and does **not** prove API writability. Runtime keys are documented here by explicit clinic approval; they are configuration identifiers, not credentials.

For appointment title/date/time, first convert the slot UTC instant to the validated WordPress site timezone, then derive its local Gregorian date/time, convert only the date to Jalali, and apply Persian numerals as final formatting. The title and both fields must use that one derived appointment value. They are Didar display strings, not timestamp/offset fields; see [timezone/date handling](../03-architecture/timezone-and-date-handling.md) for the limitation.

| Local value | Didar field metadata | Required representation | Actual field ID / key | Status |
| --- | --- | --- | --- | --- |
| First name | `نام`; Deal `TextBox`; active | Submitted text | `7fee86eb-ae30-4ef2-b8dc-aa4c0cae44a4` / `Field_8783_0_23` | Metadata verified; write untested |
| Last name | `نام خانوادگی`; Deal `TextBox`; active | Submitted text | `344f6752-a329-4c84-9975-7a0d863c9a17` / `Field_8783_0_24` | Metadata verified; write untested |
| Mobile | `موبایل`; Deal `TextBox`; active | Normalized E.164 string | `7023ea8e-18ec-4db0-aff5-d906bb8d4013` / `Field_8783_0_25` | Metadata verified; write untested |
| Age | `سن`; Deal `TextBox`; active | Whole-number Latin digits | `e5ae4c90-4496-4b78-8dd9-4e868e3f2d4e` / `Field_8783_0_26` | Metadata verified; write untested |
| Gender | `جنسیت`; Deal `DropDown`; active; options `مرد`, `زن` | Exactly `مرد` or `زن` | `5063beed-a3fb-4062-949c-7743c15baa98` / `Field_8783_4_27` | Metadata verified; write untested |
| Service Persian name | `شرح خدمت`; Deal `TextArea`; active | Local Persian display name | `5a4f9a37-8a17-4972-be1d-3c3e55fd71cf` / `Field_8783_1_4` | Metadata verified; write untested |
| Service stable ID | `شناسه خدمت`; Deal `TextBox`; active | Immutable WordPress UUID | `39b68711-9585-4b6d-8f39-26a206836172` / `Field_8783_0_28` | Metadata verified; write untested |
| Doctor Persian name | `نام پزشک`; Deal `TextBox`; active | Local Persian display name | `27b5c646-0d2d-46b6-89e4-f213092839de` / `Field_8783_0_29` | Metadata verified; write untested |
| Doctor stable ID | `شناسه پزشک`; Deal `TextBox`; active | Immutable WordPress UUID | `2e5e8592-4908-4320-8725-e9b0851c8d63` / `Field_8783_0_30` | Metadata verified; write untested |
| Appointment date | `تاریخ نوبت`; Deal `TextBox`; active | Separate Jalali date with Persian numerals | `02d62bb0-abcc-4e6e-93f4-eccc91885a64` / `Field_8783_0_31` | Metadata verified; write untested |
| Appointment time | `ساعت نوبت`; Deal `TextBox`; active | Separate 24-hour time with Persian numerals | `d0035e8c-38ed-44a1-b2f6-7b441ff6d971` / `Field_8783_0_32` | Metadata verified; write untested |
| Published service extra | No Release 1 field exists. Any future extra requires a dedicated optional Deal `TextBox`. | Configured text value | Not applicable in Release 1 | Deferred until a service extra is approved |

## Field metadata verification procedure

1. Execute `POST /api/customfield/GetCustomfieldList?apikey=REDACTED` whenever the field configuration changes.
2. Retain only records where `FieldType` is `Deal` and `IsDeleted` is `false`.
3. Preserve the mappings above. Release 1 has no service-specific extras. For each future approved WordPress extra, create an optional Deal `TextBox`, capture its metadata, and add an approved developer map before publishing the form field.
4. Do not create synthetic Deals in the production account (no Didar Sandbox or separate CRM test account exists). Obtain type/length/options/mandatory constraints from clinic-supplied metadata, the production UI, or Didar support.
5. Record constraints only from those sources or from real authorized booking outcomes; do not infer them from field title.

## Mapping status and unverified runtime items

- **Completed/documented:** The fixed-field metadata is complete and the approved Release 1 fixed-field mapping is documented above. Release 1 has no service-specific extras.
- **Unverified production behavior:** No runtime evidence confirms that the mapped fields are writable through `Deal.Fields` for the configured pipeline/stage or confirms accepted Persian numeral, UUID, age, or gender formats in production.
- **Post-Release-1 extras only:** There is no authorization to create or modify Didar fields; any future service-specific extra beyond Release 1 requires the clinic to provide or explicitly authorize a compatible active optional Deal `TextBox` field before publication.
