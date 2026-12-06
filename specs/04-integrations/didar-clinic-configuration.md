# Didar Clinic Configuration

**Status:** Selected clinic target and fixed-field mapping documented; restricted production IDs/credentials remain local configuration and runtime behavior remains unverified
**Last reviewed:** 2026-12-06

## Required settings

| Setting | Required | Current review status and how it is obtained | Validation before enablement |
| --- | --- | --- | --- |
| API base URL | Yes | **Reviewed/documented:** Official default is `https://app.didar.me`. | HTTPS URL; production value is restricted local configuration. |
| API key | Yes | **Credential to supply securely:** Didar Settings → external-server connections → Didar connection; an admin creates/supplies the restricted production key into local settings outside the repo. | Non-empty; encrypted/non-autoloaded; never rendered/logged. Do not validate it by a production mutation. |
| Shared Person/Deal owner ID | Yes | **Reviewed target; ID to enter locally:** Clinic review identified the selected owner; the actual production owner UUID/ID must be entered into restricted local WordPress configuration (never committed). | Clinic owner confirms the selected active allowed user; not required for mock-based implementation or tests. |
| Pipeline ID | Yes | **Reviewed target; ID to enter locally:** Clinic review selected pipeline `کال سنتر`; the actual production pipeline ID must be entered into restricted local WordPress configuration (never committed). | Clinic owner confirms it is the selected account pipeline; real ID remains restricted local configuration. |
| Pipeline stage ID | Yes | **Reviewed target; ID to enter locally:** Clinic review selected stage `نوبت دهی` under `کال سنتر`; the actual production stage ID must be entered into restricted local WordPress configuration (never committed). | Clinic owner confirms it belongs to the selected pipeline; real ID remains restricted local configuration. |
| Deal field map | Yes | **Reviewed/documented:** Fixed-field metadata from `GetCustomfieldList` is verified and approved mapping is documented in `didar-deal-field-mapping.md`. Release 1 has no service-specific extras. | Fixed-field mapping is complete; each future post-Release-1 extra needs its own active compatible field map. Production writability/value formats remain unverified. |

The plugin must not use authenticated Didar read APIs to populate booking availability or schedule data. These administrative retrieval operations are configuration verification only.

## Production-only launch policy

| Rule | Requirement |
| --- | --- |
| Didar Sandbox / CRM test account | None exists, no separate CRM testing environment exists, and none will become available. All automated integration tests use `MockDidarAdapter` and controlled HTTP fakes/mocks. |
| Production credentials | Never use them for contract testing, synthetic Person/Deal creation, synthetic lookups, negative cases, or load testing. |
| Production activation | Requires restricted production API key and configuration, valid owner/pipeline/stage IDs, complete required fixed-field mapping, clinic-owner acceptance of the documented unverified runtime risks, and an explicit administrator action to enable integration. |
| Evidence | Keep only sanitized configuration/approval evidence; do not commit secrets, real production credentials/runtime IDs, patient data, or production response bodies. |

## Secret handling

- API key is a query parameter in Didar URLs. Redact the entire query string from logs, exceptions, metrics, screenshots, and test reports.
- Store the key encrypted in a non-autoloaded WordPress option; encryption key remains outside the repository.
- Browser requests never contain Didar base URL, key, owner/pipeline/stage IDs, or custom-field keys.
- A failed settings validation renders a generic administrator-safe message without echoing secrets.

## Configuration status and remaining production launch items

There is one production Didar account only; no Didar Sandbox or separate CRM test account exists.

- **Already reviewed and documented:** Official base URL (`https://app.didar.me`), selected owner, pipeline `کال سنتر`, stage `نوبت دهی`, omission of optional `Deal.SourceId`, and complete Release 1 fixed Deal-field metadata/mapping in `didar-deal-field-mapping.md` (no Release 1 service-specific extras).
- **Production IDs to enter into restricted local configuration:** Actual runtime IDs for the selected owner, pipeline (`کال سنتر`), and stage (`نوبت دهی`) must be entered into restricted local WordPress settings (never committed to the repository).
- **Credentials to supply securely:** The restricted production Didar API key must be securely supplied and stored encrypted in non-autoloaded WordPress configuration (never committed to the repository).
- **Runtime behaviors that remain unverified:** Actual production Deal-field writability, accepted value formats, validation/error response shapes, rate limits, timeout behavior, idempotency, and legacy non-E.164 mobile lookup compatibility.

Mockable implementation (adapter interface, `MockDidarAdapter`, HTTP transport, Person resolution, Deal mapper, booking orchestration, and automated tests) does not wait on production credentials or runtime IDs. Production enablement remains blocked until local configuration/credentials are entered, clinic-owner risk acceptance is recorded, and an administrator explicitly enables the integration.
