# R2.7 consolidated owner review — 11 December 2026

R2.7 remains IN PROGRESS. R2.6 remains PARTIAL — ACCEPTANCE DEFERRED. Accepted XLipa core completion remains **70% (+0 percentage points)**. This document proposes an amendment; it does not implement or activate it.

## Authorized work and test results

Preserved the existing amendments to `backend/tests/Feature/FunctionalMerchantDeveloperTest.php` (one added test, 23 lines) and `backend/tests/Feature/P10NotificationsReportsTest.php` (three added tests, 56 lines). No assertions were weakened and no application source was changed during this review.

| File | Current coverage | Fresh execution |
|---|---|---|
| FunctionalMerchantDeveloperTest.php | 11 tests; added synthetic post-admission callback failure checks quota retention, restored authentication/session, unchanged ledger postings and a subsequent successful read | BLOCKED before PHPUnit started |
| P10NotificationsReportsTest.php | 7 tests; added ordinary-route fail-closed binding, all merchant report/document/preference routes denied to another tenant with unchanged durable rows, CSRF, extra claims, pending-payment document denial, stable confirmed PDF and download audit/header checks | BLOCKED before PHPUnit started |

PHP is absent from PATH. The PHP 8.5 executable recorded by the existing verification scripts, `C:/Users/hp/.config/herd/bin/php85/php.exe`, is unavailable. Targeted searches of the usual installation locations found no replacement. Neither Pint nor PHPUnit executed. A shell exit code of zero from the attempted pipeline is **not** a test pass: PowerShell reported command-not-found before invoking PHP. No runtime was installed or infrastructure changed. `git diff --check` passed.

The preserved `.recovery/r27-m1-focused.log` reports 48 passing tests and 1,111 assertions in 47,336 ms. It is historical evidence only; it does not certify the current two files or identify their individual results. The repository-requested `testing-best-practices` skill was not found in the available skills/catalog or searched skill locations. No substitute skill was invented.

The smallest pending execution is these two files together under the existing isolated bootstrap and network-disabled PHP options. Follow once with the affected existing suites: `StagingDeveloperIntegrationTest`, `R26AcceptanceClosureTest`, `FunctionalFinancialLedgerTest`, `FunctionalSettlementWithdrawalTest`, `MerchantAnalyticsTest`, `StagingFinancialSchemaTest`, and `StagingFinancialCompatibilityTest`. Run Pint on the authorized test changes with the repository's required `--dirty --format agent`. No repeat load burst is part of this work. Test bootstrap and TestCase were inspected: working environment files are excluded, databases are in-memory SQLite, mail is array-backed, and stray Laravel HTTP requests are prohibited.

## Bounded R2.6 investigation

`MerchantDeveloperTools::api()` validates the bearer, scope and current authority, then commits a transaction incrementing `api_rate_windows`. Only afterward does it invoke the requested callback through `withCapabilityGuard`. Its `finally` restores authentication and session contents. Consequently a later callback exception does not roll back the earlier committed quota increment. The added test deliberately injects a RuntimeException at this boundary. It injects no SQLite lock failure and exercises neither the historical proxy nor its PHP worker.

The established P9 integration document says requests are limited to 120 per credential per minute; the R2.6 integration document says each credential permits 120 requests per fixed minute, durable across restarts. The approved R2.6 proposal calls for 120 accepted requests followed by 429. None specifies refunding quota after downstream failure. The executable contract therefore counts requests that pass the quota admission transaction, including requests whose later work fails; it does not count successful responses alone. Requests rejected before that transaction are not counted, and failure of the quota transaction itself cannot be inferred to have committed. This behavior is consistent with the documented request quota. No quota defect is established. A stronger claim about the original designer's intention is unsupported by the wording alone.

Historical request 93 remains an upstream HTTP 500 of unproven cause. No response body, exception or per-request commit evidence establishes whether it reached quota commit or failed later. The historical final quota count is not proof of this synthetic failure mode. No historical HTTP reproduction, new saturation test, operational store access or credential access occurred.

## Existing P10 integration map

All listed routes already exist in `backend/routes/web.php` and dispatch to `backend/app/Http/Controllers/P10ReportingController.php`. They retain web/session authentication, active-authentication checks and verification; merchant routes retain `ResolveMerchantContext` and the `manageVerification` gate, while Chief routes retain Chief authorization. Existing services are reused, not rebuilt.

| Existing authenticated route | Controller → existing service | Actual durable effect |
|---|---|---|
| GET `/merchants/{merchant}/reports` | reports → MerchantFinancialReports::report → MerchantAnalytics, MockPaymentLedger, LedgerLifecycle | Report only; no business-record mutation |
| GET `/merchants/{merchant}/reports/export/{format}`; csv/pdf/xlsx | export → MerchantFinancialReports::export → FinancialReportExport | Appends p10_downloads |
| GET `/merchants/{merchant}/notifications` | notifications → MerchantNotificationService::history | History only; does not sweep or deliver |
| POST `/merchants/{merchant}/notifications/preferences` | preferences → MerchantNotificationService::preferences | Appends preference history; existing CSRF and throttle:10,1 |
| GET `/merchants/{merchant}/documents/{kind}/{source}`; payment/settlement, UUID source | evidenceDocument → MerchantFinancialReports::document | May create retained p10_documents; appends p10_downloads |
| GET `/merchants/{merchant}/notifications/{event}/document`; UUID event | document → MerchantNotificationService::document | May create retained advice/payout PDF; appends p10_downloads |
| GET `/admin/reports`; optional format=csv/pdf | chief → scoped application/audit query; optionally chiefHistory and LedgerLifecycle::chiefOverview | Redacted read/export; no p10_downloads append in current Chief implementation |

`NotificationSchema` and its completion statements are already included by `FinancialSchema`. `MerchantNotificationService` already implements preferences, event sweep, digest cutoffs, retries, delivery audit, advice and payout documents. `NotificationTransport` defaults to `DeniedNotificationTransport`; the tests use an in-memory fake. Existing report/document rendering and views (`resources/views/merchants/p10.blade.php`, `resources/views/admin/p10.blade.php`) remain in use. Ordinary service bindings currently fail closed with 503. Current signed staging authorities do not admit P10 execution. Additional blockers include explicit CLI/testing gates in ledger/lifecycle/evidence paths and AnalyticsEvidence construction.

## Exact proposed protected-contract amendment

Approval is requested only for the following bounded implementation surface. No implementation has been applied. Paths below are relative to XLipa. If implementation reveals another required path or a wider privilege, return with a revised proposal before changing it.

### Existing files requiring amendment

| File | Exact scope |
|---|---|
| backend/app/Staging/StagingCapability.php | Add only StagingP10Authority::ACTIONS to the signed action allowlist; preserve signature, clock, expiry, revocation and command checks |
| backend/app/Staging/StagingServiceProvider.php | Register StagingP10ServiceProvider only when the independently signed r27 program exists and verifies; retain all egress denials |
| backend/app/Staging/StagingIdentity.php | Include scripts/p10-control.php and both existing P10 views in source release hashing; new app PHP files already enter the existing recursive source hash |
| backend/app/Actions/Payments/MockPaymentLedger.php | Add exact R2.7 merchant-read and Chief admin-read admission alternatives at existing guards, including reserved revalidation; retain all posting/source/projection logic |
| backend/app/Actions/Payments/LedgerLifecycle.php | Add exact R2.7 read admission alternative only; no settle/withdraw/dispatch/event/reconcile admission or financial calculation changes |
| backend/app/Actions/Payments/FictionalFundsEvidence.php | Permit construction with existing fictional R2.5 keys only inside verified R2.7 read scope for independent lifecycle validation; no new signing endpoint or key issuance |
| backend/app/Actions/Payments/MerchantAnalytics.php | Make the evidence constructor dependency nullable for report-only composition; explicitly deny attest when absent before any evidence access. R2.7 supplies null, so AnalyticsEvidence and its CLI-only constructor/signing contract stay unchanged |
| backend/tests/Feature/P10NotificationsReportsTest.php | Retain all assertions; add absent-attestation-dependency denial and independent provenance/security regressions |
| backend/tests/Feature/StagingFinancialCompatibilityTest.php | Assert unchanged R2.4–R2.6 permissions and P10 default denial |

No amendment to routes/web.php, P10ReportingController.php, existing views, financial schema JSON, migrations, protected activation manifests, staging-router.php, existing funds/developer authorities, provider registries or existing verification scripts is proposed. P10 request handling will wrap the existing routes and controller with request-local services; it will not replace their route definitions or duplicate business logic.

### New files

| New file | Purpose |
|---|---|
| backend/app/Staging/StagingP10Authority.php | Exact signed program/action validation, owner/Chief scope, request binding, nested-operation admission and CLI custodian validation |
| backend/app/Staging/StagingP10Middleware.php | Map the existing route/method pairs below, consume commands, enforce Origin/CSRF for preference POST, preserve command outcomes and scoped cleanup in finally |
| backend/app/Staging/StagingP10ServiceProvider.php | Install P10 middleware for verified program only; no global/operational financial bindings |
| backend/app/Staging/StagingP10Services.php | Request-local reuse of existing services over the verified same financial.sqlite; real clock, schema readiness, independent fictional evidence and denied payment provider; bind and restore p10 services/clock/Chief context around the existing controller |
| backend/app/Staging/StagingP10PaymentAdmission.php | Current same-merchant owner read only; no payment creation/query dispatch/confirmation |
| backend/app/Staging/StagingP10LedgerAdmission.php | Current merchant read / non-conflicted Chief admin_read only; reject post and reconcile |
| backend/app/Staging/StagingP10FundsAdmission.php | Current same-merchant read / Chief admin_read only; no destination or financial mutation authority |
| backend/app/Staging/StagingP10NotificationTransport.php | Fictional recorder; exact admitted attempt/delivery ID and fixture recipient only; no network APIs |
| backend/app/Staging/StagingP10Custodian.php | Provision signed r27 program/custody; issue exact read/one-use commands; execute only bounded notification sweep and fictional attempt |
| scripts/p10-control.php | CLI-only entry to that custodian; never included by HTTP router |
| backend/tests/Feature/StagingP10IntegrationTest.php | Positive/negative signed integration, admission and operational-absence tests |
| scripts/Test-P10.cjs | Bounded ordinary HTTP acceptance on separately approved disposable runtime; no saturation or real delivery |
| scripts/Test-P10-Browser.cjs | Responsive browser route/export/preferences evidence, redaction and console checks |

### Exact actions, roles and effects

Let M be the single signed ULID merchant, S a signed source UUID, E a signed event UUID, D a signed delivery UUID, and F an enumerated export format. No caller-selected tenant override is accepted.

| New action | Exact authenticated route or CLI resource | Permitted role | Business effect / command |
|---|---|---|---|
| r27.reports.read | GET /merchants/M/reports | Current approved active owner of M | Read; reusable exact-query grant |
| r27.reports.export | GET /merchants/M/reports/export/F; F=csv,pdf,xlsx | Same owner | Mutating download audit; one-use |
| r27.notifications.read | GET /merchants/M/notifications | Same owner | Read; empty query only |
| r27.preferences.update | POST /merchants/M/notifications/preferences | Same owner | Mutating preference append; one-use; CSRF, same Origin, existing throttle |
| r27.documents.payment | GET /merchants/M/documents/payment/S | Same owner | Mutating PDF retention/download audit; one-use |
| r27.documents.settlement | GET /merchants/M/documents/settlement/S | Same owner | Mutating PDF retention/download audit; one-use |
| r27.documents.notification | GET /merchants/M/notifications/E/document | Same owner | Mutating advice/payout retention/download audit; one-use |
| r27.chief.reports.read | GET /admin/reports, no query | Current Chief; signed M financial scope, no conflict | Read; scoped applications plus M redacted financial/notification aggregates |
| r27.chief.reports.export | GET /admin/reports?format=csv or pdf | Same Chief and M scope | Read-generated export; exact format binding; reusable grant |
| r27.notifications.sweep | CLI resource /r27/merchants/M/notifications/sweep | Independently admitted custodian acting for current owner | Mutating event/digest/outbox creation; one-use |
| r27.notifications.attempt | CLI resource /r27/merchants/M/notifications/deliveries/D/attempt | Same custodian/owner | Mutating fictional claim/result/audit; one-use, exact D and simulated outcome binding |

No HTTP sweep/attempt route, scheduler, public dispatch button, bearer P10 privilege, general admin/staff privilege or Store action is added. Chief admission does not grant merchant-owner or delivery rights. Chief's existing application query retains its authorized, non-conflicted application scope; financial/notification scope is exactly signed M, not all tenants. Reject merchants created by, ever held by membership of, or submitted by that Chief, following existing R2.5 conflict exclusions. Owner admission retains membership identity/epoch, profile version, current approved application and existing payment evidence/current authority validation; revalidate inside reserved transactions. Suspended/closed tenants, inactive/unverified/stale users and revoked memberships remain denied.

### Signed admission and one-use semantics

Use a separately issuer-signed `r27-program.json`, program `fictional-p10-r27-v1`, requiring the existing signed financial/funds programs and ready P10 schema. Runtime artifacts are new files within a **future separately approved disposable runtime**: r27-program.json, r27-custody.json, r27-recipients.json, r27-capabilities.json, and per-command state/fictional recorder evidence. No current runtime/manifest is amended in place.

Every grant binds namespace, issuer, runtime, generation, release, store, actor, auth/email versions, merchant, exact action/resource/method, issue/expiry, membership/application/profile or Chief role/conflict snapshot, and canonical input digest. Hash GET query fields including format/filters; hash POST fields excluding only _token. Reject unknown/nested/duplicate claims, wrong methods, extra query fields and resource mismatches. Signed program pins custody, recipient registry, P10 view hashes and control script. Real-clock expiry/rollback checks remain required. A boolean config flag, owner session, bearer token or service binding alone grants nothing.

All mutating actions, including audited GET downloads, carry independent random 32-hex one-use commands. Consume through existing admission.sqlite replay semantics before work; nested checks verify the claimed capability without consuming again. Use existing StagingCommandState for begun/completed/rejected/unresolved tracking, including exceptions. Lost/uncertain responses require a separately admitted read, not automatic replay. Fresh download admission can return the same immutable PDF while appending a new audit entry. Sweep business deduplication and delivery lease/retry rules remain independent of staging command IDs. Ordinary reads can update admission clock/revocation bookkeeping; 'read' in the table means no business-record mutation.

### Fictional transport and independent provenance

Provision an independent 32-byte notification encryption key, distinct from APP_KEY, issuer, financial evidence and webhook custody keys. Recipient mappings are signed fictional fixtures: email must end in @example.test; SMS must match an exact registry entry labelled fictional, never a caller-supplied or operational contact. The recorder opens no connection, never delegates to Laravel mail/SMS/webhooks, and validates runtime/store/action/delivery binding. Program absence, HTTP attempt, registry mismatch or wrong transport denies. Persist only bounded redacted attempt evidence; simulated acceptance is labelled separately from simulated delivery. Existing queue=null and global HTTP/notification egress denials remain.

Receipt authority is never derived from notification payload alone. Existing document validation must still match the same-merchant sealed payout journal, withdrawal, amount, masked destination, source/evidence ID and occurrence time, within existing independently verified lifecycle projection. Provider event receipt without completed reconciliation cannot produce a payout receipt. Withdrawal advice must say payout is not confirmed. Forged but self-consistently hashed notification payloads must fail if sealed provenance is absent or mismatched. Payment confirmation, settlement and payout remain distinct. Existing evidence verification, append-only retention, document hash validation, idempotent content and download audit stay unchanged.

### Required negative tests and acceptance

1. Missing/forged/expired/revoked/wrong issuer/runtime/release/store/generation grants; retired runtime; clock rollback; missing signed program or altered pinned custody/registry/view/control files.
2. Wrong route/action/method/query/body/source/format; replayed one-use commands including GET downloads; nested revalidation succeeds only for the already claimed capability; interrupted/uncertain commands are not re-executed.
3. Guest, unverified/inactive/stale session, nonowner, other merchant, revoked/changed membership/profile/application/evidence, staff/admin posing as Chief, conflicted Chief and Chief attempting owner/CLI actions. Compare durable rows and ledger position before/after denial.
4. Missing/wrong CSRF and Origin for preferences; unknown fields and invalid modes; no privilege from bearer alone. No leakage of emails, keys, destinations or ciphertext in ordinary/Chief views or logs.
5. Forged notification source with valid payload hash; mismatch of amount/time/reference/destination; pending payment; wrong document kind; cross-tenant source; unsealed/absent payout journal; event-before-reconciliation; corrupted retained document; no financial changes from sweep/delivery/export/download.
6. Fixture-only transport with sockets/cURL disabled; real-looking unregistered SMS/email rejection; at most existing bounded retries and leases; accepted versus delivered distinction; disabled preferences, daily/weekly EAT boundaries, no retroactive duplicates, stable immutable PDFs, safe CSV/XLSX/PDF and private response headers.
7. P10 cannot settle, withdraw, dispatch provider work, ingest payout events, post/reconcile ledger, create/query payments, attest methods, change attribution or invoke developer/webhook authority. Optional analytics evidence is absent only for report composition; attest denies rather than inventing method evidence.
8. Focused and affected regressions above, protected verifier unchanged, then separately approved sequential ordinary HTTP and responsive browser evidence. No real funds, delivery or saturation test is implied.

### Protected verifier and release impact

No matching frozen activation-manifest pin for the proposed application paths was found in `backend/database/activation` or `scripts/verify-isolated.ps1`; neither these manifests nor the verifier needs an amendment under this proposal. Existing isolation pins and historical source manifests remain immutable. New app source and changed guards change StagingIdentity::release automatically; explicitly add p10-control.php and P10 views to its release inventory. All old signed runtime capabilities remain tied to their old release and must not be repinned or silently reused. New runtime provisioning/HTTP execution requires separate approval because infrastructure remains frozen. Run the unchanged protected verifier after implementation; a mismatch must be investigated, never bypassed or repaired by regenerating historical expectations.

## Integrity, remaining work and decision

Only this review document and new r27 recovery snapshots were written in this session. The two pre-existing modified test files are preserved. No commits, pushes, resets, deployment, dependency installation, operational database/credential access, Selcom activation, real payment/delivery, financial algorithm change or XLipa Store implementation occurred. A source/history hash baseline and comparison are saved in `.recovery/r27-owner-authorized-integrity-before.json` and `r27-owner-authorized-integrity-after.json`. The baseline traversal reported access denied for `scripts/.staging`; that area was not inspected or certified. It did not prevent read-only comparison of the enumerated source/history paths.

Integrity comparison found **zero changes across 1,593 baseline entries**. Independent checks of the preserved historical manifests also found zero mismatches: 265 evidence entries, 27 source entries and 108 closure-evidence entries. These counts overlap and must not be summed as unique files. The inaccessible staging directory remains outside this certification.

Remaining R2.7 work: supply an available approved PHP 8.5 runtime; execute focused/Pint/affected regressions; approve this exact amendment; implement only the listed integration/gate files with negative tests; run unchanged protected verification; obtain separate disposable-runtime/HTTP authorization; collect sequential HTTP, export/document and responsive browser evidence; close acceptance only against demonstrated results. Generated document visual verification remains outstanding; this review created no new PDFs/workbooks and did not certify their visual layout.

**Owner decision requested:** approve or reject the exact protected-contract amendment above. Approval would authorize source implementation and isolated tests only. The infrastructure freeze, R2.6 deferral and all operational NO-GO restrictions remain in force.
