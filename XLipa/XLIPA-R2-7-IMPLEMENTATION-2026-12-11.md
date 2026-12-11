# R2.7 source implementation and isolated review — 11 December 2026

## Owner-authorized boundary continuation — current decision record

The 11 December owner directive authorizes exactly `StagingBoundary.php` plus additional coverage in `StagingP10IntegrationTest.php` and `StagingFinancialCompatibilityTest.php`. That boundary amendment is implemented and **PASS within its authorized source-only scope**: final isolated checks, unchanged protected verification and one stabilized comprehensive regression passed, with zero post-run source drift. **R2.7 FINAL PASS remains WITHHELD. R2.6 remains PARTIAL — ACCEPTANCE DEFERRED. Accepted core completion remains 70% (+0 percentage points).** The prior report is retained in the historical checkpoint section below and in `.recovery/r27-boundary-before-XLIPA-R2-7-IMPLEMENTATION-2026-12-11.md`; its pre-amendment statements are historical, not the current boundary status.

Only those three PHP files changed during this continuation. The completed R2.7 implementation was not restarted. No runtime, signed runtime program, HTTP listener, notification custodian command, browser runner, real delivery, operational database/credential access, topology change, Selcom, R2.8, Store, commit, push, reset or deployment was executed. Ephemeral signing/store fixtures in the isolated tests are not served or installed in `scripts/.staging`, and never invoke `StagingRuntime` or a provisioning custodian.

### Final authorized source inventory

| Existing modified file | Current scope |
|---|---|
| backend/app/Staging/StagingBoundary.php | Newly approved exact P10 runtime/program/request predicate, allowlist term and response-header preservation |
| backend/app/Staging/StagingCapability.php | Previously approved eleven-action extension; unchanged in this continuation |
| backend/app/Staging/StagingServiceProvider.php | Previously approved conditional P10 provider registration; unchanged |
| backend/app/Staging/StagingIdentity.php | Previously approved release inventory; unchanged |
| backend/app/Actions/Payments/MockPaymentLedger.php | Previously approved read/admin_read alternatives; unchanged |
| backend/app/Actions/Payments/LedgerLifecycle.php | Previously approved read alternative; unchanged |
| backend/app/Actions/Payments/FictionalFundsEvidence.php | Previously approved verified-read construction; unchanged |
| backend/app/Actions/Payments/MerchantAnalytics.php | Previously approved nullable report dependency and fail-closed evidence checks; unchanged |
| backend/tests/Feature/P10NotificationsReportsTest.php | Previously approved report/provenance/security coverage; unchanged |
| backend/tests/Feature/StagingFinancialCompatibilityTest.php | Additional authenticated historical-boundary differential regression |
| backend/tests/Feature/FunctionalMerchantDeveloperTest.php | Preserved, separately authorized pre-existing 23-line amendment; unchanged |

| Existing R2.7 addition | Continuation status |
|---|---|
| backend/app/Staging/StagingP10Authority.php | Preserved unchanged |
| backend/app/Staging/StagingP10Middleware.php | Preserved unchanged |
| backend/app/Staging/StagingP10ServiceProvider.php | Preserved unchanged |
| backend/app/Staging/StagingP10Services.php | Preserved unchanged |
| backend/app/Staging/StagingP10PaymentAdmission.php | Preserved unchanged |
| backend/app/Staging/StagingP10LedgerAdmission.php | Preserved unchanged |
| backend/app/Staging/StagingP10FundsAdmission.php | Preserved unchanged |
| backend/app/Staging/StagingP10NotificationTransport.php | Preserved unchanged |
| backend/app/Staging/StagingP10Custodian.php | Preserved unchanged; not invoked |
| scripts/p10-control.php | Preserved unchanged; not invoked |
| backend/tests/Feature/StagingP10IntegrationTest.php | Additional boundary/program/input/header/command fixtures |
| scripts/Test-P10.cjs | Preserved unchanged; not executed |
| scripts/Test-P10-Browser.cjs | Preserved unchanged; not executed |

This is **24 source paths**: ten amended implementation/test paths, thirteen additions, and the separately preserved developer-test amendment. Protected verifier, isolation bootstrap/TestCase/configuration, historical pins/manifests, schemas, route definitions, views, previous authorities and ingress/topology scripts remain unchanged.

### Exact approved boundary diff

Only four locations are added/changed; the full native diff is retained as `.recovery/r27-boundary-final.diff`:

```php
// Immediately after the existing developer predicate:
$p10 = false;
if (StagingP10Authority::covers($request->getPathInfo())) {
    try {
        StagingP10Authority::runtime();
        $input = StagingP10Authority::requestInput($request);
        $action = StagingP10Authority::action($request->getPathInfo(), $request->method(), $input);
        StagingIdentity::check($action !== null);
        StagingP10Authority::input($action, $input);
        $p10 = true;
    } catch (\Throwable) {
        abort(403, 'Independent fictional P10 admission is unavailable.');
    }
}

// Existing allowlist expression gains only this final term:
abort_unless($allowed || $onboarding || $payments || $funds || $developer || $p10, 403, 'This capability is unavailable in staging.');

$response->headers->set('Referrer-Policy', ($developer || $p10) ? 'no-referrer' : 'same-origin');
```

The CSP assignment is exactly `($p10 && $response->headers->has('Content-Disposition')) ? "default-src 'none'; sandbox" : (EXISTING_DEVELOPER_OR_HTML_EXPRESSION)`. Both existing CSP strings remain byte-for-byte unchanged. Production cli-server/nonconsole/nontesting entry checks, exact Origin/Host, fictional-contact checks and all non-P10 branches remain unchanged. The predicate validates eligibility only: no actor/tenant grant, command consumption, command begin, service binding or financial/notification operation occurs there. The existing P10 middleware independently handles those checks before route/controller execution; no middleware was reordered.

### Fresh verification and its limits

| Execution | Fresh result / retained evidence |
|---|---|
| Initial new focused run | FAIL: 15 tests, 14 passed, 1,114 assertions; test-only copied authority still had its production PHPUnit entry denial, so interruption fixture did not reach its target. Native exit 1; r27-boundary-focused-first.log/xml. Production source was not changed to correct this harness issue. |
| Corrected focused run | PASS: 15 tests / 1,124 assertions, exit 0; r27-boundary-focused-corrected.log/xml. Subsequent CSRF/Chief negative assertions are included in the fresh final executions, not retrospectively attributed here. |
| Boundary/P10/affected R2.4–R2.6 regression | PASS: 238 tests / 6,723 assertions, zero failures/errors/skips, native exit 0; r27-boundary-focused-affected-final.log/xml. The Date-header comparison normalization was made after this process loaded the compatibility test; its final test source is certified by the next fresh run. All application source was stable throughout. |
| Stabilized boundary/P10/compatibility files | PASS: 15 tests / 1,128 assertions, zero failures/errors/skips, native exit 0; r27-boundary-stable-focused.log/xml. Includes the final Date-header normalization and all CSRF/Chief assertions. No combined unique-test total is inferred from overlapping runs. |
| Required Pint and syntax | Final --dirty --format agent and explicit new-file Pint PASS; r27-boundary-pint-stable-dirty.log and r27-boundary-pint-stable-new.log. Final syntax is included in the unchanged verifier. |
| Unchanged protected verifier | PASS, native exit 0: pins 29, manifest digests 3, INT-05 pins 4, isolation guards 4, syntax 315 PHP files, non-mutating Pint 15 files, functional 33/971, bounded regression 546/4,910, source preservation PASS; r27-boundary-protected-final.log |
| Stabilized final-source comprehensive regression | **PASS, native exit 0: 1,564 tests, 1,563 passed, 25,493 assertions, zero failures, zero errors, one expected opt-in skip.** r27-boundary-comprehensive-final.log/xml, events log and native exit marker agree. This was the single new comprehensive run; none was interrupted or duplicated. |

The final comprehensive XML records 872.976207 suite seconds; the agent log records 874,625 ms including runner overhead. The sole skip is `SafeBrowserDemoExportTest::test_export_safe_browser_demo`, because no explicit owned `XLIPA_DEMO_EXPORT` destination was supplied. JUnit confirms all current R2.7, compatibility and R2.6 cases completed without errors/failures. The native marker and terminal event both record exit 0. No source changed after comprehensive execution began.

The boundary harness executes copies of the current trusted source in `Tests\Feature\R27BoundaryFixture`. Its only entry/trust substitutions are the test-only CLI/unit-test guard and an ephemeral test trust anchor; `__DIR__` retains the original source directory. All signed manifest/program checks, schema/identity/header validation, pin validation, action/input parsing and command machinery execute their existing code. The real production boundary is separately checked to deny PHPUnit entry with 503. A deliberately throwing service-construction double stops the command fixture after begin; it does not claim successful real-service composition. No test code or permissive switch enters application source.

Differential coverage authenticates the pre-amendment normalized boundary body with SHA-256 `8e04c336362d102ff4e4009b720e5a477d17c68fcfb4089588ac62e8ef8b9dab` before executing it. It compares historical versus amended statuses, headers and response body across 29 request cases, five existing profile states, two P10-presence states and canonical/wrong hosts: **580 comparisons, PASS**. Only the automatically generated Date header is excluded; all security/policy headers remain compared. It includes existing permitted and denied R2.4 payment routes, R2.5 reads/mutations, R2.6 products/API/Chief paths, Chief/Staff workspaces, unsupported methods, Origin checks, API query rejection, identity/contact restrictions and provider-path denial. This proves preservation of sampled boundary decisions, not that passing the historical allowlist alone grants any operation. Existing affected authority/tenant/provider regressions remain independent.

Program fixtures cover absence, invalid signature, foreign signer, wrong issuer/runtime/generation/release/store/program/expiry, expired signed runtime and changed custody/registry/funds-key/view/control pins. Request fixtures cover the nine HTTP action shapes and three export formats, unsupported HEAD/POST/PUT/DELETE, malformed resources, CLI routes, trailing paths, duplicate decoded keys, nested/unknown/extra fields, signed-input alteration and exact blank-date normalization. Role/grant/command coverage combines missing/invalid grants, stale version, existing owner/tenant/Staff/Chief checks, Chief CLI denial, missing/invalid preference CSRF, wrong Origin, audited-GET replay, nested validation, interruption, unknown/unresolved outcome, no financial mutation and existing binding restoration checks. Actual signed-program positive HTTP/service wiring remains ordinary-web acceptance work.

Header fixtures exercise P10 HTML successes and CSV/PDF/XLSX attachment responses, the latter including returned 403/503 responses. They verify no-referrer, private/no-store, noindex/nofollow, nosniff, HTML CSP/banner and attachment sandbox CSP across the applicable fixtures. Historical developer and ordinary HTML headers are compared unchanged. Exceptions thrown before a downstream response returns still use the existing Laravel exception response handler; no new global error wrapper or CSP bypass was introduced. The isolated tests do not certify browser rendering, generated artifact layout, or actual proxy/runtime responses.

### R2.6 diagnostics and financial/reporting integrity

The original `r27-owner-final-focused` failure (166/167 passed) and both successful rechecks remain untouched. Its failure occurred during email verification at `MerchantOnboardingJourney.php:65`, before the intended webhook assertions. Static trace review follows `EmailVerificationController` → `VerifyAccountEmail` → `LifecycleMutation`/`VerificationStore`; schema readiness, transaction admission and the actual verification update are possible failure boundaries, but the old generic 503 supplies no exception proving which failed. It is unrelated evidence to historical upstream HTTP 500 request 93; no causal equivalence is claimed.

The new affected run uses a recovery-only observer that first loads the unchanged `tests/bootstrap-isolated.php`, then registers an exception-render observer only for R26AcceptanceClosureTest email-verification requests. It records exception class/code, message hash and argument-free frame names if an exception occurs, without changing test behavior, logging configuration, responses, assertions, timing, retries or application code. Observer arming/results are preserved in `r27-boundary-r26-diagnostics.jsonl`: **18 armed cases, no email-verification exception captured; the full R2.6 class passed 18 tests / 801 assertions**. The prior failure did not reproduce. No exception evidence establishes its cause, and it remains an intermittent-failure acceptance risk. No arbitrary retries/sleeps, saturation burst, uncertain financial-command replay or unrelated source amendment was used.

Financial calculations, ledger posting/source projection, payment/provider authority, evidence validation and document provenance are unchanged. Boundary admission cannot settle, withdraw, dispatch, reconcile, sign, capture or attest. Request-local container composition/restoration is unchanged from the verified 12-case success/exception probe and preserved isolated regression. Ordinary reports without stored method attestations remain possible under exact signed report composition; reports whose selected range contains stored method attestations still fail closed when AnalyticsEvidence is absent. Payment status/method/source display filters do not avoid that check: analytics verification runs over the selected date range before those transaction filters.

### Read-only method-attestation design — proposal only

Existing `AnalyticsEvidence` combines HMAC signing and verification and is constructible only in isolated CLI testing. `MerchantAnalytics` requires it for capture/attest and for each joined stored method row during `report()`. `MerchantFinancialReports::report()` invokes that analytics report before transactions/funds; therefore affected datasets are merchant report HTML and its CSV/PDF/XLSX exports whenever confirmed payments in the selected date interval join `analytics_methods`. Methods/source buckets, cross-tabs, trends and totals cannot safely suppress those records. Chief financial/lifecycle aggregates and notification history/documents do not use this analytics dependency. A null dependency cannot verify persisted signatures, so current 503 behavior is correct.

Proposed exact future source inventory: add `backend/app/Actions/Payments/MethodAttestationVerifier.php` (verify-only interface), `backend/app/Actions/Payments/MethodAttestationProtocol.php` (shared canonical validation, accepting an authentication predicate without exposing signing) and `backend/app/Staging/StagingP10MethodVerifier.php` (read-scope verification adapter); amend `backend/app/Actions/Payments/AnalyticsEvidence.php` to implement the interface and delegate parsing to the shared protocol while retaining its existing constructor/signature contract; amend `backend/app/Actions/Payments/MerchantAnalytics.php` to accept the nullable interface while explicitly limiting capture/attest to the existing signing-capable evidence type; amend `backend/app/Staging/StagingP10Services.php` to inject the verified read adapter; amend `backend/app/Staging/StagingP10Authority.php` to validate its new pinned custody/key identifier and exact runtime/store/read scope; amend `backend/app/Staging/StagingP10Custodian.php` to provision/pin that independent fictional custody only under separate explicit authorization; extend `backend/tests/Feature/MerchantAnalyticsTest.php`, `backend/tests/Feature/P10NotificationsReportsTest.php` and `backend/tests/Feature/StagingP10IntegrationTest.php`. No boundary/action/route/schema/view/financial calculation change is proposed by this design.

The adapter must preserve the current protocol domain `xlipa-fictional-method-v1:`, exact JSON order/canonical encoding, length/type/amount/currency/method/time checks and existing persisted-row/provenance comparisons. Both evidence implementations delegate to the shared protocol instead of duplicating its grammar. No signature method, key export, mutation endpoint or general service binding is exposed by the read adapter. HMAC verification necessarily holds signing-capable symmetric material internally: an API restriction is not cryptographic separation. Use a separately pinned, original fictional method-attestation verification key with bounded lifetime/runtime/store/key-ID custody, distinct from APP_KEY, issuer, payment, settlement, payout, webhook and notification encryption keys. Existing financial/funds/notification custody **cannot** be repurposed; no existing staging method-attestation key registry was found in the inspected source. A newly generated key cannot validate old rows; absent original trusted key/provenance must continue to deny. An asymmetric protocol would require a separately designed version/migration, not a silent replacement.

Required future tests: valid historical fixture evidence verifies unchanged; wrong key/key-ID/domain/runtime/store/merchant/reference/confirmation/amount/currency/method/time/signature/body hash/canonical JSON deny; missing/expired/revoked/tampered custody and out-of-scope reads deny; null dependency still fails closed; no signing/capture/attest authority through the adapter; no row suppression/reclassification; identical normal analytics/report/export totals; stale/cross-tenant and operational binding denial; prior evidence constructor and mutation contract unchanged. This design is **not implemented or authorized** by the current one-file amendment.

### Next ordinary acceptance step — not executed

**Additional ingress blocker:** `scripts/r26-four-worker-proxy.cjs::validate()` admits only `/fictional-api/v1/merchants/M/(links|payments/UUID)`, rejects every Origin/Referer header and all query strings. Thus it rejects login, P10 HTML/exports/preferences and browser assets before this boundary. The prepared P10 runners target canonical `http://127.0.0.2:18762`; pointing them directly at worker ports would evade the frozen ingress contract and is not proposed. `R26-Four-Worker.ps1` also binds process/state ownership to the recorded generation; it must not silently reuse or repin the old runtime for new source.

An isolated import of the unchanged proxy confirms six validator decisions with **native exit 0, zero listeners and zero HTTP requests**: existing API returns admission code 0; P10 merchant reports, Chief reports and login form return denial 403; login POST and preference POST with canonical Origin return denial 400. Evidence: `r27-boundary-ingress-validator-proof.json` and its exit marker. This is not an ingress launch or ordinary HTTP acceptance run.

**Exact next protected source scope requiring separate approval:** `scripts/r26-four-worker-proxy.cjs`, plus a new isolated `scripts/Test-P10-Ingress.cjs` that imports its validator/dispatch using a fake transport without starting a listener. Existing R2.6 acceptance runners and historical expectations stay unchanged. The web branch needs exactly GET `/xlipasignin.html`, `/account`, `/staging/status`, `/admin/staff`, `/admin/chief`; POST `/login` and `/logout`; signed GET `/email/verify/{id}/{sha1}` with exactly expires/signature/binding_version; GET merchant dashboard, onboarding/complete, verification and applications/integrated; POST onboarding/complete and verification/contact/request/code/identity and applications/integrated/submit or resolve; GET admin/applications/{ULID} and GET/POST its decision endpoint; the nine P10 HTTP action shapes/input rules above; and GET-only local assets under the existing router's restricted extension/path grammar. No register, reset, provider, new financial mutation, CLI or wildcard resource permission is requested. The new test must prove old API outcomes unchanged, strict decoded/duplicate input rejection, malformed/trailing/resource denial, header/framing/peer/body/method limits and no retries. This is a bounded additional ingress proposal, not implementation approval inferred from the PHP boundary directive.

Retain the existing API branch, header/body/peer limits, fixed upstreams, four-worker maximum, no retries and audit logging; admit canonical same-origin Origin/Referer only on the enumerated web branch; leave signed grants and CSRF/roles to their independent PHP gates. Bind the web admission plan to the owner-approved fresh generation/release and signed fixture scope; artifact existence or an environment flag alone is insufficient. The existing proxy currently requires a browser handoff at startup, so the fresh-generation bootstrap/handoff sequencing also needs explicit approval before launch. No proxy modification is made here. **Next runtime authorization must separately cover** one fresh generation, its custody/program/grants, bounded fictional owner/application and optional sealed financial fixture preparation, ownership-checked launch/handoff with exactly four workers and the same fixed ports/proxy layout, sequential HTTP/browser/artifact evidence, bounded fictional recorder commands, a deterministic interruption/restart and final retirement. If the owner does not approve that ingress work and handoff, ordinary acceptance remains blocked; a topology switch is not implied.

The executable acceptance sequence after those prerequisites are approved is below. Commands are PowerShell from XLipa, using the existing approved PHP 8.5 and pinned Node executables, with native exit checks after every command. Variables M, owner/chief emails, source/event/delivery IDs and grant IDs come only from that new generation's validated private handoff, never operational inputs. On Windows PowerShell 5.1, pass canonical JSON to native PHP with embedded quotes escaped as `\"` (for example `$p10Spec.Replace('"','\"')`); use the existing Node runner's `execFileSync` argv handling for automated grants. Do not paste unescaped JSON into a shell-built command.

```powershell
$p10Php = 'C:/Users/hp/.config/herd/bin/php85/php.exe'
$p10Node = 'C:/Users/hp/.config/herd/bin/nvm/v26.13.0/node.exe'
$p10Options = @('-d','auto_prepend_file=','-d','auto_append_file=',
  '-d','allow_url_fopen=0','-d','allow_url_include=0',
  '-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
# Only after fresh-generation / signed-custody / handoff authorization:
$p10Provision = & $p10Php @p10Options scripts/staging-control.php provision funds
if ($LASTEXITCODE -ne 0) { throw 'Provision failed; retain evidence and stop' }
$p10Run = ($p10Provision | ConvertFrom-Json).runtime
& $p10Php @p10Options scripts/staging-control.php financial-status $p10Run
if ($LASTEXITCODE -ne 0) { throw 'Runtime identity/schema failed' }
& $p10Php @p10Options scripts/staging-control.php safety $p10Run
if ($LASTEXITCODE -ne 0) { throw 'Egress/default binding check failed' }
```

The generation handoff must validate `StagingIdentity::load`, current release, issuer signature, schema/store identities, custody separation and process executable/PID/start-time/root/port ownership. Existing R2.6 worker scripts are not generic fresh-generation launchers: their ownership preconditions must pass against newly authorized state, never be rewritten around failures. The exact launch/handoff command needs that separate ownership approval; stop before launching if no approved fresh-generation handoff exists. After that handoff, `powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/R26-Four-Worker.ps1 -Operation Inspect` verifies the four-worker topology; it does not authorize a change.

On that approved origin/generation, bootstrap the fictional owner, non-conflicted Chief, Staff and other tenant through the existing bounded `node scripts/Test-Onboarding.cjs` journey (its native log, onboarding-acceptance.json and private browser-acceptance-handoff.json identify M/current approval). Reuse only explicitly approved fictional payment/lifecycle fixtures; `Test-Payments.cjs` and `Test-Funds.cjs` perform financial mutations and must **not** be run under a read-only P10 authorization. If acceptance requires payment/settlement/payout receipts, separately authorize their exact bounded fixture preparation through the existing R2.4/R2.5 custodians, preserving sealed provenance; empty data does not certify those receipts. Write a private new-generation `r27-http-plan.json` containing `{merchant, owner:{email,password}, chief:{email,password}, documents:[{kind,source}]}` from validated local handoffs without logging passwords. Then:

```powershell
# M is the single approved fixture merchant from that private handoff.
$p10Merchants = ConvertTo-Json -InputObject @($p10Merchant) -Compress
& $p10Php @p10Options scripts/p10-control.php $p10Run enable ($p10Merchants.Replace('"','\"'))
if ($LASTEXITCODE -ne 0) { throw 'Signed program provisioning failed; do not retry automatically' }
# Grant syntax example; the runner issues exact actor/action/resource/input grants just in time.
$p10Spec = [ordered]@{merchant=$p10Merchant;action='r27.reports.read';resource="/merchants/$p10Merchant/reports";method='GET'} | ConvertTo-Json -Compress
& $p10Php @p10Options scripts/p10-control.php $p10Run grant $p10OwnerEmail ($p10Spec.Replace('"','\"'))
if ($LASTEXITCODE -ne 0) { throw 'Grant admission failed' }
$env:XLIPA_R27_HTTP_APPROVED = $p10Run
$env:XLIPA_APPROVED_PHP = $p10Php
& $p10Node scripts/Test-P10.cjs $p10Run
if ($LASTEXITCODE -ne 0) { throw 'HTTP failed or unresolved; stop without mutation replay' }
& $p10Node scripts/Test-P10-Browser.cjs $p10Run
if ($LASTEXITCODE -ne 0) { throw 'Browser acceptance failed; preserve evidence' }
```

The HTTP runner covers reports/history, CSRF/replay, three exports, optional exact documents and Chief redaction. Browser viewports are exactly **1440×1000, 768×1024 and 390×844**, with screenshots, overflow, console and origin-interception evidence. Capture each export/document body privately with content type/disposition/security headers and SHA-256; inspect CSV escaping, every PDF page and XLSX cell/layout/content using suitable document tools. The current runners check signatures/content but do not save all export bodies or cover the full negative matrix; approved bounded evidence capture is required rather than claiming those outputs were inspected. Do not change the runners under this authorization.

For notification recorder acceptance, separately authorize only one exact owner sweep and each exact fixture delivery/outcome attempt. Issue with `scripts/p10-control.php $p10Run grant $p10OwnerEmail <canonical-json>` where the sweep spec has action `r27.notifications.sweep`, resource `/r27/merchants/M/notifications/sweep`, method `CLI`; the attempt has action `r27.notifications.attempt`, resource `/r27/merchants/M/notifications/deliveries/D/attempt`, method `CLI`, input `{outcome:'accepted'}` or the separately authorized simulated outcome. Execute each returned grant once with `scripts/p10-control.php $p10Run execute $p10OwnerEmail '{"id":"EXACT_RETURNED_GRANT_ID"}'`. Preserve admission.sqlite command claim, outcome, bounded recorder evidence, outbox/delivery/audit rows and unchanged ledger position. Verify accepted versus delivered, fixture-only recipients and zero network transport. These are fictional commands requiring their own explicit approval; HTTP cannot invoke them.

A controlled interruption/restart requires exact process/command ownership and a separately approved interruption point, never a timed kill around an uncertain mutation. Retain claimed-without-outcome or unresolved evidence, restart only the same four owned workers using `R26-Four-Worker.ps1 -Operation RestartWorkers` after that restart is explicitly authorized, then attempt the same consumed command once expecting denial and use a separately admitted read for status. No automatic retry or replacement grant over unresolved state. If a deterministic owned interruption point cannot be established with existing facilities, stop and submit that narrow diagnostic amendment instead of improvising.

Finally `scripts/staging-control.php retire $p10Run` authenticates retirement ownership and retains stores/evidence. Verify canonical HTTP denial and that `scripts/p10-control.php $p10Run grant ...` and `scripts/staging-control.php financial-status $p10Run` deny post-retirement; preserve native exits, response statuses and hashes. Stop only the ownership-verified fresh-generation processes under separately authorized cleanup; retain artifacts. At every stage stop on source drift, signature/pin/store mismatch, wrong generation/origin, ownership uncertainty, operational-looking recipient, unexpected egress, ledger mutation, sensitive output, 5xx/timeout or uncertain command outcome. Preserve evidence and do not retry mutations, repin history or broaden permissions.

### Historical evidence preservation and current disposition

Pre-amendment logs/XML/exit markers/source snapshots remain untouched; initial failed and corrected harness executions use distinct new filenames. Before hashes and copies of the three authorized paths/report are in `r27-boundary-before-*`. Fresh historical checks report zero mismatches across the 265-entry and 108-entry overlapping evidence manifests and all 28 previously recovered R2.7 artifacts; `r27-boundary-history-integrity.json` records them. Historical failed/recovered runs are not counted as final verification of the boundary source, and overlapping suites are never summed as unique totals.

Source freeze before comprehensive execution: `.recovery/r27-boundary-stable-source-hashes.json` records the 24-path implementation inventory; `.recovery/r27-boundary-full-source-before.json` records 402 source/view/test/configuration/check files. The start check found zero drift after protected verification. **Post-comprehensive: all 24 inventory hashes match; all 402 files match with no added, removed or changed paths.** Evidence is `r27-boundary-full-source-after.json` and `r27-boundary-post-source-integrity.json`. Independently recomputing the release after completion also returned the same SHA-256 with native exit 0: `529d7cd187978f17645e8edc1fe45b4ae3947269d03ebbb0d1a11f93a9d4313b` (`r27-boundary-post-release-check.json`). Runtime custody/staging directories were not traversed. This certifies the enumerated source scope, not inaccessible operational or historical runtime directories.

Fresh post-run historical verification again finds zero mismatches across the 265-entry and 108-entry overlapping evidence manifests and all 28 recovered R2.7 artifacts. Comparison of the 1,593-entry owner baseline finds exactly eight approved application differences: the previous seven approved R2.7 paths plus StagingBoundary.php; no other baseline path differs. `r27-boundary-post-history-integrity.json` records the exact paths/counts. The continuation changed only the three authorized PHP paths relative to its checkpoint; required Pint did not change unrelated source. `git diff --check` passes. Recovery evidence, native exits, JUnit and source snapshots are indexed in `r27-boundary-evidence-hashes.json` after final report writing.

**Owner review remains required after this source-only verification. Ordinary-web/browser acceptance, proxy ingress admission, actual service wiring, generated document layout, independently verified report-method evidence and full interruption/restart/retirement behavior remain unaccepted. No operational activation is authorized.**

## Preserved pre-boundary checkpoint — historical evidence only

The approved nine-file amendment and thirteen new source files are implemented. **R2.7 remains IN PROGRESS**, with ordinary staging HTTP integration blocked by an additional protected boundary file omitted from the approved inventory. That file has not been amended or bypassed. R2.6 remains **PARTIAL — ACCEPTANCE DEFERRED**; the historical upstream HTTP 500 remains unresolved. Recommended accepted core completion remains **70% (+0 percentage points)**.

No staging runtime was provisioned or started. No HTTP/browser acceptance runner, notification custodian command or operational service was executed. No financial algorithm, settlement/withdrawal execution, provider operation, schema, activation manifest or historical release pin was changed. No commit, push, reset, deployment or XLipa Store work occurred.

## Exact implementation inventory

These nine existing files were amended in this implementation:

| File (relative to XLipa) | Change |
|---|---|
| backend/app/Staging/StagingCapability.php | Allow only the eleven new P10 actions alongside the existing exact action lists |
| backend/app/Staging/StagingServiceProvider.php | Register P10 provider only when a signed-program artifact is present; provider then verifies the complete program/runtime |
| backend/app/Staging/StagingIdentity.php | Include p10-control.php and the two unchanged P10 views in release hashing |
| backend/app/Actions/Payments/MockPaymentLedger.php | Narrow independently verified P10 read/admin_read guard alternatives; no posting, projection or calculation change |
| backend/app/Actions/Payments/LedgerLifecycle.php | P10 read guard alternative only; all financial mutation guards retained |
| backend/app/Actions/Payments/FictionalFundsEvidence.php | Allow existing fictional evidence-key construction within current verified P10 read scope for lifecycle validation |
| backend/app/Actions/Payments/MerchantAnalytics.php | Nullable report-only evidence composition; capture/attest deny without evidence, and reports deny stored method evidence they cannot verify |
| backend/tests/Feature/P10NotificationsReportsTest.php | Preserve existing assertions; add null-evidence mutation denial and stored-attestation report denial/normal verification checks |
| backend/tests/Feature/StagingFinancialCompatibilityTest.php | Add P10 default-denial and disjoint R2.5/R2.6 authority checks |

These thirteen source files were added:

| File | Purpose |
|---|---|
| backend/app/Staging/StagingP10Authority.php | Signed program, exact request/action/input binding, current owner/Chief claims and reserved admission revalidation |
| backend/app/Staging/StagingP10Middleware.php | One-use audited downloads/preferences, exact request validation, command outcome handling, scoped service invocation |
| backend/app/Staging/StagingP10ServiceProvider.php | Verified staging-only middleware registration |
| backend/app/Staging/StagingP10Services.php | Same-store composition of existing P10 services, denied payment provider, scoped container binding restoration |
| backend/app/Staging/StagingP10PaymentAdmission.php | Current same-merchant owner read only |
| backend/app/Staging/StagingP10LedgerAdmission.php | Current owner read or independently scoped Chief admin_read only |
| backend/app/Staging/StagingP10FundsAdmission.php | Read/admin_read only; no destinations or financial mutations |
| backend/app/Staging/StagingP10NotificationTransport.php | Exact-fixture local recorder; no network adapters |
| backend/app/Staging/StagingP10Custodian.php | Future signed program/custody provisioning, precise grant issuance, bounded CLI sweep/attempt execution |
| scripts/p10-control.php | CLI-only custodian entrypoint with generic failure output and no automatic retry |
| backend/tests/Feature/StagingP10IntegrationTest.php | Signed action/binding tests, durable replay/clock/revocation fixtures, role/conflict checks and default denials |
| scripts/Test-P10.cjs | Prepared sequential HTTP acceptance; explicitly gated by separately authorized runtime ID; never provisions or sweeps/delivers |
| scripts/Test-P10-Browser.cjs | Prepared isolated-profile browser checks at 1440/768/390 widths with origin interception; never provisions a runtime |

The pre-existing 23-line amendment in `FunctionalMerchantDeveloperTest.php` was preserved. It was already separately authorized and was not expanded. The working tree therefore shows ten modified tracked PHP files, not an unauthorized tenth implementation file. Reporting documents and ignored recovery evidence are separate from the source inventory.

## Implemented actions and boundaries

M is the exact signed merchant, S/E/D are exact source/event/delivery UUIDs. These routes already exist; the new middleware wraps their existing controller and services. No route definitions or views were replaced.

| Signed action | Existing route or CLI resource | Authority/effect |
|---|---|---|
| r27.reports.read | GET /merchants/M/reports | Current approved owner; report read with exact filters |
| r27.reports.export | GET /merchants/M/reports/export/{csv,pdf,xlsx} | Owner; one-use download audit mutation |
| r27.notifications.read | GET /merchants/M/notifications | Owner; history only, empty query |
| r27.preferences.update | POST /merchants/M/notifications/preferences | Owner; one-use preference append, CSRF, exact Origin and existing throttle |
| r27.documents.payment | GET /merchants/M/documents/payment/S | Owner; one-use retained PDF/download audit |
| r27.documents.settlement | GET /merchants/M/documents/settlement/S | Owner; one-use retained PDF/download audit |
| r27.documents.notification | GET /merchants/M/notifications/E/document | Owner; one-use advice/payout PDF/download audit |
| r27.chief.reports.read | GET /admin/reports | Current non-conflicted Chief; existing application scope plus exactly signed M financial/notification scope |
| r27.chief.reports.export | GET /admin/reports?format={csv,pdf} | Same Chief/scope; generated read export |
| r27.notifications.sweep | CLI /r27/merchants/M/notifications/sweep | Independently admitted custodian/current owner; one-use outbox/digest sweep |
| r27.notifications.attempt | CLI /r27/merchants/M/notifications/deliveries/D/attempt | Same custodian/owner; one-use exact D and signed simulated outcome |

Authority binds issuer, namespace, runtime, generation, release, store, actor, auth/email versions, merchant, action, exact resource/method, flat input digest, membership/application/profile or Chief role snapshot, and real-clock expiry. TTL is bounded at 300 seconds and cannot outlive the runtime. Duplicate/aliased/nested/unknown claims and HEAD bypasses are rejected. Raw decoded query values are preserved for the existing report form, including blank optional dates that Laravel normalizes to null; disagreement with parsed values other than that exact empty-value normalization is rejected. Reserved validation also checks the controller query still equals the signed decoded values. Chief read cannot confer owner, financial mutation or delivery rights. Membership history, merchant creation and application submission conflicts exclude Chief financial scope. Existing payment approval/submission-evidence checks remain reserved inside merchant accounting transactions.

Mutating actions, including audited GET downloads, require random 32-hex one-use commands recorded in admission.sqlite. Nested validation verifies the already consumed capability without consuming twice. Command state is retained; interruption after begin is unresolved, and grant replacement does not discard unresolved commands. Fresh download admission may return identical immutable content with another audit entry. Session/authentication restoration is explicit around CLI execution; request-local service bindings are restored in finally, including pre-existing bindings.

## Reused services, notifications and documents

`MerchantFinancialReports`, `MerchantAnalytics`, `MerchantNotificationService`, `MockPaymentLedger`, `LedgerLifecycle`, `FinancialReportExport`, existing P10 schema statements, `P10ReportingController` and both existing P10 views remain the implementation. The new code composes them over the verified fictional financial store; it adds no ledger formula or provider execution.

Notification transport is a local recorder, not a mail/SMS/webhook adapter. Its runtime/store/command/delivery identity and simulated outcome are bound to independent admission. Recipients come only from the pinned fictional registry: @example.test email, exact reserved synthetic SMS fixture, owner identity match and fictional marker. Cipher custody is independently generated and checked against the existing key domains. Recorder evidence contains hashes and fictional labels rather than message bodies or contact values. Existing policy remains payment EMAIL only; withdrawal EMAIL and SMS; zero merchant notification fees. Existing claim/retry/lease and accepted-versus-delivered semantics are reused.

Advice cannot claim completed payout. Payout documents continue through existing lifecycle projection and same-merchant sealed payout-journal/withdrawal validation, including amount, destination mask, evidence ID and occurrence time. A callback or self-consistently hashed notification event is insufficient. PDF content/hash retention, append-only constraints and download audit remain unchanged.

**Report-only analytics limitation:** absent AnalyticsEvidence permits reports containing no stored method attestations. If stored method attestations require verification, reporting fails closed with 503. It neither silently reclassifies those methods as Unknown nor accepts unverified evidence. Normal evidence-backed analytics remains unchanged and tested. The approved nullable-dependency amendment does not authorize a new staging attestation/verifier privilege; supporting that additional report dataset needs an independently reviewed design if required for acceptance.

## Verification and runtime evidence

PHP 8.5.13 is available at the previously approved Herd path. The earlier owner-review finding of an unavailable executable was caused by restricted filesystem access; a scoped executable check corrected it. No PHP installation, replacement or system change occurred. Installed package metadata identifies Laravel 13.35.0, PHPUnit 12.5.38 and Pint 1.32.1.

| Check | Result/evidence |
|---|---|
| Initial two focused files | PASS: 18 tests, 961 assertions; r27-approved-focused-first.log/xml |
| Initial new isolated security tests | PASS: 5 tests, 136 assertions; r27-approved-isolated-first.log/xml |
| Expanded role test first run | ERROR: stale in-memory merchant model; original evidence retained in r27-approved-isolated-final.log/xml |
| Corrected expanded isolated suite | PASS: 6 tests, 198 assertions; r27-approved-isolated-corrected.log/xml; refresh test models, no assertion removal |
| Stable isolated suite including blank-date parsing | PASS: 7 tests, 204 assertions; r27-approved-isolated-stable.log/xml |
| Final isolated suite including exceptional scope restoration | PASS: 8 tests, 224 assertions; r27-approved-isolated-restoration.log/xml; shared, resolved non-shared, unresolved and unbound services retain their prior semantics |
| Final focused files and affected regressions | PASS: 159 tests, 5,245 assertions; r27-approved-focused-and-affected.log/xml |
| Required Pint | Ran --dirty --format agent and explicit new-file formatting; evidence in r27-approved-pint-*.log |
| PHP syntax | Approved changed/new PHP files passed explicit lint; protected verifier performs the full syntax pass |
| Node source syntax | PASS: node --check for both prepared acceptance runners; no script main/HTTP/browser execution |
| Unchanged protected verifier | PASS: frozen pins 29, manifests 3, INT-05 pins 4, isolation guards 4, syntax 315 files, non-mutating Pint 15 files, functional 33/971 and bounded regression 546/4,910; source preservation PASS; r27-approved-protected-verifier-process.log |
| Complete comprehensive regression | Recovered completed PASS: 1,559 tests, 1,558 passed, 24,706 assertions, zero errors/failures, one explicit opt-in skip; r27-approved-comprehensive-final.log/xml |
| Ordinary staging HTTP/browser and new runtime/program provisioning | NOT AUTHORIZED / NOT RUN |

Final focused breakdown: FunctionalMerchantDeveloperTest **11 tests / 537 assertions**; P10NotificationsReportsTest **8 / 472**. Affected regressions **140 / 4,236**: StagingDeveloperIntegrationTest 29/80; R26AcceptanceClosureTest 18/801; FunctionalFinancialLedgerTest 50/2,458; FunctionalSettlementWithdrawalTest 8/372; MerchantAnalyticsTest 7/361; StagingFinancialSchemaTest 26/47; StagingFinancialCompatibilityTest 2/117. All have zero errors and zero failures.

The first protected-verifier launch was blocked by the machine's PowerShell script execution policy, before the verifier ran (`r27-approved-protected-verifier.log`). The unchanged script was then launched with a process-only execution-policy flag. No persistent execution-policy setting or system configuration was changed; the original launch failure was retained.

The earlier protected verifier passed before the final parser/restoration corrections in four **new, unpinned** P10 authority/middleware/services/test files. It remains historical evidence, not final-source verification. The owner-directed final-source execution is recorded separately below. No frozen pin, isolation guard, protected manifest or verifier source was amended.

One initial comprehensive attempt was intentionally interrupted when static review identified the resolved non-shared container-binding edge case. It emitted no captured stdout/completed JUnit summary before interruption; `.recovery/r27-approved-comprehensive-interrupted-status.txt` records the interruption and no PASS is claimed. The final source preserves non-shared factories instead of converting them into singleton instances; the exceptional-exit test verifies this correction. The final comprehensive attempt uses distinct `r27-approved-comprehensive-final.log/xml` evidence.

Isolated signing/replay tests use ephemeral test keys and a temporary admission-only SQLite fixture. They do not provision a StagingRuntime, read the staging trust directory, or claim ordinary HTTP execution. Existing Laravel feature tests remain under the reviewed isolated bootstrap, in-memory databases, array mail and disabled network functions. Positive signed runtime/program custody and end-to-end middleware/service wiring remain acceptance work; the isolated results do not certify those paths.

## Additional protected amendment required — NOT IMPLEMENTED

Static review establishes that `backend/app/Staging/StagingBoundary.php` has an explicit global path allowlist with no P10 routes. Its GET whitelist admits dashboards, onboarding and existing R2.4/R2.5/R2.6 surfaces; neither merchant reports/documents/notifications nor /admin/reports is included. It rejects those requests before P10 web middleware can run. It also overwrites response Referrer-Policy and CSP, which would weaken the P10 attachment response policy if route admission alone were added.

This file was omitted from the approved inventory. It remains unchanged. There is no middleware ordering trick, alternate route or global permission bypass to work around it.

**Exact proposed additional source inventory: one existing file, `backend/app/Staging/StagingBoundary.php`. No new action, route, role, store, provider or operational privilege.** Proposed change:

1. Recognize P10 only after `StagingP10Authority::runtime()` successfully verifies the current signed runtime/program and pinned artifacts, and strict request parsing plus `action()` and `input()` identify an approved HTTP action and valid input grammar. `enabled()` alone checks file existence and is insufficient. Do not admit CLI actions, arbitrary prefixes, HEAD or additional methods. Exact grant/tenant/payload/one-use validation remains in P10 middleware before the controller.
2. Add only this exact P10 predicate to the existing global allowlist OR expression. Preserve all other global origin, fictional identity, financial, egress and method restrictions.
3. Preserve no-referrer for P10, as already required for developer responses. Preserve `default-src 'none'; sandbox` on P10 attachment responses rather than overwriting it with the HTML CSP. Retain the existing strict HTML CSP and staging banner for P10 HTML, and all existing no-store/noindex/nosniff protections.
4. Add coverage within the already approved `StagingP10IntegrationTest.php` and `StagingFinancialCompatibilityTest.php`; do not amend existing protected tests or regenerate expected historical hashes. Re-run only affected isolated checks and the unchanged verifier, then comprehensive regression after that source is stable. Ordinary HTTP still requires separate runtime/HTTP authorization.

Approval of this one-file amendment is requested as a source-only follow-up. No implementation of it has occurred. The Four-Worker infrastructure freeze and operational NO-GO restrictions remain active.

The exact proposed boundary edits are:

```php
// Alongside the existing developer predicate; no command consumption here:
$p10 = false;
if (StagingP10Authority::covers($request->getPathInfo())) {
    try {
        StagingP10Authority::runtime(); // Full signature/runtime/release/pin verification.
        $input = StagingP10Authority::requestInput($request);
        $action = StagingP10Authority::action($request->getPathInfo(), $request->method(), $input);
        StagingIdentity::check($action !== null);
        StagingP10Authority::input($action, $input);
        $p10 = true;
    } catch (\Throwable) {
        abort(403, 'Independent fictional P10 admission is unavailable.');
    }
}

// Replace only the allowlist condition:
abort_unless($allowed || $onboarding || $payments || $funds || $developer || $p10, 403, 'This capability is unavailable in staging.');

// Replace only the Referrer-Policy selection:
$response->headers->set('Referrer-Policy', ($developer || $p10) ? 'no-referrer' : 'same-origin');
```

For the existing CSP assignment, wrap the existing developer-versus-HTML expression in an outer condition: `($p10 && $response->headers->has('Content-Disposition')) ? "default-src 'none'; sandbox" : (EXISTING_CSP_EXPRESSION)`. Both existing CSP strings stay byte-for-byte unchanged inside that expression. All other boundary code stays unchanged. This is a proposed patch description, not executed PHP or an applied source edit.

The exact affected routes are the nine HTTP action rows above: GET merchant reports, report export in csv/pdf/xlsx, notification history, payment/settlement source documents, notification-event documents, GET Chief reports with no query or exactly format=csv/pdf, and POST notification preferences. Sweep and attempt remain CLI-only. Malformed merchants, UUIDs, export formats, trailing paths and methods are excluded by the existing action parser and route constraints; grants must still match the exact resource and signed input.

Ordering remains: the global boundary (prepended by `StagingRuntime`) verifies the signed program and permits only that narrow route shape; the existing web stack establishes session/CSRF context; appended P10 middleware verifies the actor, signed grant and exact input, consumes any one-use command, starts command state, installs scoped services, then invokes the existing route/controller stack. Existing route authentication, active/verified status, merchant resolution, gates and throttles remain in place. No middleware reordering is proposed. Boundary inspection never calls `authorize`, consumes a command or creates business rows. Nested service checks validate the already claimed capability. Exceptions after begin retain unresolved state and restore bindings in finally; failed/uncertain commands are never automatically replayed. End-to-end ordering remains a required future acceptance check.

Operational requests retain the boundary's cli-server/nonconsole/nontesting and exact-origin prerequisites. Missing, forged, expired, revoked, wrong-runtime/release/store/generation programs and changed pinned files fail signed validation; a present file, session or bearer is insufficient. An unsigned request against a valid program may reach P10 middleware but cannot reach a controller or service operation without its exact signed grant. Existing fictional-contact and egress restrictions remain unchanged. Boundary response wrapping must preserve no-referrer, attachment sandbox CSP, no-store/private, noindex/nofollow and nosniff; HTML retains the existing CSP and fictional banner. Test error responses as well as successful exports; this proposal does not claim that future response behavior has already been demonstrated.

Required amendment tests: valid program plus missing/invalid grant; absent/forged/stale program and changed custody/registry/view/control pins; unsupported HEAD/POST/CLI paths and malformed resources; duplicate, nested, altered, unknown and extra query/body fields; wrong Origin/CSRF; stale/nonowner/cross-tenant/conflicted-Chief identity; audited-GET replay and interruption after begin; no business mutations on denial; exact security headers on HTML, each attachment format and errors; preserved binding semantics and command outcomes. Compare all existing R2.4–R2.6 action maps/route decisions with P10 absent and present, including allowed historical actions and denied financial/provider/developer escalation. Current source diff leaves those authority implementations and the boundary unchanged; current compatibility/default-denial tests provide bounded regression evidence, not proof of a boundary patch that has not been implemented. The future patch must add that differential proof and pass unchanged protected verification.

## Owner-directed final-source verification

The existing comprehensive run is **completed**, not active, failed or interrupted. Its closed JUnit XML and agent completion log agree: **1,559 tests, 1,558 passed, 24,706 assertions, zero errors, zero failures, one skipped**. XML suite time is 1,443.981357 seconds; the agent log records 1,444,493 ms. The skip is `SafeBrowserDemoExportTest::test_export_safe_browser_demo`, which requires an explicit owned `XLIPA_DEMO_EXPORT` directory; none was supplied. No duplicate comprehensive run was started. No original comprehensive process exit marker was found, and no exit code has been reconstructed. Completion is established by the complete XML and passed agent log. Process-command-line inspection through CIM was denied; this does not invalidate the completed artifacts. Only existing php-cgi services were observed during initial recovery; none was changed.

All **23/23** enumerated final-source hashes match the preserved pre-comprehensive `r27-approved-final-stable-source-hashes.json`, including parser/restoration corrections. Current hashes are separately saved in `r27-owner-final-source-hashes.json`. Git inventory remains nine approved modified implementation/test files, thirteen approved additions, plus the separately preserved developer-test amendment. Reporting documents are separate. The global boundary, protected verifier, routes and both P10 views match HEAD. No application or test source was changed during this continuation. The snapshot certifies its enumerated paths; it is not a claim to have traversed inaccessible staging custody.

The final-source affected/R2.7 run and protected-verifier execution have distinct `r27-owner-final-focused.*` and `r27-owner-final-protected*` logs, XML where applicable, and native exit markers.

| Final-source execution | Actual result |
|---|---|
| Affected plus R2.7 isolated batch | **FAIL, exit 1:** 167 tests, 166 passed, 5,437 assertions, one failure, zero errors. Nine classes passed: 149 tests / 4,668 assertions, including R2.7 8/224 and P10 8/472. R26AcceptanceClosureTest had 18 tests / 769 assertions and one setup failure. |
| Failed case isolated diagnostic recheck | **PASS, exit 0:** 1 test / 48 assertions; `r27-owner-r26-failure-recheck.log/xml` and native exit marker. This does not erase the failed batch. |
| Entire R2.6 class sequential diagnostic recheck | **PASS, exit 0:** 18 tests / 801 assertions; `r27-owner-r26-class-recheck.log/xml` and native exit marker. All requested classes have successful final-source executions across the batch and recheck; no clean combined-batch pass is claimed. |
| Unchanged protected verifier on final source | **PASS, exit 0:** frozen pins 29; manifest digests 3; INT-05 pins 4; isolation guards 4; PHP syntax 315 files; non-mutating Pint 15 files; functional 33 tests / 971 assertions; bounded regression 546 / 4,910; source preservation PASS. |
| Recovered unfiltered comprehensive execution, matching final source | **PASS:** 1,559 tests, 1,558 passed, 24,706 assertions, zero errors/failures, one opt-in skip; original native exit marker unavailable. |

The new batch failure is `R26AcceptanceClosureTest::test_signed_future_and_stale_timestamps_reject_and_receiver_work_rolls_back_with_receipt`: email-verification setup in `MerchantOnboardingJourney.php:65` expected a redirect and received 503, before webhook timestamp/receipt assertions were reached. The identical single case passed on immediate isolated recheck. Cause is **unproven**; concurrency, environment or application timing must not be asserted as the explanation without exception evidence. The isolated bootstrap uses null logging, so the generic 503 alone does not establish the underlying exception. No application source or assertion was changed to obtain a pass. This fresh failure remains an acceptance risk even though the recovered comprehensive execution passed.

The recovery-only `r27-owner-binding-probe.php` passed **12 cases**, covering normal return and thrown callback for an existing instance, resolved/unresolved singleton, resolved/unresolved non-shared factory and unbound service. Binding definitions, singleton identity, factory freshness and unbound state are preserved. Its log and native exit-0 marker are retained. Together with the unchanged isolated exception regression and finally-based implementation, this verifies restoration without converting factories into shared instances. This probe does not provision a runtime or exercise HTTP service composition.

Available report composition remains ordinary financial/lifecycle reporting and exports whose selected analytics rows require no stored method-attestation verification; notification history and independently validated document paths retain their existing contracts. Report/analytics exports requiring stored method verification fail closed with 503 when AnalyticsEvidence is absent; capture and attest also deny before evidence use or writes. No substitute signatures or Unknown reclassification are generated. Default ordinary application service bindings still deny P10 with 503; report-only composition does not globally enable reporting. Chief report composition uses its signed merchant context and existing redaction, but live signed HTTP wiring remains unaccepted.

Strict raw query/form parsing rejects duplicate decoded keys, aliases, nested names, altered parsed values and unexpected fields. Exact blank-to-null normalization is the sole tolerated parsing normalization; raw blank values are restored for controller use. Signed digests bind the canonical allowed values, and reserved checks detect controller-query drift. The final-source tests cover these parser corrections. Financial formula/posting/projection source remains unchanged apart from approved read-admission guards; provenance checks are not relaxed. Synthetic failure regressions do not establish the cause of historical R2.6 request 93.

Historical failed, interrupted and successful executions remain separate. `r27-owner-recovered-evidence-hashes.json` preserves hashes and sizes of the recovered r27-approved artifacts, including empty interrupted XML, final XML/logs and earlier snapshots; `r27-owner-comprehensive-recovery.json` records the recovery conclusion. Fresh historical checks report **zero mismatches across 265 and 108 evidence entries**, with overlapping coverage, in `r27-owner-final-integrity.json`. Fresh comparison of 1,593 baseline entries finds only the same seven approved application-file differences, recorded in `r27-owner-final-baseline-comparison.json`. No historical artifact was overwritten. New generated test outputs do not certify PDF/XLSX visual layout.

## Historical integrity and remaining acceptance

`r27-approved-integrity-review.json` compares 1,593 baseline entries. Only the seven authorized application paths differ; no other enumerated source/history path changed. Preserved historical evidence manifests show zero mismatches across 265 and 108 entries (overlapping coverage). Historical source snapshots are retained as historical expectations; approved new source is not misrepresented as matching the old release. Frozen manifests and the protected verifier remain unchanged. Earlier inaccessible staging trust/runtime directories were not traversed by these comparisons.

Original focused runs and the expanded-suite failure are preserved under distinct filenames. Tests refresh their existing generated P10 PDF/XLSX artifacts; those outputs are not a replacement for historical R2.6 evidence. New visual review of generated exports is not claimed by the test pass.

The final source snapshot is `.recovery/r27-approved-final-stable-source-hashes.json` (23 entries: the nine amended files, thirteen additions and the preserved developer test amendment). Earlier snapshots remain separately available. The first comprehensive attempt had zero source drift before it was stopped; final post-run comparison is recorded with the completion evidence.

Remaining acceptance: review the exact one-file boundary proposal before implementation; investigate the newly observed intermittent R2.6 setup failure; resolve the report-only method-evidence limitation if acceptance requires that dataset; obtain separate authorization for a fresh disposable runtime/program and sequential ordinary HTTP/browser checks; inspect generated PDF/export artifacts; verify signed-program tampering, runtime custody, command interruption and recorder/restart behavior end to end. No new R2.6 saturation burst or uncertain financial-command replay is included. R2.7 remains **IMPLEMENTATION IN PROGRESS — FINAL PASS WITHHELD**; R2.6 remains **PARTIAL — ACCEPTANCE DEFERRED**. No staging generation, ordinary HTTP acceptance, topology change, real notification/payment service, operational database/credential access, commit, push, reset, deploy or Store work occurred during this continuation.

The source work and isolated results do not close R2.7 acceptance or R2.6. Recommended and currently accepted completion: **70% (+0 percentage points)**.
