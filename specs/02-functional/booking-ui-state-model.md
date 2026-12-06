# Booking UI State Model

**Last updated:** 2026-12-06

| State | Behavior | Transition |
| --- | --- | --- |
| `service_selection` | List active services. | Valid choice → `doctor_selection`. |
| `doctor_selection` | List active doctors assigned to the service. | Choice → `slot_selection`; service/assignment change clears downstream state. |
| `slot_selection` | Render every local grid slot for the selected doctor for today plus 29 dates; unconfigured/unavailable/held/booked/past slots are disabled without exposing their reason. | Slot choice → server creates hold → `details`. |
| `details` | Collect first/last name, E.164 mobile, whole-year age, gender, and label-only configured text fields; enforce eligibility. | Valid data → `terms_captcha`. |
| `terms_captcha` | Require terms and CAPTCHA. | Valid controls → `summary`. |
| `summary` | Show service, doctor, site-timezone date/time; hold countdown is visible. | Submit → `submitting`; terms changes do not require reacceptance. |
| `submitting` | Recheck active hold/slot, acquire commit lease, resolve Person by mobile/create if absent, then create Deal. | Non-empty Deal ID plus local persistence → `booked`; confirmed Deal plus local persistence failure → `booked_needs_review`; worker-handled Person/Deal failure or ambiguous outcome → `retry`; lost hold → `slot_lost`. (If worker dies or commit lease expires without response, recovery moves the slot to `needs_review_locked`.) |
| `booked` | Show “appointment booked.” | New flow/reload resets form. |
| `booked_needs_review` | Show “appointment booked”; internal local state is locked for admin review. | Visitor-facing behavior is identical to `booked`. |
| `slot_lost` | Explain selection is no longer available. | Return to `slot_selection`. |
| `retry` | Explain Deal creation was not confirmed, slot released, and retry requires current availability. | Retry → recheck/selection. |

Service/doctor/date/time changes or explicit in-flow cancel release the hold; hold expiry, assignment/deactivation/global-grid change, and administrative disable invalidate it. A refresh preserves it, while close/crash/network loss leaves it to expire. No CRM availability state exists in the UI.
