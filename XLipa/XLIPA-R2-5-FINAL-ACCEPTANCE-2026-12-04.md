# XLipa R2.5 verification — owner review, FINAL PASS withheld

Verification completed on 4 December 2026 (Africa/Nairobi). Accepted core completion remains **68%**, pending resolution and owner acceptance of the presentation findings below. No R2.6 work is included.

The existing implementation demonstrates independently authenticated fictional settlement, exact integer TZS balances, withdrawal reservation, approved destination and payload binding, durable fictional provider dispatch, callback evidence, independent success/failure reconciliation, idempotent receipts, unknown-outcome quarantine, merchant wallet/history/detail and independently scoped read-only Chief oversight. Operational financial services remain disabled.

## Recovered final-source results

| Check | Result | Preserved evidence under `.recovery/` |
| --- | --- | --- |
| Unfiltered comprehensive regression | Exit 0; 1,490 tests, 23,219 assertions; zero failures, errors or skips | `r25-route-fixed-comprehensive.log`, `.xml`, `-exit.txt` |
| Protected verifier | Exit 0; 29 frozen pins, 3 manifest digests, 4 INT-05 pins, 4 isolation guards; 292 PHP syntax checks; 15 non-mutating Pint checks; 33 tests / 971 assertions and 546 tests / 4,910 assertions; isolation and source preservation passed | `r25-route-fixed-protected.log`, `-exit.txt` |
| Named-route registration | Exit 0; 1 test / 11 assertions; provider refreshes name/action lookups after boot-time registration | `r25-route-name-after-fix.log`, `.xml` |
| Original final-generation HTTP | Exit 0; onboarding 57 checks, payments 43 checks, funds 20 pre-restart checks; wallet HTML 200 | `r25-route-fixed-onboarding-http.log`, `r25-route-fixed-payments-http.log`, `r25-route-fixed-funds-before-restart.log`, `r25-route-fixed-wallet-html-preflight.log` |

Counts from separate runs are overlapping coverage and must not be added as unique tests. The eight settlement/withdrawal regression tests passed 372 assertions in the comprehensive run.

## Fresh final-source HTTP and restart acceptance

The prior process was absent at recovery. Its generation and all financial evidence were retained, then retired through the unchanged approved staging script. Checkpoint hashes matched for the recorded application and test files; the browser harness hash differed. No source was reverted. Fresh signed generation: `run-157c97414d5c652eb62ae9c091d5f1bd`.

| Check | Result | Evidence under `.recovery/` |
| --- | --- | --- |
| Ordinary onboarding HTTP | 57 checks; exit 0 | `r25-owner-review-onboarding.log`, `-exit.txt` |
| Ordinary payment HTTP | 43 checks; exit 0 | `r25-owner-review-payments.log`, `-exit.txt` |
| Ordinary funds HTTP before restart | 20 checks; exit 0 | `r25-owner-review-funds-before-restart.log`, `-exit.txt` |
| Owned process restart | Same generation; PID 22104 replaced by 8776 after executable, command line and start-time verification | `r25-owner-review-process-restart.json` |
| Funds after readiness-confirmed restart | 9 checks; exit 0 | `r25-owner-review-funds-after-restart-ready.log`, `-exit.txt` |

The first immediate post-restart request received ECONNREFUSED before the server listened. It executed no financial command. That exit-1 diagnostic is preserved in `r25-owner-review-funds-after-restart.log`; readiness was then confirmed before the explicit after-restart acceptance was run. No uncertain financial command was blindly retried.

Provider acceptance survived byte-for-byte. Reservations survived restart. Repeated dispatch did not redispatch the claimed payout or alter provider acceptance. Independent reconciliation issued one terminal receipt, and a separately admitted repeat returned that receipt. A reconciled failure released TZS 1,000; an unresolved TZS 1,500 remained reserved.

Final conservation: **TZS 12,500 settled = 8,500 simulated available + 1,500 quarantined/reserved + 2,500 completed fictional payout**. Operational available balance is TZS 0 and reconciliation is balanced. Earlier accepted restart evidence in `r25-accepted-process-restart.json` and `r25-accepted-funds-after-restart.log` remains preserved independently.

## Responsive browser and security results

Owned isolated Chrome 158.0.8127.108 used a fresh temporary profile and ephemeral loopback CDP. Wallet, transaction history, transaction detail and Chief financial oversight each loaded at 390×844, 768×1024 and 1440×1000: **12/12 automated viewport checks passed, exit 0**. All twelve original full-page screenshots were visually inspected. Evidence: `r25-browser-1796404392645/qa.json` and its PNGs; `r25-owner-review-browser.log`.

Stylesheets loaded, no broken images or document-level horizontal overflow were detected, visible form controls had labels, keyboard focus reached interactive controls, and the synthetic identity sentinel was absent. A supplementary in-memory extension of the harness recorded twelve Tab steps per page/viewport, financial navigation targets and Space-operated mobile menu opening: **12/12 passed, exit 0**. Evidence: `r25-browser-1796404548501/qa.json`, `r25-owner-review-browser-keyboard.log`. No application or harness source file was edited for this supplementary run. This is bounded keyboard coverage, not a screen-reader or full accessibility certification.

Missing, null and foreign login Origins each returned 403. CSRF, forged signatures, capability expiry/revocation, tenant isolation, signed payload binding, command replay denial, independent reconciliation, overspend prevention and callback non-finality passed. Destinations render masked. Operational API/webhook/withdrawal routes and financial bindings remained disabled. Health confirms ordinary `cli-server`, not console/testing, with the accepted schema ready and operational finance denied.

## Remaining acceptance findings

1. **Transaction detail does not reflect R2.5 settlement evidence.** After wallet and Chief views show TZS 12,500 settled, detail still displays `settlement status: unproven` and `withdrawable tzs: 0`. `MerchantWallet::present()` hard-codes these older values, and the staging detail controller uses that presentation. This is a user-visible inconsistency; the ledger conservation checks still pass. Do not infer a ledger failure or change the ledger to repair the display.
2. Transaction history uses cramped, minimally styled columns; desktop headings run together and mobile columns require local horizontal scrolling. Detail exposes raw timestamp units and implementation-oriented field names. These presentation limitations remain for owner review.
3. The automated browser PASS covers its stated assertions. It does not override these visual/semantic findings or establish complete link-activation, screen-reader or production acceptance.

**FINAL PASS is withheld.** Verification and evidence recovery are complete; full R2.5 acceptance remains open for the detail presentation inconsistency and owner review. Accepted overall XLipa core completion remains **68%**; no percentage increase is asserted while acceptance is open.

## Boundary and provenance

Starting and ending source HEAD is `02bd7903f4c21a61f60e36e9c43d90da3647695d`; the older checkpoint recorded `a7b05394078d935777144a4daba991625bd830c7`. The existing intervening commit was present before this resumed verification. No commits, pushes, fetches, resets, deployments, Selcom activation, operational database access or operational credential access were performed. No protected contract, schema, dependency or application source changes were made. Approved `staging.ps1` and `verify-isolated.ps1` SHA-256 values remain unchanged. All prior diagnostic, quarantined and accepted evidence remains retained. Stop for owner review.
