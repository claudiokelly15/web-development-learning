<?php

namespace App\Staging;

use App\Actions\Payments\MethodAttestationProtocol;
use App\Actions\Payments\MethodAttestationVerifier;

/** HMAC is symmetric. This interface limits access; it is not cryptographic separation. */
final class StagingP10MethodVerifier implements MethodAttestationVerifier
{
    private readonly string $key;

    private readonly array $metadata;

    public function __construct()
    {
        $c = StagingP10Authority::current();
        StagingIdentity::check(in_array($c['action'], ['r27.reports.read', 'r27.reports.export'], true));
        $context = StagingP10Authority::runtime();
        $program = StagingIdentity::verified(StagingIdentity::read($context['root'].'/r27-program.json'), $context['public']);
        StagingIdentity::check(isset($program['method']));
        $this->metadata = self::metadata(StagingIngressAuthority::canonical($context['root'].'/r27-method.json'), $context, $context['public'], $c['merchant']);
        $custody = StagingIdentity::read($context['root'].'/r27-method-key.json');
        StagingIdentity::check(array_keys($custody) === ['key_id', 'key'] && $custody['key_id'] === $this->metadata['key_id']);
        $key = base64_decode($custody['key'], true);
        StagingIdentity::check(is_string($key) && strlen($key) === 32 && ! hash_equals($key, str_repeat('A', 32)));
        StagingIdentity::check(hash_equals($this->metadata['key_hash'], hash('sha256', $key)));
        $this->key = $key;
    }

    public static function metadata(array $envelope, array $context, string $public, string $merchant): array
    {
        $v = StagingIdentity::verified($envelope, $public);
        StagingIdentity::check(array_keys($v) === ['purpose', 'runtime', 'generation', 'release', 'store', 'key_id', 'key_hash', 'merchants', 'rows', 'issued', 'expires']);
        foreach (['runtime', 'generation', 'release', 'store'] as $key) {
            StagingIdentity::check($v[$key] === $context[$key]);
        }
        StagingIdentity::check($v['purpose'] === 'fictional-r27-method-v1' && preg_match('/^[a-f0-9]{32}$/D', $v['key_id']) === 1 && preg_match('/^[a-f0-9]{64}$/D', $v['key_hash']) === 1);
        StagingIdentity::check(is_int($v['issued']) && is_int($v['expires']) && $v['issued'] <= time() && $v['expires'] > time() && $v['expires'] <= $context['expires']);
        StagingIdentity::check(is_array($v['merchants']) && array_is_list($v['merchants']) && in_array($merchant, $v['merchants'], true));
        StagingIdentity::check(is_array($v['rows']) && array_is_list($v['rows']) && count($v['rows']) <= 20);
        foreach ($v['rows'] as $row) {
            StagingIdentity::check(array_keys($row) === ['merchant', 'payment', 'confirmation', 'body_hash', 'signature', 'received_at', 'provenance']);
            StagingIdentity::check(in_array($row['merchant'], $v['merchants'], true) && $row['provenance'] === 'fresh-signed-fixture' && is_int($row['received_at']));
            StagingIdentity::check(preg_match('/^[a-f0-9]{64}$/D', $row['body_hash']) === 1 && preg_match('/^[a-f0-9]{64}$/D', $row['signature']) === 1);
        }

        return $v;
    }

    public function verify(string $body, string $signature, int $now): array
    {
        $c = StagingP10Authority::current();
        StagingIdentity::check(in_array($c['action'], ['r27.reports.read', 'r27.reports.export'], true));
        $context = StagingP10Authority::runtime();
        $current = self::metadata(StagingIngressAuthority::canonical($context['root'].'/r27-method.json'), $context, $context['public'], $c['merchant']);
        StagingIdentity::check($current === $this->metadata);
        $facts = MethodAttestationProtocol::verify($body, $signature, $now, $this->key);
        $matches = array_filter($this->metadata['rows'], fn (array $r): bool => $r['merchant'] === $c['merchant'] && $r['merchant'] === $facts['merchant_id'] && $r['payment'] === $facts['payment_reference'] && $r['confirmation'] === $facts['confirmation_id'] && hash_equals($r['body_hash'], hash('sha256', $body)) && hash_equals($r['signature'], $signature) && $r['received_at'] === $now);
        StagingIdentity::check(count($matches) === 1);

        return $facts;
    }
}
