<?php

namespace App\Staging;

use App\Actions\Payments\PaymentProvider;

/** Identifies existing fictional facts; incapable of provider execution. */
final class StagingDeveloperPaymentProvider implements PaymentProvider
{
    public function id(): string
    {
        return 'fictional_mock';
    }

    public function capabilities(): array
    {
        return [];
    }

    public function create(array $payment): array
    {
        throw new \LogicException('Developer payment execution denied.');
    }

    public function query(array $payment): array
    {
        throw new \LogicException('Developer provider query denied.');
    }

    public function verifyEvent(string $body, string $signature, int $now): array
    {
        throw new \LogicException('Developer provider events denied.');
    }
}
