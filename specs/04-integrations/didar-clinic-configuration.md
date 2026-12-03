# Didar Clinic Configuration

**Status:** Required values not supplied; no account queried  
**Last reviewed:** 2026-12-03

## Required settings

| Setting | Required | How it is obtained | Validation before enablement |
| --- | --- | --- | --- |
| API base URL | Yes | Official default is `https://app.didar.me`. | HTTPS URL; production and Sandbox values must not be mixed. |
| API key | Yes | Didar Settings → external-server connections → Didar connection; an admin creates/manages the key. | Non-empty; encrypted/non-autoloaded; never rendered/logged. Do not validate it by a production mutation. |
| Shared Person/Deal owner ID | Yes | Official `POST /api/User/List?apikey=...`; select an active allowed user. | Use the selected response record's `Id`, as confirmed by clinic review; Sandbox proof remains unavailable. |
| Pipeline ID | Yes | Official `POST /api/pipeline/list/0?apikey=...`; selected clinic pipeline is `کال سنتر`. | Must exist in selected account; real ID remains local configuration. |
| Pipeline stage ID | Yes | Same pipeline response; selected stage is `نوبت دهی` under `کال سنتر`. | Must belong to selected pipeline; real ID remains local configuration. |
| Deal field map | Yes | Developer maps verified metadata from `GetCustomfieldList`. | Fixed fields are listed with approved runtime keys in `didar-deal-field-mapping.md`. Release 1 has no service-specific extras; each future extra needs its own active compatible field map. |

The plugin must not use authenticated Didar read APIs to populate booking availability or schedule data. These administrative retrieval operations are configuration verification only.

## Sandbox versus production

| Rule | Requirement |
| --- | --- |
| Sandbox credentials | Use a separate Sandbox/test account and API key for all write tests. |
| Production credentials | Do not use for contract testing or synthetic-person/Deal creation. |
| Configuration isolation | Store Sandbox and production values separately; production activation requires an explicit administrator action after Sandbox sign-off. |
| Evidence | Keep only sanitized test evidence; do not commit secrets, real IDs, or patient data. |

## Secret handling

- API key is a query parameter in Didar URLs. Redact the entire query string from logs, exceptions, metrics, screenshots, and test reports.
- Store the key encrypted in a non-autoloaded WordPress option; encryption key remains outside the repository.
- Browser requests never contain Didar base URL, key, owner/pipeline/stage IDs, or custom-field keys.
- A failed settings validation renders a generic administrator-safe message without echoing secrets.

## Current blockers

No Sandbox account or API key has been provided. Clinic review supplied a selected owner, pipeline `کال سنتر`, stage `نوبت دهی`, and complete fixed-field metadata. Approved fixed Deal-field IDs/keys are documented in `didar-deal-field-mapping.md`; owner/pipeline/stage runtime IDs remain local developer configuration. `Deal.SourceId` is intentionally omitted because it is optional in Didar and not required by this project.
