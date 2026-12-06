# XLipa R2.6 implementation and acceptance

6 December 2026 · Africa/Nairobi

**FINAL ACCEPTANCE PENDING. NOT FINAL PASS.** Accepted core completion remains approximately **70%**. No increase is accepted by this report.

## Implementation and authorization

Recovered source HEAD is `1b5214b61cf8cf0a325b4d1265638437e3ff75a0`; the accepted R2.5 assessment base is `bd1eca8f099099b5de1ca69aa86fa23e61e88d88`. The existing R2.6 commit predates this resumed session. No commit, push, reset or deployment was performed during resumption.

The seven existing implementation files amended against the R2.5 base are `MerchantDeveloperTools.php`, `PaymentLinkService.php`, `FictionalWebhookTransport.php`, `StagingBoundary.php`, `StagingCapability.php`, `StagingServiceProvider.php`, and `scripts/staging-control.php`. Their changes implement the enumerated request-local developer guard, API-only link creation gate, fictional recorder, exact route boundary, action allowlist, provider registration and custodian operations.

Additions comprise `StagingDeveloperAuthority`, `StagingDeveloperMiddleware`, `StagingDeveloperServices`, `StagingDeveloperController`, `StagingDeveloperServiceProvider`, `StagingDeveloperPaymentAdmission`, `StagingDeveloperLinkAdmission`, `StagingDeveloperPaymentProvider` and `StagingDeveloperCustodian`; the `merchants/staging-developers.blade.php` view; `StagingDeveloperIntegrationTest`; developer HTTP/browser acceptance scripts; the owned restart script; and the integration guide. Existing QR, Pay Button and customer checkout implementations remain the destinations.

No changes against the accepted base occur in `MerchantWebhooks`, `CheckoutQr`, `FinancialSchema`, `PaymentEngine`, `PaymentStore`, ledger/funds services, migrations, isolation bootstrap, activation contracts or historical pins. `scripts/staging.ps1`, `scripts/verify-isolated.ps1` and `financial-schema-v1.json` match their preserved preimplementation hashes. The R2.5 report change already present in the recovered commit was preserved; it was not rewritten during resumption.

## Recovery and preservation

Before new application execution, the preserved comprehensive log, JUnit XML, exit marker, HTTP logs and source/evidence manifests were recovered. All **24** entries in `r26-final-source-hashes.json` matched. All **265** previously verified historical evidence files matched `r26-preserved-evidence-hashes.json`; no historical evidence was removed or replaced. The machine-readable audit is `.recovery/r26-resume-recovery-audit.json`.

The recovered comprehensive run completed with **1,527 tests, 23,380 assertions, one failure, zero errors, zero skips, exit 1**. Its failure is `SafeBrowserDemoExportTest::test_export_safe_browser_demo`: the explicitly configured export directory did not exist. This is a completed failing run, not an interrupted result or a PASS. Its original log, XML, export-path marker and exit marker remain unchanged.

The recovered developer HTTP run completed with exit 1 at `Retry delay prevents premature second attempt`, after passing credential, API, checkout, widget, synthetic destination, confirmation sweep and first retry checks. Its original failure remains evidence. Earlier diagnostic runs also remain preserved: a revoke-output JSON parsing failure and a sweep expectation that incorrectly assumed only one existing confirmation.

The exited original fictional server generation was retired through the unchanged owned launcher without deleting its stores or evidence. A fresh funds generation supports resumed ordinary HTTP verification. No operational database, environment file or operational credential was opened, copied or hashed.

## Recovered verification results

| Verification | Result and exact scope | Evidence |
| --- | --- | --- |
| Focused P9 | PASS, 10 tests, 492 assertions, exit 0 | `.recovery/r26-p9-initial.log`, XML and exit marker |
| Final R2.6 focused source | PASS, 39 tests, 572 assertions, exit 0 | `.recovery/r26-focused-final-source.log`, XML and exit marker |
| Protected verifier | PASS, exit 0; frozen pins 29, manifest digests 3, INT-05 pins 4, isolation guards 4; PHP syntax 304 files; functional 33 tests/971 assertions; bounded regression 546 tests/4,910 assertions | `.recovery/r26-final-protected.log` and exit marker |
| Ordinary onboarding | PASS, 57 checks, exit 0 | `.recovery/r26-final-onboarding-http.log` and exit marker |
| Ordinary payments | PASS, 43 checks, exit 0 | `.recovery/r26-final-r24-http.log` and exit marker |
| Funds before restart | PASS, 24 PASS records, exit 0; 12,500 TZS = 8,500 available + 4,000 reserved | `.recovery/r26-final-r25-before-http.log` and exit marker |
| Comprehensive | FAIL, completed as described above | `.recovery/r26-final-comprehensive.log`, XML and exit marker |
| Developer ordinary HTTP | INCOMPLETE, exit 1 at retry assertion | `.recovery/r26-final-developers-http.log` and exit marker |

These runs overlap. Their test counts must not be added into a milestone total.

## Developer integration and security

The recovered ordinary HTTP run establishes successful one-time credential issuance in JSON and an ordinary HTML form, metadata redaction on subsequent reads, atomic rotation and denial of the predecessor, expiry denial, three supported bearer API operations, no API session cookie or CORS grant, separate signed staging admission, cross-merchant denial, exact payload binding, consumed-command denial, merchant idempotency and conflicting-payload rejection.

It also establishes API-created fixed links entering separately admitted existing checkout, mock confirmation and payment-state reads, same-customer nonce retry, reusable QR/button associations, dynamic direct-checkout reservation and denial of consumed dynamic QR access. Synthetic webhook registration, the listed SSRF destination rejections, sweep of all eligible existing confirmation facts, delivery association to the API-created payment and repeat-sweep idempotency passed before the retry assertion stopped the run.

The existing P9 service tests cover token hashing and authority invalidation, reserved-mutation revocation, session restoration, quota, exact-body HMAC, receiver deduplication and rollback, synthetic DNS revalidation, bounded retries and crash leases. Passing service tests do not substitute for missing ordinary HTTP and process/browser acceptance.

Source inspection confirms recorder-only webhook transport, synthetic DNS map injection, independent encrypted custody, egress-blocked staging, separate customer authorization, Chief redacted reads and a provider adapter with no execution/event capability. No claim of an external delivery or operational hosting is made.

## Resumed verification

A new comprehensive run used a newly created owned `scripts/demo-export-<32 hex>` directory and unchanged application source. It **PASSED: 1,527 tests, 23,668 assertions, zero failures, zero errors, zero skips, exit 0**, with no suite filters or exclusions. Its results are `.recovery/r26-resumed-comprehensive.log`, `.xml`, `-exit.txt` and `-export-path.txt`. The unchanged configured suite completed in 1,063.300 seconds according to the runner. The earlier failed run remains authoritative for its own execution; its missing-directory setup failure is resolved by supplying the directory the test already requires.

Acceptance tooling now records the retry deadline, invocation start/end and resulting attempt count while preserving the original assertion. If that assertion fails, an explicitly failed overall run may still exercise recovery on a different pending delivery. No such retry failure occurred in the resumed run. On a later failure after widget creation, it retains a private browser handoff containing metadata and SHA-256 secret digests, with HTTP acceptance explicitly marked incomplete. It preserves exit 1 and does not turn a failed HTTP run into a PASS. A separate `--remaining-after-failed-quota` mode performs the independent remaining checks and preserves that incomplete status. Leak checks inspect only the owned generation's synthetic session and server-log files. No application code was changed to resume verification.

| Resumed check | Result | Evidence |
| --- | --- | --- |
| Ordinary onboarding | PASS, 57 checks, exit 0 | `.recovery/r26-resume-onboarding.log` and exit marker |
| Ordinary payments | PASS, 43 checks, exit 0 | `.recovery/r26-resume-payments.log` and exit marker |
| Funds before restart | PASS, exit 0; 12,500 = available 8,500 + reserved 4,000 | `.recovery/r26-resume-funds-before.log` and exit marker |
| Developer main HTTP | FAIL, exit 1 at quota assertion; 75 preceding PASS records | `.recovery/r26-resume-developers-http.log` and exit marker |
| Independent remaining developer HTTP | PASS within that separate scope, 91 checks, exit 0; does not override main HTTP failure | `.recovery/r26-resume-remaining-http.log`, `.recovery/r26-remaining-http-acceptance.json` and exit marker |
| Onboarding responsive browser | PASS, 12 pages, 36 viewport checks, exit 0 | `.recovery/r26-resume-onboarding-browser.log`; `.recovery/r23-browser-1796568919440/qa.json` and 36 captures |
| Developer responsive browser | PASS, 21 viewport checks, seven keyboard-focus checks, Staff denied, exit 0 | `.recovery/r26-resume-developers-browser.log`; `.recovery/r26-browser-1796569641557/qa.json` and 21 captures |
| Funds after restart | Original run exit 1 at final Chief grant after 12 preceding PASS records; final read-only consistency recovery PASS, three checks, exit 0 | `.recovery/r26-resume-funds-after.log`; `.recovery/r26-funds-chief-read-recovery.log`, JSON and respective exit markers |
| Comprehensive regression | PASS, 1,527 tests, 23,668 assertions, exit 0 | `.recovery/r26-resumed-comprehensive.log`, XML and exit marker |

The fresh staging generation is `run-ec7eaebebf54cc17cbda0a5bd3d9b06e`. Restart evidence in `.recovery/r26-process-restart.json` records the same generation and ordinary CLI-server health. Credential, quota, confirmation, outbox, delivery/attempt and financial metadata matched before and after restart. No lost acknowledgment was invented: the sending lease persisted, its expiry permitted the third attempt, and a delivered event could not dispatch again.

The funds post-restart run established reservation persistence, byte-identical provider acceptance, no redispatch, independently admitted reconciliation, one repeated reconciliation receipt, settled history/detail agreement and final conservation: **12,500 = available 8,500 + quarantined/reserved 1,500 + completed fictional payout 2,500**. Operational availability remains zero and reconciliation balanced. Its last Chief grant was denied while developer browser checks were also issuing capabilities. A subsequent boolean-only diagnostic confirmed the Chief gate and conflict checks were satisfied. After browser completion, a sequential read-only retry of the original custodian grant and ordinary wallet/Chief/history/detail reads passed. No financial mutation was replayed to recover that check. Capability-file write contention is a possible explanation, not an established root cause; the original exit 1 remains preserved. No funds source or authority was amended.

## Responsive browser inspection

Developer captures cover API, credentials, QR, Pay Buttons, webhooks, documentation and Chief governance at **1440 × 1000**, **768 × 1024** and **390 × 844**. All 21 captures were visually inspected. Automated results confirm the exact route, staging marker, loaded styles/images, no document-width overflow, labelled fields, visible developer navigation, absence of known issued secrets, local QR, escaped button markup, ordinary credential forms and no Chief mutation forms. Seven Tab-focus checks passed; Staff governance denial passed. The fresh owned headless profile recorded zero blocked requests and permitted only exact-loopback reads plus login/logout writes. No browser issuance response containing a secret was captured.

The existing desktop/sidebar and mobile dock designs are preserved. Long UUIDs, code examples and cards wrap within the content column. The credential scope group is vertically spacious, and the existing mobile dock overlays part of a full-page capture at its fixed viewport position; these observations do not establish broader keyboard-order or screen-reader certification. Developer browser checks establish one focus transition per page, not exhaustive traversal of every control. Existing onboarding browser acceptance separately passed 36 checks; representative desktop, tablet and mobile onboarding captures were inspected.

## Final source and evidence integrity

Application source remains identical to the recovered R2.6 verification source. The only tracked file changed during resumption is `scripts/Test-Developers.cjs`, for diagnostics, explicit independent recovery, endpoint-cap and known-secret audits. The requested report is a new file. The original 24-entry source manifest remains untouched; `.recovery/r26-resume-source-hashes.json` records the updated acceptance-tool hash. The application source used by the passing comprehensive and preserved protected verifier is unchanged; the resumed HTTP/recovery runs and Node syntax check verify the acceptance tooling within their stated scopes. No claim is made that the failed default HTTP run passed on the final tooling.

All 265 historical evidence entries were rechecked at completion with zero mismatches. All 24 entries in the resumed source manifest also match; see `.recovery/r26-resume-final-integrity.json`. Source/evidence verification is restricted to the recorded authorized paths. Operational SQLite databases, environment files and operational credentials remain outside inspection. Historical failures, source snapshots, security acknowledgments and unresolved Git provenance attribution remain preserved. No launch-profile expansion, protected launcher/verifier edit, schema change, dependency change, real provider activation, external webhook transport, commit, push, reset or deployment occurred. Verification processes have finished; the owned loopback staging server remains available for owner review under its existing signed expiry.

## Functional and security acceptance results

| Product or boundary | Evidence established | Acceptance limitation |
| --- | --- | --- |
| Credentials | Ordinary JSON/HTML one-time disclosure; redacted later reads; rotation and predecessor denial; expiry and revocation; metadata-only diagnostics; synthetic session/log leak audit | Dedicated rotation rollback and lost one-time-response fault evidence remain unestablished |
| Scoped bearer API | Three supported operations, scope and tenant denial, exact independent staging signatures/body/idempotency binding, replay denial, no initial API cookie/CORS grant; existing authority and revocation service tests pass | The ordinary fixed-minute quota sequence failed to establish its required precondition; full controller state restoration after every failure path is not separately established |
| API Payment Links and Checkout | Creation/idempotent retry/conflict, separately admitted guest handoff, stored amount, mock confirmation, state read, nonce retry and dynamic global reservation pass | No new payment-execution API or operational authority exists |
| Fictional webhooks | Existing unswept confirmations create eligible unique deliveries; repeat sweep is idempotent; replacement gets no old events; next confirmation gives both enabled endpoints one delivery; disabled predecessor suppresses transport; three-attempt exhaustion has no replay bypass | Concurrent lease-claim racing, interruption before recorder persistence and future-timestamp receiver rejection lack distinct acceptance results |
| QR and Pay Button | Existing reusable/dynamic associations and local SVG resolve through accepted R2.4 routes; consumed dynamic QR rejects; escaped button rendering remains covered by P9 | Developer browser acceptance recorded separately above |
| Settings, documentation and navigation | Six ordinary developer pages return 200 and redact known secrets; independent Chief read has no mutation forms; Staff, cross-tenant and unsupported capabilities deny | This does not establish production hosting or operational access |
| Custody, signing and egress | Exact-body HMAC independently verifies in the recorder; redacted records contain no endpoint/API secrets; missing/tampered custody, program and manifest deny; original private bytes restored and reads recover; synthetic DNS and rebinding/SSRF rejections pass | Receiver replay/rollback uses the executable isolated service example; no public receiver endpoint exists |
| Financial separation | Webhook recovery/configuration/exhaustion leaves journal and withdrawal counts unchanged; prior funds conservation and independent settlement remain intact | Webhook confirmation grants no settlement, wallet credit or withdrawal authority |

The original retry failure is retained. Its two redacted recording timestamps are 3,784.1132 milliseconds apart, exceeding the two-second first retry delay, but the old run did not record exact claim timing. The resumed original assertion **passed**, with one attempt retained: invocation started at `1796569194005`, finished at `1796569195581`, before deadline `1796569195750` (Unix milliseconds). See `.recovery/r26-recovered-retry-timing.json` and the resumed HTTP log. This resolves the retry assertion in the fresh run without altering its expectation.

The ordinary quota run sent 121 requests in **125,055 milliseconds**, crossing fixed-minute boundaries; it failed `Real HTTP credential quota accepts 120 then returns 429`. This is a failed acceptance check with an unmet timing precondition, not proof that the limiter admitted over 120 requests within one minute. Existing P9 quota/window/revocation tests pass and durable quota rows survive restart, but neither substitutes for the requested ordinary HTTP sequence or the unexecuted original same-credential HTTP window-reset check.

## Pending acceptance and owner review

Final acceptance remains blocked by the ordinary fixed-minute quota evidence and the specific unestablished fault/concurrency cases listed above. Additional precise gaps include credential expiry during reserved mutation, exhaustive controller authentication/session restoration after each failure, and complete keyboard traversal beyond the seven focus checks. The transient funds Chief grant denial lacks a conclusive root-cause attribution despite successful sequential read recovery. No assertion was weakened, financial guard bypassed, or failed run relabeled PASS. The separate remaining-check PASS is not overall developer HTTP acceptance. These gaps require additional acceptance evidence before an owner can accept R2.6; no additional application amendment is proposed or implicitly authorized by this report.

Recommended completion remains **70%**, a **0 percentage-point change**, until all applicable R2.6 acceptance criteria pass. Real providers, operational APIs, external webhooks, R2.7 and XLipa Store remain outside this work. **STOPPED FOR OWNER REVIEW.**
