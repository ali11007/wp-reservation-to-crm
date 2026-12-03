# Booking Rules

**Last updated:** 2026-12-02

1. The service-to-doctor relationship is many-to-many and administered from the service editor.
2. A doctor slot is shared across that doctor’s services, has capacity one, and is locally owned by WordPress.
3. Slots are enabled manually in a per-doctor Jalali calendar grid formed from global 24-hour `HH:mm` start/end times and a 30–90 minute duration in 15-minute increments. End must be later than start and span divisible exactly by duration. Only today plus the next 29 dates may be configured/booked.
4. The WordPress site timezone governs grid boundaries, holds, horizon, and displayed appointment time. Public UI renders every in-horizon grid time, with nonselectable state disabled; it does not reveal whether another visitor holds or booked it. Beyond-horizon dates are absent.
5. Slot selection creates a server-side hold for ten minutes. One hold per browser/form context survives refresh. Explicit selection change/cancel releases it; tab close/crash/network loss expires it; deactivation/administrator disabling/global grid changes invalidate it.
6. A held/available slot is always rechecked server-side before Deal creation.
7. Successful Didar Deal creation makes the slot unavailable. WordPress retains no customer/booking record; past slots/statuses/holds/tombstones are removed after slot end time.
8. A failed or ambiguous Didar operation releases the slot. This permits retry but may duplicate a Deal if Didar completed an unobserved request; no automatic replay is permitted unless a verified idempotency mechanism changes this rule.
9. Global grid setting changes warn administrators. On days with any booked slot, remaining unbooked slots become unavailable. Future days with no booked slots are cleared for reconfiguration; booked slots remain unchanged.
10. Doctors and services may be deleted/deactivated despite future bookings, with administrator impact warning and customer-notification responsibility. Deletion keeps only immutable deleted-name/booked-slot tombstones until scheduled-time cleanup.
11. Terms are plain-text administrator settings per locale; terms/CAPTCHA are local controls. The form uses first/last name, E.164 mobile, whole-year age, gender, and configured label-only text fields. Customer/booking data is duplicated into mapped Deal custom fields; age uses Latin digits and gender is Persian `مرد`/`زن`.
12. The Didar sequence is E.164 mobile lookup → for Iranian zero result only, local `09xxxxxxxxx` lookup → reuse exactly one Person or create one → require non-empty Person `Response.Id` → create Deal → require non-empty Deal `Response.Id`. Multiple lookup results/failure/unknown outcome stop the sequence and release the slot. A duplicate-mobile create race permits one fresh lookup/reuse, never a Deal replay. The Deal title is `رزرو نوبت — {first name} {last name} — {Persian service} — {Jalali Persian-numeral YYYY/MM/DD HH:mm}`; date/time are separate Deal `TextBox` fields, service/doctor IDs are immutable UUIDs, and optional `SourceId` is omitted.
13. One normalized mobile may book multiple future appointments. The administrator calendar distinguishes holds without customer data; the public UI shows all unavailable states only as disabled.
14. A service-specific local text field is public only after a developer maps its stable key to a compatible non-deleted optional Deal `TextBox` field. The fixed customer/booking fields must also be mapped before booking enables. Integration settings cannot save/enable without base URL, API key, owner, pipeline, and stage IDs; incomplete/disabled integration shows a localized unavailable message instead of the form.
15. Calendar selections are draft-only until Save. Navigation warns before discard, and public availability reads only the last saved calendar state.
16. If Deal creation is confirmed but WordPress cannot persist the booked state, retain a needs-review lock, show visitor success, and allow an administrator only to finalize booked/unavailable, never reopen it.
17. Local slot/hold data uses dedicated tables with database-level atomic constraints. Concurrent admin saves reject stale conflicts and require reload.
