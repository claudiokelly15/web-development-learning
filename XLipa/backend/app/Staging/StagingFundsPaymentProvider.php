<?php

namespace App\Staging;

use App\Actions\Payments\PaymentProvider;

final class StagingFundsPaymentProvider implements PaymentProvider
{
    public function id(): string { return 'denied_funds_payment'; }
    public function capabilities(): array { return []; }
    public function create(array $payment): array { throw new \LogicException('Payment creation denied.'); }
    public function query(array $payment): array { throw new \LogicException('Payment queries denied.'); }
    public function verifyEvent(string $body, string $signature, int $now): array { throw new \LogicException('Payment events denied.'); }
}
