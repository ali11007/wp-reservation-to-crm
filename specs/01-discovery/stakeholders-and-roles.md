# Stakeholders and Roles

**Status:** Provisional discovery baseline  
**Last updated:** 2026-11-25

| Role | Responsibilities and interaction with the solution |
| --- | --- |
| Visitor / patient | Uses the public booking form as a guest; provides required patient information; completes CAPTCHA and accepts terms. |
| Clinic staff | Continue working in the CRM and existing channels. They assign clinicians internally and do not operate a WordPress appointment interface in Release 1. |
| Clinician / specialist | Is assigned internally by the clinic; is not selected by the visitor in the public form. |
| CRM | Intended system of record for availability, appointments, staff workflows, reports, and patient/internal notifications. Exact capabilities are unverified. |
| Developer / site maintainer | Maintains code-defined service settings and the custom theme/plugin code. Configures CRM integration through a restricted WordPress settings page. Will obtain CRM documentation, credentials, and test access. |
| WordPress plugin | Hosts the public form, validates local input/eligibility/CAPTCHA/terms, communicates with the CRM, and records technical incidents. It is not a parallel appointment-management system. |

## Authority boundaries

- Clinic staff do not manage services, appointments, or reports in WordPress for Release 1. CRM integration settings are restricted to authorized administrators/developers.
- The developer owns code-defined service and integration configuration changes.
- The CRM is expected to own operational appointment data, but the exact API contract is not confirmed.
