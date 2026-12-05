# XLipa R2.5 implementation and final acceptance — technical PASS

Final evidence recovery and acceptance review completed on **5 December 2026 (Africa/Nairobi)**. **R2.5 implementation and technical acceptance requirements PASS. STOP FOR OWNER REVIEW.** Formal owner acceptance remains the owner's decision. No R2.6 work is included.

This report supersedes the presentation findings and withheld technical PASS in the earlier report. That report remains unchanged at `.recovery/r25-pre-correction-owner-report.md`. The existing presentation corrections and verification were completed before this resumed review; this review changed no application code.

## Implementation accepted within the fictional staging boundary

R2.5 demonstrates independently authenticated fictional settlement, exact integer TZS balances, withdrawal reservation, approved destination and payload binding, durable fictional provider dispatch, callback evidence, independent success/failure reconciliation, idempotent receipts, unknown-outcome quarantine, merchant Wallet/History/Detail and independently scoped read-only Chief oversight. Operational financial services remain disabled.

The corrected staging presentation adapter validates the existing lifecycle authority and reads sealed settlement evidence against the exact merchant, source journal, payment reference and amount. History and Detail distinguish verified settlement from confirmed payment, pending accounting, failed payment and unresolved outcomes. Detail reports the verified transaction settlement and journal without inventing transaction-specific withdrawable funds: reservations and payouts belong to the merchant pool. Wallet and Chief oversight show that authoritative pooled position.

History now has spaced, scoped column headings, readable amounts and a labelled, keyboard-scrollable region on narrow screens. Detail uses readable labels and EAT timestamps, with exact raw audit values in an expandable section. These corrections repair presentation without changing the ledger or assigning pooled withdrawals to individual transactions.

## Final comprehensive regression recovered — no rerun

The pending original run completed successfully on 4 December. Its preserved log, JUnit and exit file agree:

| Check | Result |
| --- | --- |
| Comprehensive result | **1,498 tests / 23,588 assertions; exit 0** |
| Unit suite | 116 tests / 537 assertions |
| Feature suite | 1,382 tests / 23,051 assertions |
| Failures / errors / skips | **0 / 0 / 0** |
| Exclusions | **None from the configured Unit and Feature suites** |
| Runtime | PHP 8.5.13; PHPUnit 12.5.38; 18 minutes 29.162 seconds |

Evidence: `.recovery/r25-correction-final-comprehensive.log`, `.xml` and `-exit.txt`. The JUnit contains 1,498 test cases and no failure, error or skipped nodes. All **49 configured test classes** are represented, including the inherited compatibility class (51 tests / 1,172 assertions). The optional offline export test executed (1 / 294); it was not skipped. Presentation coverage is 8 / 369 within the comprehensive result and also passed the focused run. These overlapping results are not additive.

The unchanged `phpunit.xml` includes both complete test directories without exclusion configuration and selects `tests/bootstrap-isolated.php`. That bootstrap uses public synthetic values and in-memory SQLite without loading a working environment file. Preserved export fixtures and the final export-path record remain available. No regression rerun was necessary.

## Preserved final acceptance evidence

All paths below are under `.recovery/`.

| Check | Result | Evidence |
| --- | --- | --- |
| Protected verification | Exit 0; 29 frozen pins, 3 manifest digests, 4 INT-05 pins, 4 isolation guards; 294 PHP syntax checks; 15 non-mutating Pint checks; 33 / 971 and 546 / 4,910; isolation and source preservation PASS | `r25-correction-final-protected.log`, `-exit.txt` |
| Ordinary onboarding HTTP | 57 checks; exit 0 | `r25-correction-final-onboarding-http.log`, `-exit.txt` |
| Ordinary payments HTTP | 43 checks; exit 0 | `r25-correction-final-payments-http.log`, `-exit.txt` |
| Funds before restart | 24 PASS checks; exit 0 | `r25-correction-final-funds-before-restart.log`, `-exit.txt` |
| Owned process restart | PID 572 replaced by 2460; ownership verified; same generation retained | `r25-correction-final-process-restart.json`, `r25-correction-final-restart-health.json` |
| Funds after restart | 13 PASS checks; exit 0; exact settlement journal retained across History/Detail and Wallet/Chief consistency confirmed | `r25-correction-final-funds-after-restart.log`, `-exit.txt`, `r25-correction-final-financial-position.json` |
| Responsive browser and clean capture | Both exit 0; four pages at 390×844, 768×1024 and 1440×1000; 12/12 viewport checks per run | `r25-correction-final-responsive-browser.log`, `r25-correction-final-browser-clean-capture.log`, corresponding exit files; `r25-browser-1796406484190/` and `r25-browser-1796406663748/` |

Final signed generation: `run-945a80c6a22fb0dec55bfe3cbb99669c`. Readiness evidence confirms ordinary `cli-server`, not console/testing, accepted schema ready and operational finance denied. The generation was subsequently stopped and retired through the approved script; stores and evidence were retained (`r25-correction-final-stop.log`). No server restart was needed during this review.

Provider acceptance survived restart byte-for-byte; repeated dispatch did not redispatch the claimed payout. Independent reconciliation completed one payout and a separately admitted repeat returned the same receipt. Failure reconciliation released funds; an unresolved outcome retained its reservation. Signed command binding, replay denial, tenant isolation and revocation checks passed.

**Final conservation: TZS 12,500 settled = 8,500 simulated available + 1,500 quarantined/reserved + 2,500 completed fictional payout.** Pending obligation and operational available balance are both TZS 0; reconciliation is balanced. History and Detail retain the exact verified source settlement while Wallet and Chief show the resulting pool.

Browser evidence retains loaded styles, no broken images or document-level horizontal overflow, labelled visible controls and bounded keyboard checks. Narrow History uses intentional contained scrolling, with keyboard scrolling verified; desktop columns fit. History links open the exact transaction and Detail links return to Wallet. Missing, null and foreign login Origins returned 403. Browser checks and screenshots remain preserved; these bounded results do not claim screen-reader certification or production acceptance.

## Integrity, completion estimate and boundary

All **9/9** recorded final application/test/harness hashes in `r25-correction-final-source-hashes.json` match current files. All **8/8** earlier accepted evidence hashes in `r25-correction-preserved-accepted-evidence.json` match, including earlier comprehensive, protected, financial and restart evidence. Both approved script hashes match `r25-authorized-script-hashes.json`: `staging.ps1` and `verify-isolated.ps1` are unchanged. Prior HTTP/browser evidence, diagnostics and quarantined evidence remain retained. A new recovery verification record captures these checks and SHA-256 hashes of final evidence and both final browser captures: `r25-final-acceptance-recovery-verification-2026-12-05.json`.

Source HEAD on resumption was `bd1eca8f099099b5de1ca69aa86fa23e61e88d88`, which already contained the presentation corrections; the older review referenced `02bd7903f4c21a61f60e36e9c43d90da3647695d`. The worktree was clean at resumption. This review performed no commit, push, fetch, reset, deployment, Selcom activation, operational database access or operational credential access. Only this report and the recovery verification record were written.

**Accepted core completion remains approximately 68% until owner acceptance.** With all final R2.5 technical requirements now passing, the recommended revised planning estimate is **approximately 70%**, subject to owner approval. This two-point increase is engineering judgment for the verified fictional settlement/withdrawal integration and corrected presentation; no weighted denominator has been agreed. It does not measure operational activation or production readiness. Operational services and Selcom remain disabled.

**R2.5 technical acceptance: PASS. COMPLETE AND STOP FOR OWNER REVIEW.**
