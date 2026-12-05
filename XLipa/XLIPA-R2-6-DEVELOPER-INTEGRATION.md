# XLipa R2.6 fictional developer integration

R2.6 connects existing P9 developer products to ordinary Laravel HTTP inside an independently signed disposable staging generation. The fixed origin is `http://127.0.0.2:18762`. There is no operational API base URL. Real payment providers, external webhook delivery and operational credentials remain disabled.

## Merchant controls

Open `/merchants/{merchant}/developer-products/credentials` after ordinary login and account verification. Owner authority, current approved application and submission evidence, merchant membership and separately signed staging admission are required. The developer navigation also provides API, QR, Pay Button, webhook and documentation pages and links to the accepted Payment Links tools.

Issue only the scopes needed: `links:read`, `links:write`, `payments:read`. Expiry is a future Unix-millisecond integer within 90 days. The rotation field accepts an existing same-merchant credential UUID; leaving it empty issues a new credential. Rotation revokes the old credential and issues its replacement atomically. Revocation is idempotent.

API tokens and webhook endpoint secrets appear only in the successful issuance response. They are never recoverable from subsequent pages. Store API tokens securely on the integrating server, never in a URL, widget, browser bundle, screenshot or analytics. API storage retains only the SHA-256 token digest and redacted metadata. Webhook secrets are encrypted using a separate synthetic custody key, independent of APP_KEY and provider/financial signing keys.

Management POSTs require actual Laravel CSRF, the exact same Origin, current owner authentication and a one-use independent command bound to the submitted fields. Management shares a named limit of 10 mutations per owner and merchant per minute. On an uncertain response, inspect the credential or endpoint list through a separately admitted read. Do not automatically repeat issuance or rotation; use an explicitly authorized revoke/replace action if a one-time secret was lost.

## Supported Merchant API

Prefix: `/fictional-api/v1/merchants/{merchant}`.

| Method and suffix | Scope | Result |
| --- | --- | --- |
| GET `/links` | `links:read` | Latest 100 links and latest 100 attempts for this merchant |
| POST `/links` | `links:write` | Existing fixed-amount Payment Link creation, without payment dispatch |
| GET `/payments/{reference}` | `payments:read` | Existing fictional payment state, without provider query or money movement |

Every request requires `Authorization: Bearer <one-time-test-token>` and `X-XLipa-Staging: <separately-issued-admission>`. Browser sessions never authenticate the API. No session cookie or CORS grant is issued. Query parameters and Origin headers reject. Independent admission binds the current runtime, release, generation, store, actor, merchant, action, exact method/resource and raw request body, plus the credential digest and idempotency key. A valid token alone grants no staging execution.

Example request, with placeholders only:

```http
POST /fictional-api/v1/merchants/{merchant}/links HTTP/1.1
Authorization: Bearer <one-time-test-token>
X-XLipa-Staging: <separately-issued-admission>
Idempotency-Key: merchant-order-example-0001
Content-Type: application/json
Accept: application/json

{"amount_tzs":12500,"currency":"TZS","description":"Fictional order"}
```

Only `amount_tzs`, `currency`, `description` and optional `expires_at` are accepted. Amounts must be integers from 1 through 1,000,000,000,000 whole TZS; currency is exactly `TZS`. Expiry uses Unix milliseconds. Bodies are limited to 4,096 bytes. Idempotency keys contain 16–80 ASCII letters, digits, underscores or hyphens. Existing description, expiry and merchant authority checks remain in force.

An identical retry uses fresh independent staging admission and the same merchant idempotency key to return the original link. Changing a payment field conflicts. Idempotency belongs to the merchant and survives credential rotation. Reusing the consumed independent mutation command is denied even when the business idempotency key is identical.

Each credential permits 120 requests per fixed minute. The quota is durable across server restarts. Revocation, expiry and current owner/evidence authority are checked again within reserved API mutations. Temporary request-local owner authentication is restored in `finally`; it does not establish a browser login.

Responses contain `api_version: "v1"` and `data`; errors expose a generic `error`. Relevant statuses are 401 invalid/expired/revoked bearer, 403 missing scope or independent authority, 404 unavailable resource, 409 conflict/stale state, 415 unsupported body, 422 invalid claims and 429 quota exceeded. A 503 or lost response requires status inspection before retry. Responses are private/no-store and no-referrer.

No payment execution/query, settlement, wallet credit, withdrawal, refund, credential administration or webhook administration API exists. API bearer authentication is distinct from outgoing webhook HMAC and independent custodian command signatures; there is no additional merchant HMAC request-signing protocol.

## Checkout and widgets

An API-created link enters the existing `/fictional-checkout/{public_token}` journey only after the custodian separately admits its persisted link and a customer session. Link creation cannot mint customer payment authority. Checkout reads the fixed amount, merchant and description from the stored link; customer input cannot override them.

Use the accepted Payment Links tools to associate `qr` or `button` with an existing same-merchant link, in `dynamic` or `reusable` mode. Existing routes and authority remain unchanged. QR images are generated locally; Pay Buttons are escaped plain links with `target="_blank" rel="noopener noreferrer"`. No remote renderer, script, iframe or secret is embedded.

Reusable links support independent customer sessions. Dynamic mode requires expiry and globally reserves at most one attempt, including direct checkout access. The same customer nonce returns its original payment reference without another provider dispatch. Mixed modes reject. Disabling or expiring the link prevents new checkout while preserving accepted historical status behavior.

Payment confirmation does not establish settlement. Accepted R2.5 settlement evidence, pooled reservations, withdrawal restrictions and operational zero availability remain independent of the developer API and webhook state.

## Fictional webhooks

The owner registers a synthetic HTTPS destination through the webhook page and receives its secret once. Destinations must use a DNS hostname and default port 443. Credentials, query strings, fragments, IP literals, private/reserved/CGNAT/mixed answers and IPv6 reject. Only the signed generation's synthetic DNS map is consulted; no real DNS or external connection occurs. The simulated pinned address is revalidated for every attempt.

The built-in synthetic host is `receiver.example.test`, for example `https://receiver.example.test/events`. Configuration does not contact or prove ownership of an external host. The endpoint cap is five total records per generation. Rotation means registering a replacement and disabling its predecessor; historical endpoint records are retained, so repeated replacements remain subject to that cap.

Explicit custodian sweep commands derive immutable `payment.confirmed` events only from existing `payment_confirmations`. Each endpoint enabled at event creation gets one unique delivery. Repeated sweeps do not duplicate events or deliveries; newly registered endpoints receive no automatic historical backfill.

Header contract remains `X-XLipa-Event`, `X-XLipa-Delivery`, `X-XLipa-Timestamp`, `X-XLipa-Signature`. The signature is `v1=` followed by lowercase hexadecimal HMAC-SHA256 over `timestamp + "." + exact_raw_body`, using the endpoint secret. Timestamps are Unix seconds. Receivers compare in constant time, enforce a 300-second tolerance, match the signed event id to the event header and validate schema/type/version before business work.

Deduplicate using the signed event id and body digest in the same durable transaction as business work. Identical duplicates acknowledge without processing; conflicting bodies reject; failed business work rolls receipt reservation back. Delivery ids are diagnostic. The existing isolated `MerchantWebhooks::accept` example verifies this contract; R2.6 adds no public receiver endpoint.

Only explicit custodian attempt commands drive the fictional recorder. A recorded simulated HTTP status is not an external acknowledgment. At most three attempts are allowed, with 2-second and 4-second backoff and a 60-second sending lease. Only simulated 2xx completes delivery. Redirects are never followed. Disabled endpoints suppress queued work; exhausted attempts require review. After an interrupted acknowledgment, inspect the durable claim and wait for lease expiry before a separately authorized recovery attempt. Receiver deduplication remains necessary for at-least-once delivery.

The generation's synthetic custody key survives an owned process restart. Missing, wrong or foreign-generation custody fails admission; there is no operational key custody or external worker. Durable recorder diagnostics retain event/body identity and signature-verification outcomes without plaintext secrets or full signing headers. Webhook actions never post financial journals or authorize settlement/withdrawal.

## Chief governance

`GET /admin/developer-products/{merchant}` requires current Chief authorization plus a separately signed grant for that exact merchant and resource. It provides redacted credential, widget, endpoint and delivery metadata. It contains no mutation controls or secrets. A grant for one merchant cannot inspect another, and Staff does not receive developer or financial privileges.

## Custodian operations

The approved `scripts/staging-control.php` is the CLI entrypoint. It verifies owned staging identity before opening its synthetic stores. The unchanged `staging.ps1` starts an existing `payments` or `funds` profile; R2.6 is separately enabled within that compatible generation.

| Operation | Arguments after operation | Purpose |
| --- | --- | --- |
| `developer-enable` | runtime | Create independent signed developer program and synthetic custody/DNS fixtures once |
| `developer-grant` | runtime, fictional owner/Chief email, JSON specification | Issue exact HTTP admission; API specifications identify credential UUID, never plaintext token |
| `developer-status` | runtime, optional merchant ULID | Redacted synthetic counts and merchant metadata |
| `developer-execute` | runtime, fictional owner email, JSON specification | Explicit signed confirmation sweep or fictional delivery attempt |

HTTP grant specifications identify `action`, `merchant`, `resource`, `method`, and either browser `input` without `_token` or exact API `raw` body. API grants also identify `credential` UUID and `idempotency`. Browser input is normalized to the framework's trimmed/empty-null form values before signing. Grants expire within ten minutes and never outlive their generation. Treat admission output as private staging authority.

Allowed execution actions are `r26.webhooks.sweep` and `r26.webhooks.attempt`; attempts identify the delivery UUID and a simulated response. Synthetic fault cases support DNS rejection and interruption after durable recording. They add no web execution endpoint or network transport.

`scripts/Restart-Developer-Staging.ps1` verifies exact process identity, owned paths, signed developer readiness and retained generation before restarting that same process configuration with external transport functions disabled. It changes neither accepted launcher nor verifier. Retired generations cannot restart.

## Verification entrypoints

The additive `StagingDeveloperIntegrationTest` verifies route boundaries, operational absence, payload binding, independent signed identity/replay constraints, provider denial and recorder denial. Existing P9 tests retain credential, quota, QR, signing, SSRF and receiver replay coverage.

`scripts/Test-Developers.cjs` exercises ordinary HTTP using an independently approved fictional onboarding handoff, keeps issued API/endpoint secrets only in process memory, and records redacted acceptance evidence. It requires a fresh compatible generation after the accepted onboarding/payment/funds checks. `scripts/Test-Developers-Browser.cjs` uses a fresh owned headless Chrome profile for desktop, tablet and mobile reads, labels, focus, QR/button presentation and redaction; requests outside the exact loopback origin and non-login browser writes are blocked.

Operational HTTPS hosting, real custody, live providers, external webhook transport, schedulers, load admission, production provisioning and go-live remain separate unapproved work.
