<?php

namespace App\Staging;

use App\Actions\Payments\LedgerAdmission;

final class StagingFundsLedgerAdmission extends LedgerAdmission
{
    public function authorized(int $actor, string $merchant, string $operation): bool
    {
        return (new StagingFundsPaymentAdmission)->authorized($actor, $merchant, $operation);
    }

    public function milliseconds(): int
    {
        return (new StagingFundsPaymentAdmission)->milliseconds();
    }
}
