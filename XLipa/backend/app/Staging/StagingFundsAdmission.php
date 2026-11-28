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
        $destinations = StagingIdentity::read(StagingFundsAuthority::runtime()['root'].'/funds-destinations.json');

        return $destinations[$merchant.'|'.$reference] ?? null;
    }

    public function milliseconds(): int
    {
        StagingFundsAuthority::current();

        return (int) floor(microtime(true) * 1000);
    }
}
