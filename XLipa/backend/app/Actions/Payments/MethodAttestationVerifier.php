<?php

namespace App\Actions\Payments;

interface MethodAttestationVerifier
{
    public function verify(string $body, string $signature, int $now): array;
}
