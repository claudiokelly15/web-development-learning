<?php

namespace Tests\Feature;

use App\Staging\R27AcceptanceFixtures;
use App\Staging\StagingFinancialAuthority;
use App\Staging\StagingFundsAuthority;
use App\Staging\StagingIdentity;
use App\Staging\StagingIngressAuthority;
use App\Staging\StagingP10MethodVerifier;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

class StagingIngressAuthorityTest extends TestCase
{
    private function plan(array $context): array
    {
        $v = ['namespace' => $context['namespace'], 'purpose' => StagingIngressAuthority::PURPOSE];
        foreach (['issuer', 'runtime', 'generation', 'release', 'origin', 'store', 'headers', 'schemas'] as $key) {
            $v[$key] = $context[$key];
        }

        return [...$v, 'pins' => StagingIngressAuthority::pins(), 'id' => str_repeat('a', 32),
            'actors' => [['actor' => 1, 'role' => 'merchant', 'merchant' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], ['actor' => 2, 'role' => 'merchant', 'merchant' => '01ARZ3NDEKTSV4RRFFQ69G5FAW'], ['actor' => 3, 'role' => 'chief_admin', 'merchant' => null], ['actor' => 4, 'role' => 'admin', 'merchant' => null]],
            'merchants' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV', '01ARZ3NDEKTSV4RRFFQ69G5FAW'], 'applications' => [], 'phase' => 'onboarding', 'issued' => time() - 1, 'expires' => $context['expires']];
    }

    private function denies(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $e);

            return;
        }
        $this->fail('Expected independent admission denial.');
    }

    public function test_signed_plan_exact_schema_scope_and_source_pins(): void
    {
        StagingP10IntegrationTest::withBoundaryFixture(function (array $context, string $secret): void {
            $plan = $this->plan($context);
            $envelope = StagingIdentity::signed($plan, $secret);
            $this->assertSame($plan, StagingIngressAuthority::validate($envelope, $context, $context['public'], time()));
            foreach (['purpose' => 'other', 'runtime' => 'run-'.str_repeat('b', 32), 'generation' => 'run-'.str_repeat('b', 32), 'release' => str_repeat('c', 64), 'store' => str_repeat('d', 32), 'issuer' => 'other', 'origin' => 'http://example.test', 'pins' => [], 'expires' => time() - 1, 'issued' => time() + 1, 'phase' => 'operational', 'actors' => [], 'merchants' => [], 'extra' => true] as $key => $value) {
                $bad = [...$plan, $key => $value];
                $this->denies(fn () => StagingIngressAuthority::validate(StagingIdentity::signed($bad, $secret), $context, $context['public'], time()));
            }
            $this->denies(fn () => StagingIngressAuthority::validate([...$envelope, 'signature' => base64_encode(str_repeat('x', 64))], $context, $context['public'], time()));
            $this->denies(fn () => StagingIngressAuthority::validate($envelope, $context, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()), time()));
            $this->denies(fn () => StagingIngressAuthority::validate($envelope, $context, $context['public'], $plan['expires']));
            foreach (['bootstrap', 'onboarding', 'p10'] as $phase) {
                $candidate = [...$plan, 'phase' => $phase];
                $this->assertSame($phase, StagingIngressAuthority::validate(StagingIdentity::signed($candidate, $secret), $context, $context['public'], time())['phase']);
            }
        });
    }

    public function test_current_plan_revocation_retirement_and_wrong_store_deny(): void
    {
        StagingP10IntegrationTest::withBoundaryFixture(function (array $context, string $secret, array $program, callable $save): void {
            $class = R27BoundaryFixture\StagingIngressAuthority::class;
            $plan = $this->plan($context);
            $path = $context['root'].'/r27-ingress.json';
            $this->denies(fn () => $class::current($context['runtime']));
            $save($path, StagingIdentity::signed($plan, $secret));
            $this->assertSame($plan, $class::current($context['runtime']));
            file_put_contents($path, json_encode(StagingIdentity::signed($plan, $secret), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->denies(fn () => $class::current($context['runtime']));
            $save($path, StagingIdentity::signed($plan, $secret));
            file_put_contents($context['root'].'/r27-ingress.revoked', 'revoked');
            $this->denies(fn () => $class::current($context['runtime']));
            unlink($context['root'].'/r27-ingress.revoked');
            $pdo = new \PDO('sqlite:'.$context['root'].'/admission.sqlite');
            $pdo->prepare('INSERT INTO revoked VALUES(?)')->execute([$plan['id']]);
            $this->denies(fn () => $class::current($context['runtime']));
            $pdo->prepare('DELETE FROM revoked WHERE id=?')->execute([$plan['id']]);
            $pdo->exec('PRAGMA application_id=17028');
            $this->denies(fn () => $class::current($context['runtime']));
            $pdo->exec('PRAGMA application_id=17027');
            file_put_contents($context['root'].'/retired', 'retired');
            $this->denies(fn () => $class::current($context['runtime']));
        });
    }

    public function test_method_custody_requires_original_provenance_and_exact_context(): void
    {
        StagingP10IntegrationTest::withBoundaryFixture(function (array $context, string $secret): void {
            $merchant = $this->plan($context)['merchants'][0];
            $metadata = ['purpose' => 'fictional-r27-method-v1'];
            foreach (['runtime', 'generation', 'release', 'store'] as $key) {
                $metadata[$key] = $context[$key];
            }
            $metadata = [...$metadata, 'key_id' => str_repeat('a', 32), 'key_hash' => hash('sha256', random_bytes(32)), 'merchants' => [$merchant], 'rows' => [], 'issued' => time(), 'expires' => $context['expires']];
            $this->assertSame($metadata, StagingP10MethodVerifier::metadata(StagingIdentity::signed($metadata, $secret), $context, $context['public'], $merchant));
            foreach (['purpose' => 'other', 'runtime' => 'run-'.str_repeat('f', 32), 'generation' => 'other', 'release' => str_repeat('f', 64), 'store' => 'other', 'key_id' => 'bad', 'key_hash' => 'bad', 'merchants' => [], 'expires' => time() - 1] as $key => $value) {
                $this->denies(fn () => StagingP10MethodVerifier::metadata(StagingIdentity::signed([...$metadata, $key => $value], $secret), $context, $context['public'], $merchant));
            }
            $this->denies(fn () => new StagingP10MethodVerifier);
            foreach (['signature', 'capture', 'attest', 'key'] as $method) {
                $this->assertFalse(method_exists(StagingP10MethodVerifier::class, $method));
            }
        });
    }

    public function test_bootstrap_transitions_do_not_accept_skips_downgrades_or_scope_changes(): void
    {
        $actors = [['actor' => 1]];
        StagingIngressAuthority::transition(null, $actors, 'bootstrap');
        StagingIngressAuthority::transition(['phase' => 'bootstrap', 'actors' => $actors], $actors, 'onboarding');
        StagingIngressAuthority::transition(['phase' => 'onboarding', 'actors' => $actors], $actors, 'onboarding');
        StagingIngressAuthority::transition(['phase' => 'onboarding', 'actors' => $actors], $actors, 'p10');
        $this->addToAssertionCount(4);
        $this->denies(fn () => StagingIngressAuthority::transition(null, $actors, 'onboarding'));
        $this->denies(fn () => StagingIngressAuthority::transition(['phase' => 'bootstrap', 'actors' => $actors], $actors, 'p10'));
        $this->denies(fn () => StagingIngressAuthority::transition(['phase' => 'onboarding', 'actors' => $actors], [['actor' => 2]], 'p10'));
        $this->denies(fn () => StagingIngressAuthority::transition(['phase' => 'p10', 'actors' => $actors], $actors, 'onboarding'));
    }

    public function test_fixture_custody_rejects_empty_finances_policy_changes_and_cli_authority_bypass(): void
    {
        require_once base_path('../scripts/r27-acceptance-fixtures.php');
        StagingP10IntegrationTest::withBoundaryFixture(function (array $context, string $secret): void {
            $plan = [...$this->plan($context), 'phase' => 'p10'];
            $uuid = fn (int $n): string => sprintf('%08x-0000-4000-8000-000000000000', $n);
            $manifest = ['actor' => 1, 'merchant' => $plan['merchants'][0], 'payments' => [['reference' => $uuid(1), 'confirmation' => $uuid(2), 'amount_tzs' => 12500, 'method' => 'synthetic_bank']], 'settlements' => [['source' => $uuid(3), 'amount_tzs' => 12500]], 'withdrawals' => [['reference' => $uuid(4), 'amount_tzs' => 2500, 'destination' => 'fictional-destination-0042', 'advice_event' => $uuid(5), 'payout_event' => $uuid(6), 'payout_evidence' => $uuid(7), 'reconciled' => true]], 'notifications' => [['kind' => 'payment', 'channel' => 'email', 'recipient' => 'fixture@example.test', 'delivery' => $uuid(8), 'outcome' => 'accepted'], ['kind' => 'withdrawal', 'channel' => 'email', 'recipient' => 'fixture@example.test', 'delivery' => $uuid(9), 'outcome' => 'accepted'], ['kind' => 'withdrawal', 'channel' => 'sms', 'recipient' => '+255000000001', 'delivery' => $uuid(10), 'outcome' => 'accepted']], 'expected' => ['confirmed_tzs' => 12500, 'settled_tzs' => 12500, 'payout_tzs' => 2500]];
            $class = R27AcceptanceFixtures::class;
            $this->assertSame($manifest, $class::validate($manifest, $plan));
            foreach (['payments' => [], 'withdrawals' => [], 'notifications' => [], 'merchant' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'actor' => 3, 'expected' => ['confirmed_tzs' => 0, 'settled_tzs' => 0, 'payout_tzs' => 0]] as $key => $value) {
                $this->denies(fn () => $class::validate([...$manifest, $key => $value], $plan));
            }
            $bad = $manifest;
            $bad['withdrawals'][0]['reconciled'] = false;
            $this->denies(fn () => $class::validate($bad, $plan));
            $bad = $manifest;
            $bad['notifications'][0]['channel'] = 'sms';
            $this->denies(fn () => $class::validate($bad, $plan));
            $bad = $manifest;
            $bad['notifications'][0]['recipient'] = 'person@example.com';
            $this->denies(fn () => $class::validate($bad, $plan));
            $v = ['purpose' => 'fictional-r27-fixtures-v1'];
            foreach (['runtime', 'generation', 'release', 'store'] as $key) {
                $v[$key] = $context[$key];
            }
            $v = [...$v, 'plan' => $plan['id'], 'issued' => time(), 'expires' => $plan['expires'], 'manifest' => $manifest];
            $this->assertSame($manifest, $class::custody(StagingIdentity::signed($v, $secret), $context, $plan));
            $this->denies(fn () => $class::custody(StagingIdentity::signed([...$v, 'store' => 'other'], $secret), $context, $plan));
            $this->denies(fn () => StagingFinancialAuthority::current());
            $this->denies(fn () => StagingFundsAuthority::current());
        });
    }
}
