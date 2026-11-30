@extends('auth.layout')
@section('workspace', 'true')
@section('title', $chief ? 'Fictional financial oversight' : 'Merchant finances')
@section('content')
<p>Fictional staging only. Operational available funds remain TZS 0. Requests and callbacks do not prove a completed payout.</p>
@unless($chief)
<nav aria-label="Financial records"><a href="{{ route('r25.wallet', ['merchant' => $merchantId]) }}">Wallet</a> · <a href="{{ route('r25.transactions', ['merchant' => $merchantId]) }}">Transactions</a></nav>
@endunless
@isset($data['funds'])
    @include('merchants.funds-tables', ['funds' => $data['funds']])
    @unless($chief)
    <section><h2>Reserve a fictional withdrawal</h2><p>Requires a separate signed authorization for this exact request and destination. Submitting reserves simulated funds; it does not pay them.</p><form method="post" action="{{ route('r25.withdrawals', ['merchant' => $merchantId]) }}">@csrf<label>Whole TZS <input name="amount_tzs" inputmode="numeric" pattern="[1-9][0-9]*" required></label><label>Authorized destination reference <input name="destination" maxlength="80" required></label><label>Authorized request key <input name="request_key" minlength="16" maxlength="80" required></label><button>Reserve simulated funds</button></form></section>
    @endunless
@endisset
@isset($data['transactions'])
<section><h2>Transaction history</h2><form method="get"><label>From date (EAT) <input type="date" name="from" value="{{ $data['filters']['from'] }}"></label><label>Through date (EAT) <input type="date" name="to" value="{{ $data['filters']['to'] }}"></label><label>Status <select name="status"><option value="">All</option>@foreach(['pending','confirmed','failed','unresolved'] as $status)<option value="{{ $status }}" @selected($data['filters']['status'] === $status)>{{ $status }}</option>@endforeach</select></label><label>Reference <input name="reference" value="{{ $data['filters']['reference'] }}" maxlength="36"></label><button>Filter</button></form>
<div style="overflow-x:auto"><table><thead><tr><th>Reference</th><th>Amount TZS</th><th>Payment status</th><th>Accounting</th></tr></thead><tbody>@forelse($data['transactions'] as $row)<tr><td><a href="{{ route('r25.transaction', ['merchant' => $merchantId, 'record' => $row['record_id']]) }}">{{ $row['payment_reference'] ?? $row['record_id'] }}</a></td><td>{{ $row['amount_tzs'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['accounting_status'] }}</td></tr>@empty<tr><td colspan="4">No matching records.</td></tr>@endforelse</tbody></table></div><p>{{ $data['pagination']['total'] }} matching records.</p></section>
@endisset
@isset($data['transaction'])
<section><h2>Source transaction</h2><dl>@foreach($data['transaction'] as $key => $value)<dt>{{ str_replace('_', ' ', $key) }}</dt><dd style="overflow-wrap:anywhere">{{ $value ?? 'Unavailable' }}</dd>@endforeach</dl></section>
@endisset
@if($chief)<p>Read-only scope: this merchant only. No payout or operational approval authority.</p><section><h2>Financial exceptions</h2>@forelse($data['funds']['exceptions'] as $exception)<p>{{ $exception['withdrawal_reference'] }}: conflicting terminal evidence. Retain the reservation for review.</p>@empty<p>No conflicting terminal evidence in this scope.</p>@endforelse</section>@endif
@endsection
