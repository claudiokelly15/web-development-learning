<?php

namespace App\Actions\Payments;

use LogicException;

/** Separate fictional method-attestation protocol; never a Selcom network identifier. */
final class AnalyticsEvidence implements MethodAttestationVerifier
{
    public function __construct(#[\SensitiveParameter] private readonly string $key)
    {
        if (PHP_SAPI !== 'cli' || getenv('XLIPA_SYNTHETIC_ONLY') !== '1' || ! app()->environment('testing') || strlen($key) !== 32) {
            throw new LogicException('Analytics attestations require isolated testing.');
        }
    }

    public function signature(string $body): string
    {
        return hash_hmac('sha256', 'xlipa-fictional-method-v1:'.$body, $this->key);
    }

    public function verify(string $body, string $signature, int $now): array
    {
        return MethodAttestationProtocol::verify($body, $signature, $now, $this->key);
    }
}
