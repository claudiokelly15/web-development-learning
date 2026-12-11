<?php

namespace App\Staging;

use App\Actions\Payments\LedgerAdmission;

final class StagingP10LedgerAdmission extends LedgerAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        return (new StagingP10FundsAdmission)->authorized($actor, $merchant, $operation);
    }

    public function milliseconds(): int
    {
        return (new StagingP10PaymentAdmission)->milliseconds();
    }
}
