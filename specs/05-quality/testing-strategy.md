# Testing Strategy

**Last updated:** 2026-12-06

All concurrency tests run against the supported oldest server (MySQL 5.7 and MariaDB 10.3 CI jobs), InnoDB, two independent connections, real transactions, and a barrier immediately before the documented lock. Test fixtures use future enabled slot `S`, second slot `T`, contexts `A/B`, exact opaque tokens `a1/a2`, and revision 7 unless stated. Assert rows after both transactions commit; do not mock locking with PHP memory.

## Repeatable hold and commit matrix

| Case / initial rows | Ordered operations | Expected rows/outcome; invariant |
| --- | --- | --- |
| H1: S available | A and B simultaneously acquire S; release barrier together. | Exactly one `slot_holds(S, winner)`; loser `slot_unavailable`; S effective held. Capacity-one / one hold. |
| H2: S,T available | Two simultaneous acquire requests from A, one for S and one T. | Context serialization leaves exactly one A hold (the request committing last); no duplicate context row/hold. One context only. |
| H3: replacement success — A holds S, T available, and no context holds T | A replaces S→T in one transaction. | Exactly one hold row exists for A, at T; its token hash and expiry are newly set; S is available; T is held; `PRIMARY KEY(slot_id)` and `UNIQUE(context_hash)` remain satisfied. |
| H3a: replacement failure — A holds S; T is unavailable or validly held by B | A attempts S→T. | Fail/rollback. A still has its original S row with unchanged token hash and expiry; no A hold row was inserted or deleted; B's T row/state is unchanged. |
| H3b: concurrent replacement — A holds S, B holds T, U is available | On independent database connections, synchronize A:S→U and B:T→U immediately before the documented lock sequence. | At most one replacement succeeds. The loser retains its original valid hold; each context has at most one hold, each slot at most one hold, and no partial replacement exists. |
| H3c: expired previous hold — A's hold on S is expired by database UTC; T is available | A requests T. | Expired S row does not block; it is removed under the documented locks, A gets one new T hold, and A's context pointer is T. |
| H4: S has A hold expiring at database now | B acquire begins while expiry cleanup begins. | Whichever locks first removes/observes expired A row; B succeeds once. No expired row blocks. |
| H5: S has valid A hold | Cleanup runs concurrently with B acquire. | Cleanup does not delete valid row; B loses. |
| H6: stale release after replacement — A replaces S with T and receives new token a2 | Send release with old slot S and old token a1. | `DELETE` affects zero rows; A's new T hold with a2 remains. Stale release safety. |
| H7: S held by A | Admin disables S in invalidation transaction. | Hold/context pointer removed; S unavailable; A submit is lost. |
| H8: A holds S; global grid revision changes | Apply global transaction. | A hold removed; current schedule and every affected calendar revision incremented; public S disabled/reset per booked-day rule. |
| H9: A hold expires in one second | Begin booking before expiry, commit start-booking transaction, then wait past expiry. | S `booking_in_progress`, hold deleted; B cannot acquire. |
| H10: Didar lasts >10 minutes after H9 | Advance clock past hold and commit expiry without worker outcome. | Public never acquires; recovery changes S to `needs_review_locked`, not available. |
| F1: S held A, confirmed Deal | Start commit, mock confirmed ID, finalize matching commit token. | S `booked`, no hold/commit token; visitor booked. |
| F2: confirmed Deal then final DB update unavailable | Start commit, simulate DB outage after Deal; run recovery after 120 seconds. | S becomes `needs_review_locked`; visitor success; admin cannot reopen. |
| F3: S needs_review_locked | Attempt admin enable/delete/release. | Rejected/no change; only incident finalize to booked/unavailable succeeds. |
| F4: A and duplicate submit concurrently on same hold | Both enter start booking barrier. | One turns S in-progress; other gets hold expired/unavailable and performs no Didar HTTP. |
| F5: Worker dies after start booking | Kill connection/process after commit, before HTTP; advance 120 seconds, run recovery twice. | First makes needs-review; second no-op. No availability release; idempotent recovery. |

## Calendar version and draft matrix

| Case / initial rows | Ordered operations | Expected rows/outcome; invariant |
| --- | --- | --- |
| C1: doctor D revision 7 | Admin X and Y load 7; X saves complete grid; Y saves base 7. | X commits revision 8; Y gets 409/no slot write. No stale overwrite. |
| C2: same admin, tabs X/Y base 7 | Both save different selections concurrently. | One commits revision 8; other 409; no partial grid. |
| C3: background save base 7 after a revision-8 save | Deliver late request. | 409 and exact revision-8 rows untouched. |
| C4: editor base global revision 3/D 7 | Admin changes global grid to global 4 and D 8; editor saves old bases. | Editor gets 409; holds affected by global change invalidated. |
| C5: editor D7 | Remove selected service-doctor assignment, increment D revision; old save arrives. | 409; public eligibility/holds reflect removal. |
| C6: draft base D7 | Another admin saves D8; owner saves draft. | 409; draft remains private/stale for rebase/discard. |
| C7: base D7, desired set identical | Save. | 200 with revision 7; no timestamp/config mutation beyond response read. |
| D1: owner/tab creates draft then refreshes | Reopen with same authenticated owner and tab secret before 7 days. | Same draft/selection returned; public slots unchanged. |
| D2: dirty draft navigation | Choose discard, then choose preserve in separate run. | First deletes only matching draft; second retains it; neither changes slots. |
| D3: same user two tab nonces | Edit both. | Two distinct rows, no cross-tab overwrite; stale same-tab `draft_revision` write gets 409. |
| D4: two administrators same D | Read each other's draft ID/token then request load. | Authorization returns not found/forbidden; neither draft appears in public/admin calendar load. |
| D5: expired draft | Set expiry before DB now; run cleanup twice. | Row deleted; resume creates fresh draft from saved calendar; no slot change. |

## Additional behavior and retention tests

1. Assert an API slot list covers today+29 in site timezone, returns all non-selectable reasons as only disabled, and never exposes context/token/draft fields.
2. Assert deactivation, assignment removal, explicit cancel, date/service/doctor changes, and plugin reactivation apply the specified exact-token invalidation/revalidation behavior.
3. Assert bounded cleanup racing booking does not delete valid hold/future booked/unavailable/needs-review rows; past holds/slots/tombstones delete only after `ends_at_utc`; schema revisions remain.
4. Assert confirmed normal booking leaves no customer, mobile, Didar response, Deal ID, or permanent booking-history row. Retain only permitted encrypted failure-log mobile for 30 days.
5. Retain existing integration tests: Person lookup no/one/multiple/failure, response ID checks, Deal mapping, 15-second timeouts, worker-handled failure/ambiguity commit-lease release with no automatic replay vs. interrupted/expired commit recovery to `needs_review_locked`, localization (`FR-024`), CAPTCHA, authorization, encrypted settings, and redacted logs.

No Didar Sandbox or separate CRM test account/environment exists. Automated CRM integration tests use `MockDidarAdapter`, HTTP transport tests use controlled HTTP fakes/mocks, and neither proves Didar production runtime behavior. Synthetic production Person/Deal creation, lookups, negative cases, and load tests are prohibited; remaining runtime uncertainty is an explicit clinic-owner launch risk.

## Stage 3 timezone and date matrix

The following are repeatable specification tests for the authoritative [timezone/date contract](../03-architecture/timezone-and-date-handling.md). They are not claims that CI, runtime, or Didar production tests have been executed. Use a transition-bearing fixture zone such as `America/New_York` only as a test fixture; it is not a clinic configuration. For deterministic cases, freeze database `UTC_TIMESTAMP(6)`/the test clock and configure the WordPress timezone explicitly.

| ID | Fixture and operation | Expected assertion |
| --- | --- | --- |
| TZ-01 | Persist `2030-01-15T14:00:00.123456Z` in every representative instant column; retrieve through SQL/PHP/API. | Exact UTC instant and six-digit microseconds round-trip; no PHP/global/session timezone changes it. |
| TZ-02 | Set PHP default timezone and OS/container timezone to a value different from WordPress `America/New_York`; create/read a local slot. | Slot conversion/projection follows WordPress only. |
| TZ-03 | Start a plugin database connection with non-UTC session timezone. | Plugin sets and verifies `@@session.time_zone = '+00:00'` before scheduling query; failure safely prevents a write. |
| TZ-04 | Configure WordPress with valid IANA zone. | Scheduling proceeds and mirror equals the validated `wp_timezone_string()` value. |
| TZ-05 | Configure missing/malformed WordPress timezone. | Public availability/holds/bookings and admin calendar writes are refused with configuration-required state; no instant changes. |
| TZ-06 | Configure WordPress only with fixed `gmt_offset` (including its synthesized offset timezone string). | Scheduling is refused with IANA remediation; existing rows are untouched. |
| TZ-07 | Freeze instant just before site-local midnight, then just after midnight. | Each request captures one UTC now/local today; horizon is respectively `[today,today+29]` with no mixed-date result. |
| TZ-08 | With local today `2030-01-15`, query/select dates Jan 15 through Feb 13 and Feb 14. | Jan 15 and Feb 13 are included; Feb 14 is absent: 30 local dates, not 720 hours. |
| TZ-09 | Use a slot whose UTC date differs from its site-local date. | Indexed `local_date` selects it for the correct local calendar date; instant remains UTC. |
| TZ-10 | Attempt a known spring-forward nonexistent local time (for fixture zone, `2030-03-10 02:30`). | Grid omits it; save/hold rejects it; no normalization to 03:30 occurs and admin receives DST-gap indication. |
| TZ-11 | Attempt a known fall-back repeated local time (fixture, `2030-11-03 01:30`). | Grid omits it; save/hold rejects it; neither earlier nor later instant is silently selected. |
| TZ-12 | Generate all grid candidates on the fixture spring transition date. | Exactly the valid candidates remain on the 23-hour local date; UTC offsets either side are correct. |
| TZ-13 | Generate all grid candidates on the fixture autumn transition date. | Repeated candidates are omitted on the 25-hour local date; other candidates map correctly. |
| TZ-14 | Parse valid and invalid Jalali leap-year dates, including Esfand 30; parse Gregorian Feb 29 in leap/non-leap years. | Valid dates convert; invalid calendar dates reject before timezone conversion. |
| TZ-15 | Jalali input → Gregorian site-local date/time → unique UTC instant → local conversion → Jalali display. | Original valid Jalali date/time returns unchanged in presentation; numeral shaping is independent. |
| TZ-16 | Format a UTC slot in all UI/admin/REST/log paths without a timezone migration. | `starts_at_utc` is unchanged; REST instant has `Z`; local/Jalali strings are display only. |
| TZ-17 | Change WordPress timezone when no future slots, holds, terminal rows, or drafts exist; run confirmed migration. | Mirror and scheduling revision update atomically; no UTC instant is changed. |
| TZ-18 | Change timezone with future available/unavailable slots. | Direct mismatch gates scheduling; preview lists projection changes; confirmed UTC-preserving migration rebuilds local columns, preserves instants/states, invalidates holds if any, and increments global/affected doctor revisions once. |
| TZ-19 | Change timezone with active holds. | Preview warns; migration invalidates exact holds in its transaction; old tokens cannot book afterwards. |
| TZ-20 | Attempt migration with `booking_in_progress` slot. | Migration is blocked until worker finalization/recovery; no commit lease is modified. |
| TZ-21 | Change timezone with future booked slots and with `needs_review_locked` slots. | Preview separates both; migration preserves UTC instants and terminal states even outside new grid; no reopening/deletion. |
| TZ-22 | Change timezone with calendar drafts. | Preview warns and confirmed migration deletes/invalidates drafts in the same transaction; drafts never publish. |
| TZ-23 | Inject validation/write failure during controlled migration. | Transaction rolls back slots, projections, revisions, holds, and drafts; WordPress/mirror mismatch gate remains active; no halfway publication. |
| TZ-24 | Build a Didar Deal for one slot and inspect title, appointment-date, and appointment-time fields. | All derive from the same UTC instant converted to WordPress site timezone; date is Jalali Persian numerals, time is independent 24-hour Persian numerals; no claim of Didar timestamp/zone storage. |
| TZ-25 | Inspect every API response carrying an instant, including hold expiry. | Each machine instant has explicit `Z`/offset; no timezone-free timestamp is emitted. |
| TZ-26 | Run expiry/past cleanup around a UTC/local-date mismatch and local midnight. | Only UTC expiry/`ends_at_utc` predicates remove rows; a future local appointment is never deleted based on `local_date`. |
