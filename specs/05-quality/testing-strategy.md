# Testing Strategy

**Last updated:** 2026-12-03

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
5. Retain existing integration tests: Person lookup no/one/multiple/failure, response ID checks, Deal mapping, 15-second timeouts, no automatic replay, localization, CAPTCHA, authorization, encrypted settings, and redacted logs.

Sandbox contract tests remain blocked by verified Didar credentials/runtime IDs and must be recorded in `04-integrations/didar-sandbox-test-report.md`; mocks do not prove Didar support.
