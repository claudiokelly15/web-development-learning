<?php

namespace App\Actions\Payments;

/** Canonical v1 protocol shared by isolated signing and scoped read verification. */
final class MethodAttestationProtocol
{
    public static function verify(string $body, string $signature, int $now, #[\SensitiveParameter] string $key): array
    {
        abort_unless(strlen($key) === 32, 503);
        abort_unless(strlen($body) <= 2048 && preg_match('/\A[a-f0-9]{64}\z/D', $signature) === 1 && hash_equals(hash_hmac('sha256', 'xlipa-fictional-method-v1:'.$body, $key), $signature), 401);
        $facts = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        abort_unless(is_array($facts) && array_keys($facts) === ['event_id', 'merchant_id', 'payment_reference', 'confirmation_id', 'amount_tzs', 'currency', 'method', 'occurred_at']
            && json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) === $body, 422);
        foreach (['event_id', 'merchant_id', 'payment_reference', 'confirmation_id'] as $field) {
            abort_unless(is_string($facts[$field]) && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $facts[$field]) === 1, 422);
        }
        abort_unless(is_int($facts['amount_tzs']) && $facts['amount_tzs'] > 0 && $facts['amount_tzs'] <= PaymentEngine::MAX_AMOUNT_TZS && $facts['currency'] === 'TZS'
            && is_string($facts['method']) && array_key_exists($facts['method'], MerchantAnalytics::METHODS) && $facts['method'] !== 'unknown'
            && is_int($facts['occurred_at']) && $facts['occurred_at'] >= $now - 300000 && $facts['occurred_at'] <= $now + 30000, 422);

        return $facts;
    }
}
