<?php

namespace App\Staging;

use App\Actions\Payments\PaymentLinkAdmission;

final class StagingDeveloperLinkAdmission extends PaymentLinkAdmission
{
    public function authorized(int $actor, string $merchant): bool
    {
        try {
            $c = StagingDeveloperAuthority::current();

            return $c['action'] === 'r26.api.links.create' && $c['actor'] === $actor && $c['merchant'] === $merchant;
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
