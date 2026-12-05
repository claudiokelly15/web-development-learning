<?php

namespace App\Staging;

use App\Actions\Payments\PaymentAdmission;

final class StagingDeveloperPaymentAdmission extends PaymentAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        try {
            $c = StagingDeveloperAuthority::current();

            return $operation === 'read' && $c['action'] !== 'r26.chief.read' && $c['actor'] === $actor && $c['merchant'] === $merchant;
        } catch (\Throwable) {
            return false;
        }
    }

    public function milliseconds(): int
    {
        StagingDeveloperAuthority::current();

        return (int) floor(microtime(true) * 1000);
    }
}
