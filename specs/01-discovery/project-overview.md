# Project Overview

**Status:** Provisional discovery baseline  
**Phase:** 01 — Discovery & Requirements Elicitation  
**Last updated:** 2026-11-25

## Purpose

Develop a custom WordPress plugin for a skin and hair clinic's website. The plugin provides a public online appointment-booking experience and integrates with the clinic's CRM. It is a bespoke, single-site solution, not a distributable general-purpose plugin.

The custom WordPress theme and the plugin are both under project control. The plugin is embedded by shortcode.

## Release 1 outcome

A visitor can submit an appointment booking through a mobile-first, localized guided form. The visitor selects a service, then views availability for that service. The plugin obtains availability from the CRM, rechecks the requested slot at submission, and shows success only after the CRM accepts the request. The CRM remains the operational system for appointments, staff work, reporting, and notifications.

## Scope

### In scope

- One clinic location.
- Public guest booking through a shortcode-rendered general booking form.
- Approximately ten developer-defined services.
- Per-service duration, patient-information, scheduling-availability, and eligibility definitions.
- Required patient data: name, mobile number, numeric age, and gender (`Male` or `Female`).
- Enforced service eligibility, such as facial-hair transplant being restricted to male visitors.
- CRM-provided availability and CRM booking submission.
- Persian, Arabic, and English interface support.
- Persian Jalali calendar; Arabic and English Gregorian calendar.
- Plugin-generated, localized arithmetic CAPTCHA.
- Required acceptance of plugin-provided booking terms.
- Technical incident logging with 30-day retention.
- A restricted WordPress settings page for CRM integration configuration.

### Explicitly out of scope for Release 1

- WordPress user accounts, registration, and sign-in for patients.
- OTP/mobile-number verification.
- Online payments and deposits.
- Patient self-service cancellation or rescheduling.
- Visitor selection of a clinician.
- WordPress appointment management, staff booking, editing, reporting, or service-management screens.
- Patient and internal-staff notifications sent directly by WordPress.
- Local queuing/retrying of booking requests when the CRM is unavailable.

## Operating context

- Existing appointment channels are phone calls, messaging, and walk-ins.
- Clinicians are assigned internally, not by the visitor.
- The clinic's CRM is intended to be the source of truth for availability, appointments, staff workflows, reports, and notifications.
- Expected maximum booking-attempt volume: approximately 1,000 per day.
- Deployment target: shared hosting; plugin/theme files are uploaded manually.
- A server cron job is available.

## Constraints

- WordPress 7+ and PHP 8.0+ are the supplied platform constraints.
- Services are maintained by a developer in code. CRM integration configuration is maintained through a restricted WordPress settings page; clinic staff do not manage it.
- Polylang supplies the active page language to the plugin.
- No legal, regulatory, data-residency, or clinic privacy requirements are currently known beyond required terms acceptance.

## Critical external dependencies

The following are not known and must be resolved before final architecture approval or implementation:

1. CRM product and version.
2. CRM API documentation, authentication, endpoint coverage, rate limits, webhooks, and sandbox/test access.
3. CRM appointment-creation semantics and confirmation/approval lifecycle.
4. Initial service catalog and each service's rules.
5. Final booking terms text.

Until the actual service catalog is available, two non-production service fixtures are documented in `01-discovery/service-catalog.md` to advance validation and workflow specifications.

## Boundary principle

This project may model the CRM as an abstract adapter during preliminary specification. It must not invent CRM capabilities or treat provisional adapter behavior as confirmed integration behavior.
