<?php

namespace App\Staging;

use App\Actions\Payments\MethodAttestationProtocol;
use App\Actions\Payments\MethodAttestationVerifier;

final class StagingFixtureMethodEvidence implements MethodAttestationVerifier
{
    private function key(string $body, int $received): string
    {
        StagingIdentity::check(PHP_SAPI === 'cli' && class_exists(R27AcceptanceFixtures::class, false));
        $claim = StagingFinancialAuthority::current();
        StagingIdentity::check($claim['action'] === 'r24.ledger.post' && $claim['ordinal'] === 3 && $claim['input']['body'] === $body && $claim['input']['time'] === $received);
        $ctx = StagingP10Authority::runtime();
        $root = $ctx['root'];
        $metadata = StagingP10MethodVerifier::metadata(StagingIngressAuthority::canonical($root.'/r27-method.json'), $ctx, $ctx['public'], $claim['merchant']);
        $file = StagingIngressAuthority::canonical($root.'/r27-method-key.json');
        $key = base64_decode($file['key'], true);
        StagingIdentity::check($metadata['rows'] === [] && $file['key_id'] === $metadata['key_id'] && $metadata['key_id'] === $claim['key_id']);
        StagingIdentity::check(is_string($key) && strlen($key) === 32 && ! hash_equals(str_repeat('A', 32), $key) && hash_equals($metadata['key_hash'], hash('sha256', $key)));

        return $key;
    }

    public function signature(string $body, int $received): string
    {
        $signature = hash_hmac('sha256', 'xlipa-fictional-method-v1:'.$body, $this->key($body, $received));
        $this->verify($body, $signature, $received);

        return $signature;
    }

    public function verify(string $body, string $signature, int $now): array
    {
        $facts = MethodAttestationProtocol::verify($body, $signature, $now, $this->key($body, $now));
        StagingIdentity::check($facts['merchant_id'] === StagingFinancialAuthority::current()['merchant']);

        return $facts;
    }
}
