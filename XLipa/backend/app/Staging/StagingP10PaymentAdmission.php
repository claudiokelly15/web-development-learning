<?php

namespace App\Staging;

use App\Actions\Payments\PaymentAdmission;

final class StagingP10PaymentAdmission extends PaymentAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        try {
            $c = StagingP10Authority::current();

            return $operation === 'read' && ! StagingP10Authority::chief($c['action']) && $c['actor'] === $actor && $c['merchant'] === $merchant;
        } catch (\Throwable) {
            return false;
        }
    }

    public function milliseconds(): int
    {
        StagingP10Authority::current();

        return (int) floor(microtime(true) * 1000);
    }
}
