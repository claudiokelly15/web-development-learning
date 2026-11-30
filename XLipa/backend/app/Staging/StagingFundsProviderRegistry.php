<?php

namespace App\Staging;

use App\Actions\Payments\ReconciledPayoutProvider;

/** Durable fictional acceptance; callback evidence cannot manufacture query evidence. */
final class StagingFundsProviderRegistry implements ReconciledPayoutProvider
{
    public function __construct(private readonly array $context)
    {
        StagingIdentity::check(StagingFundsAuthority::runtime()['runtime'] === $context['runtime']);
    }

    public function id(): string
    {
        return 'fictional_payout';
    }

    private function path(string $reference, string $kind): string
    {
        StagingIdentity::check((bool) preg_match('/^[a-f0-9-]{36}$/D', $reference));
        StagingIdentity::check(in_array($kind, ['accepted', 'query'], true));

        return StagingIdentity::path($this->context['root'].'/funds-provider').'/'.$reference.'.'.$kind.'.json';
    }

    public function create(array $withdrawal): array
    {
        $command = StagingFundsAuthority::current();
        StagingIdentity::check($command['action'] === 'r25.withdrawal.dispatch' && $command['merchant'] === $withdrawal['merchant_id']);
        $path = $this->path($withdrawal['reference'], 'accepted');
        $handle = fopen($path, 'x');
        StagingIdentity::check($handle !== false);
        try {
            $body = StagingIdentity::encode(['runtime' => $this->context['runtime'], 'command' => $command['command'], 'withdrawal' => $withdrawal]);
            StagingIdentity::check(fwrite($handle, $body) === strlen($body) && fflush($handle) && fsync($handle));
        } finally {
            fclose($handle);
        }

        return ['reference' => $withdrawal['reference'], 'provider_transaction' => 'fictional_'.$withdrawal['reference'], 'status' => 'pending'];
    }

    public function reconciliationEvidence(string $reference, int $time): array
    {
        $command = StagingFundsAuthority::current();
        StagingIdentity::check($command['action'] === 'r25.withdrawal.reconcile');
        $accepted = StagingIdentity::read($this->path($reference, 'accepted'));
        StagingIdentity::check($accepted['runtime'] === $this->context['runtime'] && $accepted['withdrawal']['merchant_id'] === $command['merchant']);
        $query = StagingIdentity::verified(StagingIdentity::read($this->path($reference, 'query')), $this->context['public']);
        foreach (['runtime', 'generation', 'store', 'release'] as $key) {
            StagingIdentity::check($query[$key] === $this->context[$key]);
        }
        StagingIdentity::check($query['purpose'] === 'r25.independent-query' && $query['expires'] > time() && $query['issued'] <= time());
        $facts = StagingFundsServices::evidence()->verify('payout', $query['body'], $query['signature'], $time);
        $row = $accepted['withdrawal'];
        StagingIdentity::check($facts['merchant_id'] === $row['merchant_id'] && $facts['withdrawal_reference'] === $reference && $facts['amount_tzs'] === $row['amount_tzs'] && $facts['destination_reference'] === $row['destination_reference']);

        return ['body' => $query['body'], 'signature' => $query['signature']];
    }
}
