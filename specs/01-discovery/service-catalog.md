# Service Catalog Administration

**Status:** Requirements confirmed; initial service data pending
**Last updated:** 2026-12-02

Services are WordPress-administered, not code-defined and not sourced from Didar. Each service requires a stable local identifier, explicit Persian/Arabic/English names (no fallback), active/inactive state, and one or more assigned doctors. It may define allowed gender values, an inclusive whole-year age range, and text-input customer fields, each with a stable key, localized label, and required/optional state. No help text or placeholder is modeled.

Service duration, CRM availability mapping, and per-service slot capacity are not service fields in Release 1: the global scheduling settings apply to all services and doctors. A configured local extra field remains unpublished until a developer maps its stable key to a compatible Didar Deal custom field.

The service editor includes the doctor assignment control. Only active assigned doctors appear after a visitor selects an active service. Initial real service data remains a clinic input; no placeholder service is a launch offering.
