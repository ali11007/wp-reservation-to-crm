# Didar Clinic Configuration

**Status:** Required values not supplied; no account queried  
**Last reviewed:** 2026-12-03

## Required settings

| Setting | Required | How it is obtained | Validation before enablement |
| --- | --- | --- | --- |
| API base URL | Yes | Official default is `https://app.didar.me`. | HTTPS URL; production value is restricted configuration. |
| API key | Yes | Didar Settings → external-server connections → Didar connection; an admin creates/manages the key. | Non-empty; encrypted/non-autoloaded; never rendered/logged. Do not validate it by a production mutation. |
| Shared Person/Deal owner ID | Yes | Clinic owner supplies it from the production account. | Clinic owner confirms the selected active allowed user; no production API call is required for test verification. |
| Pipeline ID | Yes | Clinic owner supplies the selected production pipeline ID for `کال سنتر`. | Clinic owner confirms it is the selected account pipeline; real ID remains restricted local configuration. |
| Pipeline stage ID | Yes | Clinic owner supplies the selected production stage ID for `نوبت دهی` under `کال سنتر`. | Clinic owner confirms it belongs to the selected pipeline; real ID remains restricted local configuration. |
| Deal field map | Yes | Developer maps verified metadata from `GetCustomfieldList`. | Fixed fields are listed with approved runtime keys in `didar-deal-field-mapping.md`. Release 1 has no service-specific extras; each future extra needs its own active compatible field map. |

The plugin must not use authenticated Didar read APIs to populate booking availability or schedule data. These administrative retrieval operations are configuration verification only.

## Production-only launch policy

| Rule | Requirement |
| --- | --- |
| CRM test account | None exists and none is required. Automated integration behavior is tested against the documented mock adapter. |
| Production credentials | Never use them for contract testing, synthetic Person/Deal creation, negative cases, or load testing. |
| Production activation | Requires an explicit administrator action and clinic-owner acceptance of the documented unverified runtime risks. |
| Evidence | Keep only sanitized configuration/approval evidence; do not commit secrets, real IDs, patient data, or production response bodies. |

## Secret handling

- API key is a query parameter in Didar URLs. Redact the entire query string from logs, exceptions, metrics, screenshots, and test reports.
- Store the key encrypted in a non-autoloaded WordPress option; encryption key remains outside the repository.
- Browser requests never contain Didar base URL, key, owner/pipeline/stage IDs, or custom-field keys.
- A failed settings validation renders a generic administrator-safe message without echoing secrets.

## Current blockers

There is one production account only; no CRM test account exists. Clinic review supplied a selected owner, pipeline `کال سنتر`, stage `نوبت دهی`, and complete fixed-field metadata. Approved fixed Deal-field IDs/keys are documented in `didar-deal-field-mapping.md`; owner/pipeline/stage runtime IDs remain restricted local configuration. `Deal.SourceId` is intentionally omitted because it is optional in Didar and not required by this project.
