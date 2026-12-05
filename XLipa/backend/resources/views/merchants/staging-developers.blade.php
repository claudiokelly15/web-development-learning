@extends($chiefView ? 'auth.layout' : 'merchants.financial-layout')
@section('workspace', 'true')
@section('title', $chiefView ? 'Developer governance' : 'Developer products')
@section('description', 'Fictional staging integrations. External APIs, payments and webhook delivery remain disabled.')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/xlipa-checkout.css') }}">
@endpush
@section('content')
<div class="payment-workspace">
    <section class="payment-card"><h2>{{ $chiefView ? 'Chief developer governance' : 'Developer products' }}</h2>
        <p>Disposable fictional staging · test credentials · simulated webhook delivery · no operational activation.</p>
        @unless($chiefView)
        <nav class="developer-tool-nav" aria-label="Developer products">
            @foreach(['api'=>'Merchant API','credentials'=>'API credentials','qr'=>'QR payments','buttons'=>'Pay Buttons','webhooks'=>'Webhooks','docs'=>'Documentation'] as $key=>$label)
            <a class="btn ghost" href="{{ route('r26.products', ['merchant'=>$merchantId,'tab'=>$key]) }}" @if($tab===$key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <a class="btn ghost" href="{{ route('r24.links.index', ['merchant'=>$merchantId]) }}">Payment Links and Checkout</a>
        </nav>
        @endunless
    </section>
    @if($oneTime !== null)
    <section class="payment-card"><h2>Request result</h2>
        @if(isset($oneTime['token']) || isset($oneTime['secret']))
        <p role="status">This secret is shown once. Store it securely on your server. Reloading cannot recover it.</p>
        <pre class="payment-reference" aria-label="One-time secret">{{ $oneTime['token'] ?? $oneTime['secret'] }}</pre>
        @endif
        <p class="payment-reference">{{ $oneTime['id'] ?? $oneTime['status'] ?? 'Completed' }}</p>
        <p>After an uncertain response, inspect status. Do not automatically repeat issuance or rotation.</p>
    </section>
    @endif
    @if(in_array($tab, ['api','docs']))
    <section class="payment-card"><h2>Merchant API v1</h2>
        <p>Fictional loopback base: <code>{{ \App\Staging\StagingIdentity::ORIGIN }}/fictional-api/v1/merchants/{{ $merchantId }}</code>. Every request requires separate signed staging admission and a scoped bearer token. Keep tokens out of browser bundles, URLs and analytics.</p>
        <dl><dt>GET /links</dt><dd>links:read · latest 100 links and 100 attempts</dd><dt>POST /links</dt><dd>links:write · fixed integer TZS amount, description and optional Unix-millisecond expiry</dd><dt>GET /payments/{reference}</dt><dd>payments:read · existing payment state; confirmation does not prove settlement</dd></dl>
        <pre class="payment-reference">POST /fictional-api/v1/merchants/{merchant}/links
Authorization: Bearer &lt;one-time test token&gt;
X-XLipa-Staging: &lt;separately signed fictional admission&gt;
Idempotency-Key: merchant-order-example-0001
Content-Type: application/json

{"amount_tzs":12500,"currency":"TZS","description":"Fictional order"}</pre>
        <p>Amounts: 1–1,000,000,000,000 whole TZS. No query parameters, browser Origin or CORS. JSON body maximum: 4,096 bytes. Idempotency keys: 16–80 ASCII letters, digits, underscores or hyphens. Identical retries use fresh staging admission and return the same link; changed payment fields return 409. Credentials are limited to 120 requests per minute.</p>
        <p>Responses contain api_version v1 and data. Errors: 401 invalid credential; 403 insufficient authority/scope; 404 unavailable resource; 409 conflicting or stale state; 415 unsupported body; 422 invalid claims; 429 quota exceeded; 503 unavailable or uncertain. Inspect status before retrying an uncertain operation.</p>
        <p>Checkout remains the existing independently admitted guest journey. Link creation never dispatches payment. No charge, provider query, settlement, wallet, withdrawal, credential or webhook management API is exposed.</p>
    </section>
    @endif
    @if(in_array($tab, ['credentials','governance']))
    <section class="payment-card"><h2>API credentials</h2><p>Only SHA-256 digests are retained. Maximum expiry is 90 days. Rotation atomically revokes the predecessor. Current owner, membership, approval and evidence remain required.</p>
        @unless($chiefView)
        <form method="POST" action="{{ route('r26.credentials.issue', ['merchant'=>$merchantId]) }}">@csrf
            <fieldset><legend>Required scopes</legend>@foreach(\App\Actions\Payments\MerchantDeveloperTools::SCOPES as $scope)<label><input type="checkbox" name="scopes[]" value="{{ $scope }}"> {{ $scope }}</label>@endforeach</fieldset>
            <label for="credential-expiry">Expiry in Unix milliseconds</label><input id="credential-expiry" name="expires_at" inputmode="numeric" required value="{{ (int) floor(microtime(true)*1000)+3600000 }}">
            <label for="credential-rotate">Credential UUID to rotate, optional</label><input id="credential-rotate" name="rotate" autocomplete="off">
            <p>The custodian must separately admit the exact submitted fields. Management is limited to 10 mutations per minute.</p><button class="btn primary" type="submit">Issue test credential</button>
        </form>
        @endunless
        @forelse($credentials as $credential)
        <article class="payment-link-row"><h3>Credential ending {{ $credential['last_four'] }}</h3><p class="payment-reference">{{ $credential['id'] }}</p><p>{{ $credential['scopes'] }} · {{ $credential['revoked_at'] === null ? 'Not revoked; expiry applies' : 'Revoked' }}</p><p>Expires {{ \App\ViewModels\MerchantFinancialPresentation::time($credential['expires_at']) }}</p>
            @unless($chiefView)<form method="POST" action="{{ route('r26.credentials.revoke',['merchant'=>$merchantId,'id'=>$credential['id']]) }}">@csrf<button class="btn ghost" type="submit">Revoke credential</button></form>@endunless
        </article>
        @empty<p>No credentials issued.</p>@endforelse
    </section>
    @endif
    @if(in_array($tab, ['qr','buttons','governance']))
    <section class="payment-card"><h2>QR and Pay Button associations</h2><p>Create associations through the existing Payment Links tools. Reusable links support independent customer sessions. Dynamic links require expiry and reserve one attempt globally, including direct checkout access.</p>
        @forelse($widgets as $widget)
        @if($tab==='governance' || ($tab==='qr' && $widget['kind']==='qr') || ($tab==='buttons' && $widget['kind']==='button'))
        <article class="payment-link-row"><h3>{{ ucfirst($widget['mode']) }} {{ $widget['kind']==='qr' ? 'QR' : 'Pay Button' }}</h3><p>{{ $widget['description'] }} · TZS {{ number_format($widget['amount_tzs']) }} · {{ $widget['state'] }}</p><p class="payment-reference">{{ $widget['link_id'] }}</p>
            @unless($chiefView)
            @if($widget['kind']==='qr'){!! \App\Actions\Payments\CheckoutQr::svg(\App\Staging\StagingIdentity::ORIGIN.'/fictional-checkout/'.$widget['public_token']) !!}@endif
            <p><a href="{{ route('r24.checkout.open',['token'=>$widget['public_token']]) }}" target="_blank" rel="noopener noreferrer">Open associated checkout</a></p>
            @if($widget['kind']==='button')<pre class="payment-reference">{{ '<a href="'.\App\Staging\StagingIdentity::ORIGIN.'/fictional-checkout/'.$widget['public_token'].'" target="_blank" rel="noopener noreferrer">Pay with XLipa</a>' }}</pre>@endif
            <p>Customer admission, link expiry and disable state apply. No script, iframe, secret or custom HTML is embedded.</p>
            @endunless
        </article>@endif
        @empty<p>No associations created.</p>@endforelse
    </section>
    @endif
    @if(in_array($tab, ['webhooks','docs','governance']))
    <section class="payment-card"><h2>Fictional webhooks</h2>
        <p>Only persisted payment confirmations produce payment.confirmed events. Confirmation grants no settlement or withdrawal authority. A custodian explicitly sweeps and simulates attempts; no external delivery, scheduler or public replay endpoint exists.</p>
        @if($tab==='webhooks' && ! $chiefView)
        <form method="POST" action="{{ route('r26.webhooks.register',['merchant'=>$merchantId]) }}">@csrf<label for="webhook-url">Synthetic HTTPS destination</label><input id="webhook-url" name="url" type="url" required placeholder="https://receiver.example.test/events"><button class="btn primary" type="submit">Register fictional endpoint</button></form>
        @endif
        @forelse($endpoints as $endpoint)<article class="payment-link-row"><h3>{{ $endpoint['enabled'] ? 'Enabled fictional endpoint' : 'Disabled endpoint' }}</h3><p class="payment-reference">{{ $endpoint['id'] }} · {{ $endpoint['url'] }}</p>
            @unless($chiefView)<form method="POST" action="{{ route('r26.webhooks.disable',['merchant'=>$merchantId,'id'=>$endpoint['id']]) }}">@csrf<button class="btn ghost" type="submit">Disable endpoint</button></form>@endunless
        </article>@empty<p>No endpoints.</p>@endforelse
        @forelse($deliveries as $delivery)<article class="payment-link-row"><h3>{{ ucfirst($delivery['status']) }} · simulated delivery</h3><p class="payment-reference">{{ $delivery['id'] }} · event {{ $delivery['event_id'] }}</p><p>Attempts {{ $delivery['attempts'] }} / 3 · simulated HTTP {{ $delivery['http_status'] ?? 'not attempted' }}</p></article>@empty<p>No fictional deliveries.</p>@endforelse
        <p>Secrets are encrypted under a separate synthetic custody key and shown once. Rotate by registering a replacement and disabling its predecessor. Maximum five endpoints total. New endpoints receive no automatic historical backfill.</p>
        <p>Verify X-XLipa-Signature as v1=HMAC-SHA256(secret, timestamp + "." + exact raw body), in constant time. X-XLipa-Timestamp is Unix seconds with a 300-second tolerance. Match the signed event id to X-XLipa-Event. Reserve the event id and body digest atomically with business work; identical duplicates do no work and conflicting bodies reject. X-XLipa-Delivery is diagnostic.</p>
        <p>Only synthetic DNS fixtures are used. HTTPS, DNS hostname, port 443 and exclusively public IPv4 answers are required. Private/reserved/mixed answers, IPv6, IP literals, userinfo, query and fragment reject. Addresses are revalidated and pinned on each simulated attempt; no redirect is followed.</p>
        <p>At most three attempts; retries after 2 and 4 seconds; a sending claim leases for 60 seconds. Only a simulated 2xx acknowledges. Lost acknowledgment requires lease/status inspection and receiver deduplication. Exhausted deliveries require review.</p>
    </section>
    @endif
</div>
@endsection
