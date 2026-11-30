<?php

namespace App\Staging;

use App\Actions\Payments\FundsAdmission;

final class StagingFundsAdmission extends FundsAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        try {
            $c = StagingFundsAuthority::current();

            return $c['actor'] === $actor && $c['merchant'] === $merchant && StagingFundsAuthority::OPERATIONS[$c['action']] === $operation;
        } catch (\Throwable) {
            return false;
        }
    }

    public function destination(int $actor, string $merchant, string $reference): ?array
    {
        if (! $this->authorized($actor, $merchant, 'withdraw')) {
            return null;
        }
        $context = StagingFundsAuthority::runtime();
        $destinations = StagingIdentity::read($context['root'].'/funds-destinations.json');
        $envelope = $destinations[$merchant.'|'.$reference] ?? null;
        if (! is_array($envelope)) {
            return null;
        }
        $destination = StagingIdentity::verified($envelope, $context['public']);
        foreach (['runtime', 'generation', 'store', 'release'] as $key) {
            StagingIdentity::check($destination[$key] === $context[$key]);
        }
        StagingIdentity::check($destination['merchant'] === $merchant && $destination['actor'] === $actor && $destination['reference'] === $reference && $destination['purpose'] === 'r25.destination' && $destination['issued'] <= time() && $destination['expires'] > time());

        return ['reference' => $destination['reference'], 'mask' => $destination['mask']];
    }

    public function milliseconds(): int
    {
        StagingFundsAuthority::current();

        return (int) floor(microtime(true) * 1000);
    }
}
