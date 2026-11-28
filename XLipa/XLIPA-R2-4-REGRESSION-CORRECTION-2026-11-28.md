# XLipa R2.4 approved regression correction

28 November 2026 · Africa/Nairobi

Owner-approved scope: correct only migration selection in `B32CActivationRehearsalTest` and `B32SyntheticContractTest`. Overall core completion remains approximately **68%**; this correction adds no implementation milestone credit.

## Changes

Each formerly unrestricted fixture migration call now receives explicit real paths discovered only from `0001_*.php`, `2026_11_06_00000*.php`, and `2026_11_06_10000*.php`: the historical foundation and three accepted synthetic migrations. The activation comparison still independently runs those original migrations against the selected activation artifact. Exact schema equality, trigger order, 21-table expectation, foreign-key and integrity checks are unchanged. No assertion was weakened, skipped or removed in either class.

No production migration, schema, frozen contract, activation manifest, payment service or accepted R2.3/R2.4 implementation was changed. P10 tests remain unchanged, including direct application of both P10 migrations to an in-memory database and composed notification/document schema coverage. The source patch is retained at `.recovery/r24-correction-source.patch`.

## Verification

Verification uses the existing isolated bootstrap, memory SQLite and owned disposable test stores. Runs are sequential, with transport functions disabled and `PAO_DISABLE=true` limited to the verification process environment. The approved files passed Pint; `git diff --check` passed. No dependencies were installed or updated.

| Run | Result | Evidence |
| --- | --- | --- |
| Both affected classes | PASS: 69 tests, 1,038 assertions; no failures or skips | `.recovery/r24-correction-affected.log` |
| Protected verifier | PASS: 29 frozen pins, 3 manifest digests, 4 INT-05 pins, 4 isolation guards; 282 syntax checks; 15 non-mutating formatting checks; 33 functional tests / 971 assertions; 546 bounded regressions / 4,910 assertions; source preservation; exit 0 | `.recovery/r24-correction-protected.log` |
| Comprehensive regression | Completed: 1,488 cases, 1,487 passed, 0 failed, 0 errors, 1 skipped; 22,903 assertions; exit 0. One additional operational-database case excluded before execution | `.recovery/r24-correction-comprehensive.log`, `.recovery/r24-correction-comprehensive.xml`, `.recovery/r24-correction-summary.json` |

Counts are separate runs and must not be summed as unique coverage. The first protected-verifier launch was blocked by PowerShell's script execution policy before the verifier ran; the completed invocation used process-only `-ExecutionPolicy Bypass`, without changing machine policy.

The comprehensive invocation explicitly filters out only `PhaseTwoFoundationTest::test_existing_sqlite_foundation_can_be_read_without_schema_changes`. That existing case calls `hash_file` twice and opens `backend/database/database.sqlite` through read-only SQLite. Executing it would violate the owner's explicit prohibition. Its assertions and source were not edited. This is a security exclusion, not a passing test or a PHPUnit skip; no claim of an entirely executed, fully green repository suite is permitted. The optional static-demo export may separately report a PHPUnit skip when its owned destination is absent.

## Acknowledged operational boundary violation

The owner has acknowledged the prior operational SQLite hashing as a boundary violation. Existing preservation records establish prior hashing. Additionally, the retained `.recovery/r24-comprehensive-final.log` records the above operational-database test as passed; its unchanged source establishes that the prior run also opened the database read-only and enumerated its tables. This expands the prior hashing-only account. It does not establish a database write or disclosure of contents. Historical matching hashes do not establish present integrity or authorize another read.

No operational database access, read, copy, hash or modification was performed in this correction. Verification deliberately excludes that case; preservation checks cover source files, not the operational database. Any future operational database access requires separate owner authorization. Any proposal to replace that legacy operational test with a disposable fixture also requires approval outside this two-class correction.

## Git evidence and next milestone

The prior follow-up report and its existing metadata evidence remain preserved. Commit `ffe15b131ef54ab733a0ae5d6854f89dcbf5d4f2`, its recorded identity/timestamps, its parent, and the local reflog push records remain as documented. Recorded author/committer identity and reflogs do not identify which human or tool initiated the commits or pushes; that attribution remains unresolved. No commits, pushes, pulls, fetches, resets or destructive Git operations were performed during this correction.

After owner review, the recommended next decision is whether to authorize replacement of the legacy operational-database test with disposable coverage and provision the optional owned static-demo export, so all tests can run within the approved boundary. R2.5 is a separate milestone requiring its own approved scope and acceptance criteria; it has not begun. Existing fictional integration evidence is preserved. Selcom activation, operational security readiness and production go-live remain **NO-GO**.

The comprehensive run used one sequential PHPUnit runner with no concurrent verification suite and took approximately 34 minutes 43 seconds. All eight SobBoundary process-termination datasets passed; the earlier timeout did not recur. Both corrected classes passed within the comprehensive run as well as independently. Unchanged P10 coverage passed: 4 tests / 260 assertions, including both migration artifacts and composed notification/document behavior. The single skip remains `SafeBrowserDemoExportTest::test_export_safe_browser_demo`, whose owned export destination was not supplied. The explicitly excluded operational-database test is not included in the 1,488 cases or the one skip. The invocation used `--filter '^(?!.*test_existing_sqlite_foundation_can_be_read_without_schema_changes)'`, the existing isolated bootstrap and JUnit output. Debug diagnostics include suppressed missing-file warnings for the deliberately absent synthetic environment file; no working environment file was loaded. A tool connection timeout did not terminate the test process or cause a rerun; the original invocation completed with exit 0.

Final Git diff inspection and `git diff --check` confirm only the two authorized test files differ among tracked sources: four inserted lines, two replaced lines. The prior follow-up report is retained, and this report and ignored diagnostic evidence are the other review artifacts. This scoped verification passed with the disclosed skip and exclusion; the entire repository suite is **not fully green** because not every case was executed successfully within the authorized boundary.

Required owner decisions are acceptance of this narrow correction and whether to authorize the separately scoped verification-boundary cleanup and optional export verification described above. No additional implementation approval is inferred. Overall core completion remains approximately **68%**. No R2.5, Selcom activation, commit, push or deployment was performed.

**STOP FOR OWNER REVIEW.**
