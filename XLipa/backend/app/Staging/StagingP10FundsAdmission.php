<?php

namespace App\Staging;

use App\Actions\Payments\FundsAdmission;

final class StagingP10FundsAdmission extends FundsAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        try {
            $c = StagingP10Authority::current();

            return $c['actor'] === $actor && $c['merchant'] === $merchant && $operation === (StagingP10Authority::chief($c['action']) ? 'admin_read' : 'read');
        } catch (\Throwable) {
            return false;
        }
    }

    public function milliseconds(): int
    {
        return (new StagingP10PaymentAdmission)->milliseconds();
    }
}
