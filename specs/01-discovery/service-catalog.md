# Provisional Service Catalog

**Status:** Non-production fixture catalog  
**Last updated:** 2026-11-26

## Purpose and limitation

The clinic's actual Release 1 service catalog is not available. This file defines two **dummy services only** so that requirements, UI states, validation behavior, and future automated tests can progress without inventing clinic business rules.

Neither service may be presented as a final clinic offering or used for production launch. Each must be replaced by an approved clinic service definition and CRM mapping before implementation acceptance.

## Placeholder definitions

| Field | `dummy_male_only_service` | `dummy_age_16_plus_service` |
| --- | --- | --- |
| Placeholder English label | Dummy Male-Only Service | Dummy 16+ Service |
| Persian / Arabic label | Placeholder; final localized names required | Placeholder; final localized names required |
| Duration | 30 minutes — fixture assumption only | 30 minutes — fixture assumption only |
| Required base fields | Name, E.164 mobile, numeric age, gender | Name, E.164 mobile, numeric age, gender |
| Extra required fields | None — fixture assumption only | None — fixture assumption only |
| Gender eligibility | `Male` only | `Male`, `Female` |
| Age eligibility | No fixture restriction | Age 16 or older |
| CRM mapping | Unavailable; must be supplied later | Unavailable; must be supplied later |
| Availability mapping | Unavailable; must be supplied later | Unavailable; must be supplied later |

## Fixture acceptance behavior

- `dummy_male_only_service` displays only `Male` as an unselected gender option and rejects `Female` server-side.
- `dummy_age_16_plus_service` accepts either allowed gender and rejects numeric ages below 16 server-side.
- Both dummy definitions use the same 30-minute duration only as a replaceable test fixture, not a clinic scheduling decision.

## Replacement checklist

For each real service, replace all placeholder values with:

1. Stable service key.
2. Localized Persian, Arabic, and English names.
3. Clinic-approved duration.
4. Extra required fields.
5. Age/gender eligibility.
6. Explicit CRM service/availability mapping.
