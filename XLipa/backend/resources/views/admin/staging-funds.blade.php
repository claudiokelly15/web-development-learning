@extends('auth.layout')
@section('workspace', 'true')
@section('title', 'Fictional financial oversight')
@section('content')
<p>Independently authorized read-only scope for merchant {{ $merchantId }}. No payout controls or operational financial approvals.</p>
@include('merchants.funds-tables', ['funds' => $data['funds']])
<section><h2>Financial exceptions</h2>@forelse($data['funds']['exceptions'] as $exception)<p>{{ $exception['withdrawal_reference'] }}: conflicting authenticated terminal outcomes. Retain the reservation for review.</p>@empty<p>No conflicting terminal evidence in this authorized scope.</p>@endforelse</section>
@endsection
