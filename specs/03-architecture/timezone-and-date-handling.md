# Timezone and Date Handling

**Status:** Authoritative timezone, instant, calendar-date, and localization contract.
**Last updated:** 2026-12-03

## 1. Authority and validation

The WordPress site's configured timezone is the sole clinic-timezone authority. The plugin obtains it with `wp_timezone()` and `wp_timezone_string()` at each scheduling read/write boundary; it never reads PHP's global default timezone or the operating-system timezone. PHP default timezone may differ from the clinic timezone and must not affect a result.

Scheduling requires `wp_timezone_string()` to be a non-empty, valid IANA timezone identifier accepted by `DateTimeZone` (for example, `America/New_York`; this is an example only, not a clinic setting). The plugin compares the canonical returned identifier with the validated value cached in `mc_scheduling_settings.site_timezone`. That column is an integrity mirror/fingerprint of the WordPress authority, not a second editable setting and not a fallback. It is initialized and updated only from the validated WordPress setting in the controlled procedure below.

WordPress may be configured with only a numeric `gmt_offset`; in that configuration WordPress can synthesize an offset string (such as `+03:30`) and `wp_timezone()` yields a fixed-offset zone rather than an IANA ruleset. Release 1 rejects it for scheduling: do not publish slots, issue holds, accept bookings, or save calendars. Admin shows an actionable error requiring an IANA site timezone. A fixed offset has no historical/future DST rules, so supporting it would make calendar behavior unsafe. Existing slots remain intact and unavailable through the configuration-mismatch gate; this does not rewrite their instants.

At plugin activation, settings save, calendar load/save, public slot read, hold, booking start, cleanup, and Didar formatting, validate that the WordPress setting is present, IANA-valid, and equals the stored mirror. Missing, malformed, fixed-offset, or changed values put scheduling into `timezone_configuration_required`: public availability/booking is unavailable and admin calendar mutations are refused. Diagnostic logs contain the setting state and IDs only, never customer data. The administrator must use the controlled timezone-change workflow; a direct WordPress setting change is detected, not silently adopted.

Each `$wpdb` connection used by plugin scheduling queries must explicitly execute `SET time_zone = '+00:00'` before its first plugin query and verify `SELECT @@session.time_zone` is `+00:00`; failure is a safe internal/configuration error and no scheduling write begins. This removes ambiguity for any SQL conversion or implicit timestamp behavior, although all expiry predicates still use `UTC_TIMESTAMP(6)`. The connection policy does not rely on server or global MySQL timezone configuration.

## 2. Instant and local-value contract

All persisted instants are UTC `DATETIME(6)`: `starts_at_utc`, `ends_at_utc`, hold issue/expiry, commit start/expiry, draft expiry, audit/create/update timestamps, migration records, and tombstone timestamps. `DATETIME` carries no timezone metadata: every SQL/PHP/API boundary explicitly treats these columns as UTC. SQL expiry and recovery continue to use database `UTC_TIMESTAMP(6)`, never local `NOW()`.

`local_date` (Gregorian SQL `DATE`) and `local_start_time` (`TIME`) are derived projections of `starts_at_utc` in the validated WordPress IANA zone. They support the indexed calendar grid and display selection; they are not alternate instants and cannot be independently edited. A local grid input is parsed as a Gregorian local date plus `HH:mm[:ss[.uuuuuu]]`, constructed in the validated site zone, then checked for a unique round trip before its UTC instant is stored:

1. Validate calendar date and time components, including precision, without a permissive parser.
2. Resolve the local wall-clock value against that zone's transition rules. Reject a gap and an ambiguous fold as specified below.
3. Convert the one valid zoned value to UTC; write the UTC `DATETIME(6)` value and derive `local_date`/`local_start_time` by converting that same instant back to site time.
4. Read an instant by parsing its database value explicitly as UTC, convert to site time only for local projection/presentation, and assert the stored local projection matches except during the controlled migration transaction.

Grid configuration is minute-precision: start/end and slot boundaries have seconds and microseconds zero. Database-generated operational timestamps preserve microseconds. A supplied API instant may contain fractional seconds up to six digits; values with more precision are rejected rather than rounded. API machine values for instants use ISO 8601/RFC 3339 UTC with `Z` and up to six fractional digits, e.g. `2030-03-10T15:30:00.000000Z`. Timezone-free date-times are never API instants. Local dates/times are separate typed fields (`YYYY-MM-DD`, `HH:mm`) accompanied by the configured IANA timezone where a client needs context. Display strings are locale formatting, not API values.

Example only: in hypothetical `America/New_York`, a valid local grid value `2030-01-15 09:00` resolves to `2030-01-15T14:00:00.000000Z`; its projections are local date `2030-01-15` and start time `09:00:00`. The example demonstrates conversion, not the clinic timezone.

## 3. DST transitions

This policy applies even if the configured zone currently has no DST.

* **Gap:** a requested local value that does not exist when clocks advance is omitted from generated/public/admin grid positions and cannot be saved or held. It is never normalized forward. The admin calendar identifies the affected local date/time and explains that the site timezone has a DST gap.
* **Fold:** a repeated local value when clocks fall back is also omitted/rejected in Release 1. The current slot identity and UI use local date/time and cannot safely distinguish the two occurrences. The plugin must never choose earlier or later implicitly. Supporting both in a later release requires an explicit offset/fold discriminator in the stable slot identity, API, unique constraint, calendar grid, and UI labels, plus migration/versioning design.

Generation evaluates each candidate independently against timezone transitions, so an otherwise normal 23-hour day has gap candidates omitted and a 25-hour day has repeated candidates omitted. Valid candidates before/after the transition retain their correct UTC offsets.

## 4. WordPress timezone changes

Changing timezone is a data-integrity operation, not ordinary settings editing. It can change projections and calendar membership even though UTC instants do not change. The safe default is **block scheduling on mismatch and require an explicit controlled migration**; it never silently reinterprets data. With no future scheduling data, the administrator may confirm the new valid IANA setting and update the mirror/revisions in a short transaction.

The preview classifies all future rows by state (available, unavailable, held, booking-in-progress, booked, needs-review-locked), expired/non-expired holds, drafts, and the old/new local projections. It shows every changed local date/time, any candidate no longer on the configured grid/horizon, and terminal rows separately. No names/customer data are included. It also states that availability remains WordPress-owned and Didar receives no schedule migration.

Release 1 supports only **preserve UTC instants**: every existing `starts_at_utc`/`ends_at_utc` remains byte-for-byte unchanged and is reprojected into the new site zone; displayed wall-clock time can change. This protects confirmed bookings and locked uncertainty. The distinct alternative, **preserve local wall-clock appointments**, would change UTC instants and can alter the real appointment moment; it is not supported. It requires explicit clinic-owner approval, customer/CRM impact handling, a DST ambiguity policy, and a separately versioned design. It is never inferred from the WordPress setting change.

Controlled UTC-preserving migration preconditions:

1. A valid new IANA WordPress timezone is already configured, the mismatch gate is active, and an authorized administrator reviewed and confirmed the preview.
2. Scheduling is placed in maintenance mode; public reads return unavailable and new admin saves are refused.
3. There are no `booking_in_progress` slots. These must first finish or be recovered to `booked`/`needs_review_locked`; migration never changes their commit lease.
4. All active holds are invalidated (their tokens cease to work), and all drafts are invalidated/deleted because their local grid selections are no longer reliable. The preview makes both consequences explicit.

In one database transaction, lock the scheduling singleton, all affected future slot/revision rows in documented order, invalidate holds, rebuild `local_date` and `local_start_time` from unchanged UTC instants and the new zone, and verify every rebuilt value. Keep `booked` and `needs_review_locked` instants/state immutable; retain them even if their new projection is outside the ordinary current grid. Preserve unavailable rows and available-slot instants rather than creating/deleting/re-timing them. Increment the global scheduling revision and each affected doctor's calendar revision exactly once, update the timezone mirror, and commit. Draft deletion and hold invalidation are within this transaction. Existing calendars with projections no longer matching the ordinary grid are visible to administrators for deliberate later reconfiguration, never auto-normalized.

If any validation/write fails, rollback leaves projections, revisions, holds, and drafts unchanged; the WordPress/mirror mismatch gate remains active, so nothing is published until a retry succeeds or the WordPress setting is restored. The WordPress option itself is outside the database transaction and is not silently changed back. Direct timezone changes follow the same gate and cannot bypass preview/confirmation. This is a controlled migration, not a background job.

## 5. Horizon, midnight, and cleanup

“Today” is the calendar date obtained by converting one captured database UTC instant to the validated WordPress site timezone. The inclusive horizon is `[local today, local today + 29 calendar days]`: exactly 30 local dates, not 720 elapsed UTC hours. Public calendar SQL uses the retained indexed predicate `local_date BETWEEN :today AND :today_plus_29`; it additionally verifies slot instant is future (`starts_at_utc > captured_utc_now`) and the configuration gate is healthy. A slot whose UTC date differs from its local date is selected by its derived `local_date`, as intended.

For one request, capture `UTC_TIMESTAMP(6)` once (under the relevant lock for mutations), derive local today once, and use those values throughout; a request crossing local midnight is therefore internally consistent. A request immediately after midnight uses the next local-date horizon. DST changes alter day length but not the count or inclusivity of local dates.

Past/expiry decisions use UTC instants: holds/commit leases use their UTC expiry and slots/tombstones are eligible for cleanup only when `ends_at_utc <= UTC_TIMESTAMP(6)`. Cleanup never infers pastness from `local_date`, so a future appointment around UTC/local date boundaries is not deleted.

## 6. Jalali, Gregorian, and locale formatting

Timezone conversion, calendar-system conversion, and numeral shaping are separate operations. Database `local_date` is always a Gregorian SQL date in the site timezone. Persian UI uses Jalali with Saturday-first rules; Arabic/English use Gregorian with Monday-first rules; all display uses 24-hour time.

For a Persian date input, first normalize accepted Persian/Latin digits as input characters only, parse a Jalali date with a validated Jalali calendar library, reject invalid month/day and non-leap-year Esfand 30, convert it to one Gregorian site-local date, then apply the local-time/DST resolution above. To display a slot, convert its UTC instant to site-local Gregorian date/time first, convert only that local date to Jalali for Persian display, and apply Persian numeral shaping last. Arabic/English render the local Gregorian date/time under their locale rules. Gregorian parsing likewise validates leap days (for example, February 29 only in a Gregorian leap year). No conversion routine may combine numeral replacement with calendar or timezone arithmetic.

REST machine fields remain Gregorian/ASCII and explicit as defined above; localized UI/admin calendar strings follow the selected locale. Logs use an explicit UTC ISO instant plus, when useful, the validated IANA timezone and Gregorian local projection; they do not use ambiguous localized strings. This preserves a consistent appointment instant across public UI, admin, REST, and diagnostics.

## 7. Didar mapping

Didar appointment title, date, and time are display strings, not authoritative timestamps. For every Deal, derive all three from the exact same slot `starts_at_utc`: explicitly parse it as UTC, convert to the validated WordPress site timezone, obtain local Gregorian date/time, convert the date to Jalali, format date and 24-hour time independently with Persian numerals, then construct the title from those exact formatted components. Thus the title's Jalali date/time and the separate `تاریخ نوبت` / `ساعت نوبت` fields denote one local appointment.

The current mapped Didar fields have no documented timestamp or timezone/offset field. They cannot alone reconstruct the absolute instant or identify the source timezone, particularly after a timezone change; this is an accepted CRM-display limitation, not an invented Didar capability. WordPress UTC slot data remains the authoritative scheduling representation until its normal retention cleanup.

## 8. Verification scenarios

The matrix in [Testing Strategy](../05-quality/testing-strategy.md) defines repeatable Stage 3 tests. They are specification scenarios only until implemented and executed with recorded evidence; this document makes no CI, runtime, or Didar production execution claim.
