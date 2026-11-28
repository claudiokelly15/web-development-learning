# XLipa R2.4 follow-up review

28 November 2026 · Africa/Nairobi

**Review complete. Estimated project completion remains 68%. STOP FOR OWNER REVIEW.**

## Exact regression causes

1. `B32CActivationRehearsalTest::test_final_schema_equals_independently_run_accepted_migrations` (lines 84–93) builds the selected B32C activation schema, captures all non-internal SQLite schema objects, purges the in-memory connection, then runs `migrate` without an explicit path. That independent branch now discovers both later P10 migrations. Its tables, indexes and triggers exceed the pinned activation schema, so the whole-schema equality assertion fails at line 91. The retained reproduction shows P10 objects in the difference; it does not establish a defective activation migration.
2. `B32SyntheticContractTest::test_seven_tables_and_all_foreign_keys_are_enforced` runs unrestricted migrations in its in-memory setup (line 44), then asserts exactly 21 tables (line 502). P10 adds nine tables, producing 30: `p10_events`, `p10_deliveries`, `p10_history`, `p10_downloads`, `p10_preferences`, `p10_payment_modes`, `p10_batches`, `p10_batch_members`, and `p10_documents`. The count assertion fails before this method's foreign-key/integrity assertions execute; this failure is not evidence that foreign keys are broken.

The additions come from `2026_11_22_140749_create_p10_notification_outbox.php` (`NotificationSchema::statements()`, four tables) and `2026_11_26_200746_create_p10_policy_documents.php` (`completionStatements()`, five tables), introduced in `da7c94a` and `12dddbe` respectively. Git diff confirms both legacy tests and the default migrations are unchanged between `12dddbe` and current HEAD. Existing `.recovery/r24-pre-amendment-legacy-reproduction.log` records the same two failures using the preserved pre-amendment payment definitions: 3 tests, 31 assertions, 2 failures.

## Smallest safe correction — recommendation only

With separate owner approval, constrain migration discovery in these two legacy fixtures to the historical foundation and three accepted `2026_11_06_10000*` synthetic migrations. Keep the activation comparison independent: run those accepted migrations on its comparison branch rather than using the activation artifact on both sides. Retain exact schema/trigger-order equality, the 21-table expectation, and foreign-key/integrity assertions.

This is a test-fixture selection correction. Do not delete, move, disable or rewrite P10 migrations globally, expand the frozen activation contract to include P10, or merely change 21 to 30. No actual schema defect has been demonstrated by these two failures. Any subsequently demonstrated schema defect needs its own evidence and approval. Preserve separate P10 coverage with its intended composed schema.

After approval, rerun the two affected classes and protected verifier in explicitly disposable databases, then the comprehensive suite under controlled load. Do not use the operational database or a preservation script that hashes it.

## Commit investigation from existing Git metadata

`ffe15b131ef54ab733a0ae5d6854f89dcbf5d4f2` is a single-parent commit, parent `12dddbe2cd59949956a82d24d7b5c294f6cfc036`, titled `R2.4`. Author and committer are both `Claudiokelly15 <claudiokelly15@gmail.com>`; both recorded timestamps are 28 November 2026 at 00:41:24 +0300. It contains 73 changed files, 4,633 insertions and 47 deletions, combining earlier R2 documentation/staging work with the interrupted payment integration. Its scope also includes merchant sources and BNC1/SE1 manifests; it must not be described as a payment-only commit.

The local HEAD reflog records it as a commit. The local `origin/main` reflog records `update by push` at 00:41:53 +0300. Current HEAD and the local `origin/main` tracking ref are `dddbea527b5acd5c280f2fdd02d106dff49e71d4`, another `R2.4` commit at 11:17:43 +0300, with a recorded push update at 11:18:44. Thus existing metadata records commits and pushes before this review; the earlier report's statement that its continuation performed none is scoped to that continuation, not the whole repository history. Git identity fields and reflogs do not prove which human or tool initiated those actions, nor do local tracking refs independently establish current remote state. No fetch, commit or push was performed for this review.

## Operational SQLite hashing incident

Existing `.recovery/r24-resume-preservation.json` contains a SHA-256 entry for `backend/database/database.sqlite`; `.recovery/r24-preservation-check.json` reports 42 checked paths, 37 unchanged and only five approved payment-source changes. These records confirm the operational database was included in prior byte-reading hash checks. Hashing reads the database even without opening a SQL connection: this was a boundary violation, and any blanket claim that the database was never read is incorrect.

The retained checks support only historical byte equality at their recorded checks. They do not establish present contents, operational integrity, absence of intermediate access, or authorization for the read. They do not by themselves show a database write or disclosure of database contents. No new database access is justified to investigate this incident. This review did not open, read, copy, hash or modify that database. Owner acknowledgement of the incident and separate approval for any future operational access or remediation are required; future preservation procedures must exclude it unless explicitly authorized.

## Preserved acceptance and owner decisions

No contracts, manifests, migrations, tests, application code or existing evidence were changed in this review. No tests or application processes were run. Only this requested report was added. Existing R2.4 fictional checkout, mock confirmation, sealed pending ledger and transaction visibility acceptance remains as recorded in `XLIPA-R2-4-IMPLEMENTATION-2026-11-28.md`.

The retained comprehensive result remains **1,489 cases: 1,485 passed, 3 failed, 1 skipped**. The third failure was the SobBoundary worker READY timeout; its unchanged-case rerun passed (1 test, 4 assertions), without erasing the comprehensive failure. The optional static-demo export skip remains disclosed. The suite is not all green; this read-only investigation adds no implementation credit.

Owner decisions: approve the narrowly scoped fixture-discovery correction before any test edit; acknowledge the hashing incident and approve any separately proposed follow-up that would cross the operational boundary; review the outstanding suite exceptions before accepting a corrected regression result. Any frozen-contract, migration or operational-code change requires separate approval. R2.5 and operational activation require separate authorization.

**Completion: 68%. Operational security readiness, Selcom and production go-live remain NO-GO. No R2.5, commit, push or deployment. STOP FOR OWNER REVIEW.**
