# Plugin Structure

**Last updated:** 2026-12-02

```text
src/
├── Admin/          # manage_options doctor, service, assignment, terms, settings, slot-calendar screens
├── Booking/        # custom-table slots, holds, tombstones, validation, domain DTOs
├── Captcha/        # local challenge lifecycle
├── Didar/          # Person lookup/create, Deal-create adapter, verified mapping only
├── Http/           # public REST and admin request boundaries
├── Logging/         # redacted incident logs
└── Support/         # configuration, localization, security and transaction utilities
assets/src/          # React public booking UI and admin calendar UI
```

CRM adapter details remain isolated from UI and local scheduling. No frontend artifact contains Didar credentials.
