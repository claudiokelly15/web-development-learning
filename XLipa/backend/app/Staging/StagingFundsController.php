<?php

namespace App\Staging;

use App\Actions\Payments\PaymentOutcomeUnknown;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StagingFundsController
{
    public function handle(Request $request): Response
    {
        $c = StagingFundsAuthority::current();
        $s = new StagingFundsServices;
        $actor = $request->user();
        $merchant = $c['merchant'];
        try {
            if ($request->isMethod('GET')) {
                $data = match ($c['action']) {
                    'r25.wallet.read' => ['wallet' => $s->wallet->overview($actor, $merchant), 'funds' => $s->funds->overview($actor, $merchant)],
                    'r25.transactions.read' => $s->wallet->history($actor, $merchant, $request->query()),
                    'r25.transaction.read' => $s->wallet->detail($actor, $merchant, $request->route('record')),
                    'r25.chief.read' => ['funds' => $s->funds->chiefOverview($actor, $merchant, $s->store)],
                    default => abort(403),
                };
                if (in_array($c['action'], ['r25.transactions.read', 'r25.transaction.read'], true)) {
                    $data = (new StagingTransactionPresentation($s->funds))->present($actor, $merchant, $data);
                }

                return $request->expectsJson() ? response()->json($data) : response()->view($c['action'] === 'r25.chief.read' ? 'admin.staging-funds' : 'merchants.staging-funds', ['data' => $data, 'merchantId' => $merchant, 'chief' => $c['action'] === 'r25.chief.read']);
            }
            $allowed = $c['action'] === 'r25.withdrawal.request' ? ['amount_tzs', 'destination', 'request_key'] : [];
            abort_unless($request->query() === [] && array_diff(array_keys($request->except('_token')), $allowed) === [], 422);
            $reference = $request->route('withdrawal');
            if (in_array($c['action'], ['r25.settlement.apply', 'r25.payout.event'], true)) {
                $proof = StagingIdentity::read(StagingFundsAuthority::runtime()['root'].'/funds-proof-'.$c['command'].'.json');
                abort_unless(hash_equals($c['evidence_hash'], hash('sha256', $proof['body'])), 409);
                if ($c['action'] === 'r25.payout.event') {
                    abort_unless(json_decode($proof['body'], true, 16, JSON_THROW_ON_ERROR)['withdrawal_reference'] === $reference, 409);
                }
                $result = $c['action'] === 'r25.settlement.apply'
                    ? $s->funds->settle($actor, $merchant, $proof['body'], $proof['signature'])
                    : $s->withdrawals->receive($actor, $merchant, $proof['body'], $proof['signature']);
            } elseif ($c['action'] === 'r25.withdrawal.request') {
                $request->validate(['destination' => ['required', 'string'], 'request_key' => ['required', 'string']]);
                $amount = $request->input('amount_tzs');
                abort_unless((is_int($amount) && $amount > 0) || (is_string($amount) && preg_match('/^[1-9][0-9]{0,14}$/D', $amount)), 422);
                $result = $s->withdrawals->request($actor, $merchant, (int) $request->input('amount_tzs'), $request->input('destination'), $request->input('request_key'));
            } else {
                $result = match ($c['action']) {
                    'r25.withdrawal.dispatch' => $s->withdrawals->dispatch($actor, $merchant, $reference),
                    'r25.withdrawal.reconcile' => $s->withdrawals->reconcile($actor, $merchant, $reference),
                    default => abort(403),
                };
            }

            return response()->json($result, in_array($result['status'] ?? '', ['unresolved', 'pending_reconciliation'], true) ? 202 : 200);
        } catch (PaymentOutcomeUnknown) {
            return response()->json(['status' => 'unresolved', 'message' => 'Retain the command. Separately admitted reconciliation is required.'], 202);
        }
    }
}
