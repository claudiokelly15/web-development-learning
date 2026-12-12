<?php

namespace App\Staging;

require_once __DIR__.'/../backend/vendor/autoload.php';

/** Bounded fixture custody. Financial execution stays denied until existing CLI guards support it. */
final class R27AcceptanceFixtures
{
    public static function validate(array $manifest, array $plan): array
    {
        StagingIdentity::check(array_keys($manifest) === ['actor', 'merchant', 'payments', 'settlements', 'withdrawals', 'notifications', 'expected']);
        StagingIdentity::check(is_int($manifest['actor']) && in_array($manifest['actor'], array_column($plan['actors'], 'actor'), true) && in_array($manifest['merchant'], $plan['merchants'], true));
        $owners = array_filter($plan['actors'], fn (array $a): bool => $a['actor'] === $manifest['actor'] && $a['role'] === 'merchant' && $a['merchant'] === $manifest['merchant']);
        StagingIdentity::check(count($owners) === 1);
        foreach (['payments', 'settlements', 'withdrawals', 'notifications'] as $kind) {
            StagingIdentity::check(is_array($manifest[$kind]) && array_is_list($manifest[$kind]) && count($manifest[$kind]) >= 1 && count($manifest[$kind]) <= 8);
        }
        $ids = [];
        $uuid = function (mixed $value) use (&$ids): void {
            StagingIdentity::check(is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value) === 1 && ! in_array($value, $ids, true));
            $ids[] = $value;
        };
        $amount = fn (mixed $v): bool => is_int($v) && $v > 0 && $v <= 1000000;
        foreach ($manifest['payments'] as $p) {
            StagingIdentity::check(array_keys($p) === ['reference', 'confirmation', 'amount_tzs', 'method'] && $amount($p['amount_tzs']) && in_array($p['method'], ['synthetic_mpesa', 'synthetic_mixx', 'synthetic_airtel', 'synthetic_halo', 'synthetic_bank', 'synthetic_other'], true));
            $uuid($p['reference']);
            $uuid($p['confirmation']);
        }
        foreach ($manifest['settlements'] as $s) {
            StagingIdentity::check(array_keys($s) === ['source', 'amount_tzs'] && $amount($s['amount_tzs']));
            $uuid($s['source']);
        }
        foreach ($manifest['withdrawals'] as $w) {
            StagingIdentity::check(array_keys($w) === ['reference', 'amount_tzs', 'destination', 'advice_event', 'payout_event', 'payout_evidence', 'reconciled'] && $amount($w['amount_tzs']) && $w['reconciled'] === true && $w['destination'] === 'fictional-destination-0042');
            foreach (['reference', 'advice_event', 'payout_event', 'payout_evidence'] as $key) {
                $uuid($w[$key]);
            }
        }
        $channels = [];
        foreach ($manifest['notifications'] as $n) {
            StagingIdentity::check(array_keys($n) === ['kind', 'channel', 'recipient', 'delivery', 'outcome'] && in_array($n['kind'], ['payment', 'withdrawal'], true) && in_array($n['channel'], $n['kind'] === 'payment' ? ['email'] : ['email', 'sms'], true) && in_array($n['outcome'], ['accepted', 'delivered', 'failed', 'unknown'], true));
            StagingIdentity::check($n['channel'] === 'sms' ? $n['recipient'] === '+255000000001' : preg_match('/^[a-z0-9-]+@example\.test$/D', $n['recipient']) === 1);
            $uuid($n['delivery']);
            $channels[] = $n['kind'].':'.$n['channel'];
        }
        foreach (['payment:email', 'withdrawal:email', 'withdrawal:sms'] as $category) {
            StagingIdentity::check(in_array($category, $channels, true));
        }
        $expected = $manifest['expected'];
        StagingIdentity::check(array_keys($expected) === ['confirmed_tzs', 'settled_tzs', 'payout_tzs']);
        foreach (['payments' => 'confirmed_tzs', 'settlements' => 'settled_tzs', 'withdrawals' => 'payout_tzs'] as $rows => $key) {
            StagingIdentity::check(is_int($expected[$key]) && $expected[$key] === array_sum(array_column($manifest[$rows], 'amount_tzs')));
        }
        StagingIdentity::check($expected['confirmed_tzs'] >= $expected['settled_tzs'] && $expected['settled_tzs'] >= $expected['payout_tzs']);

        return $manifest;
    }

    public static function custody(array $envelope, array $context, array $plan): array
    {
        $v = StagingIdentity::verified($envelope, $context['public']);
        StagingIdentity::check(array_keys($v) === ['purpose', 'runtime', 'generation', 'release', 'store', 'plan', 'issued', 'expires', 'manifest']);
        foreach (['runtime', 'generation', 'release', 'store'] as $key) {
            StagingIdentity::check($v[$key] === $context[$key]);
        }
        StagingIdentity::check($v['purpose'] === 'fictional-r27-fixtures-v1' && $v['plan'] === $plan['id'] && $plan['phase'] === 'p10' && is_int($v['issued']) && is_int($v['expires']) && $v['issued'] <= time() && $v['expires'] > time() && $v['expires'] <= $plan['expires']);

        return self::validate($v['manifest'], $plan);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        StagingIdentity::check(PHP_SAPI === 'cli');
        $runtime = $argv[1] ?? '';
        $context = StagingIdentity::load($runtime);
        $plan = StagingIngressAuthority::current($runtime);
        $path = $context['root'].'/r27-fixture-custody.json';
        if (($argv[2] ?? '') === 'authorize') {
            StagingIdentity::check($plan['phase'] === 'p10' && ! file_exists($path));
            $manifest = R27AcceptanceFixtures::validate(StagingIdentity::read($context['root'].'/r27-fixture-request.json'), $plan);
            $value = ['purpose' => 'fictional-r27-fixtures-v1'];
            foreach (['runtime', 'generation', 'release', 'store'] as $key) {
                $value[$key] = $context[$key];
            }
            $value = [...$value, 'plan' => $plan['id'], 'issued' => time(), 'expires' => $plan['expires'], 'manifest' => $manifest];
            $handle = fopen($path, 'x');
            StagingIdentity::check($handle !== false);
            try {
                $body = StagingIdentity::encode(StagingIdentity::signed($value, StagingIngressAuthority::secret($context)));
                StagingIdentity::check(fwrite($handle, $body) === strlen($body) && fflush($handle) && fsync($handle));
            } finally {
                fclose($handle);
            }
            echo "Signed bounded fictional fixture custody retained; no financial fixtures executed.\n";
        } else {
            R27AcceptanceFixtures::custody(StagingIngressAuthority::canonical($path), $context, $plan);
            StagingIdentity::check(($argv[2] ?? '') === 'inspect');
            echo StagingIdentity::encode(['custody' => 'verified', 'preparation' => 'BLOCKED: existing financial/funds authority CLI entry amendment required', 'financial_mutations' => 0]).PHP_EOL;
        }
    } catch (\Throwable) {
        fwrite(STDERR, "Fictional fixture operation denied; no bypass or mutation replay.\n");
        exit(1);
    }
}
