<?php

namespace Tests\Feature;

use App\Staging\R27AcceptanceFixtures;
use App\Staging\StagingCapability;
use App\Staging\StagingCommandState;
use App\Staging\StagingFinancialAuthority;
use App\Staging\StagingFixtureMethodEvidence;
use App\Staging\StagingFundsAuthority;
use App\Staging\StagingIdentity;
use App\Staging\StagingIngressAuthority;
use App\Staging\StagingP10MethodVerifier;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

class StagingIngressAuthorityTest extends TestCase
{
    public function test_r27_signed_claim_scope_and_result_inventory_are_exact(): void
    {
        require_once base_path('../scripts/r27-acceptance-fixtures.php');
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $sign = fn ($value) => StagingIdentity::signed($value, $secret);
        $chain = ['purpose' => 'fictional-r27-chain-v1', 'runtime' => 'one', 'generation' => 'one', 'release' => 'release', 'store' => 'store', 'plan' => 'p10', 'program' => 'program', 'actor' => 1, 'merchant' => 'tenant', 'version' => 1, 'email_version' => 1, 'membership' => 5, 'application' => 9, 'authority_version' => 3, 'profile_version' => 2, 'commands' => array_map(fn () => bin2hex(random_bytes(16)), range(0, 8)), 'expires' => time() + 90];
        $input = ['resource' => 'reference', 'amount_tzs' => 12500, 'currency' => 'TZS'];
        $claim = R27AcceptanceFixtures::claim($chain, 2, $input, 'predecessor', time());
        $check = fn ($envelope) => R27AcceptanceFixtures::validateStep($envelope, $public, $claim);
        $this->assertSame($claim, $check($sign($claim)));
        foreach (array_keys($claim) as $field) {
            $this->denies(fn () => $check($sign([...$claim, $field => 'altered'])));
        }
        foreach (['amount_tzs' => 12501, 'currency' => 'USD', 'resource' => 'other'] as $field => $changed) {
            $this->denies(fn () => $check($sign(R27AcceptanceFixtures::claim($chain, 2, [...$input, $field => $changed], 'predecessor', time()))));
        }
        $this->denies(fn () => $check([...$sign($claim), 'signature' => base64_encode(random_bytes(64))]));
        $this->denies(fn () => $check($sign([...$claim, 'extra' => true])));
        foreach ([['issued' => time() + 10], ['expires' => time() - 1]] as $delta) {
            $expired = [...$claim, ...$delta];
            $this->denies(fn () => R27AcceptanceFixtures::validateStep($sign($expired), $public, $expired));
        }
        $result = ['purpose' => 'fictional-r27-fixture-result-v1', 'expires' => time() + 60, 'categories' => range(1, 7), 'events' => range(1, 3), 'documents' => range(1, 4), 'deliveries' => range(1, 5), 'payout_tzs' => 2500];
        $verify = fn ($e) => R27AcceptanceFixtures::verifyResult($e, $public, $result);
        $this->assertSame($result, $verify($sign($result)));
        foreach (['categories', 'events', 'documents', 'deliveries'] as $key) {
            foreach (array_keys($result[$key]) as $index) {
                $bad = $result;
                unset($bad[$key][$index]);
                $this->denies(fn () => $verify($sign($bad)));
            }
        }
        $this->denies(fn () => $verify($sign([...$result, 'payout_tzs' => 2501])));
        $this->denies(fn () => R27AcceptanceFixtures::handle('prepare'));
        $this->denies(fn () => (new StagingFixtureMethodEvidence)->signature('{}', time()));
    }

    public function test_r27_concurrent_step_has_one_claim_and_interruption_is_not_replayed(): void
    {
        require_once base_path('../scripts/r27-acceptance-fixtures.php');
        StagingP10IntegrationTest::withBoundaryFixture(function (array $ctx, string $secret) {
            $dir = $ctx['root'];
            $chain = [...array_intersect_key($ctx, array_flip(['namespace', 'issuer', 'runtime', 'generation', 'release', 'store', 'expires'])), 'actor' => 1, 'merchant' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'version' => 1, 'commands' => array_map(fn () => bin2hex(random_bytes(16)), range(0, 8))];
            $claim = R27AcceptanceFixtures::claim($chain, 6, ['resource' => 'withdrawal', 'amount_tzs' => 2500, 'currency' => 'TZS'], 'advice', time());
            $signed = StagingIdentity::signed($claim, $secret);
            $child = <<<'PHP'
<?php
require $argv[1];
[$ctx,$signed]=unserialize(file_get_contents('php://stdin'),['allowed_classes'=>false]);
$c=$signed['value'];
$limit=microtime(true)+12;
touch(__DIR__.'/ready-'.$argv[2]);
while(!is_file(__DIR__.'/go')){
    if(microtime(true)>$limit){exit(9);}
    usleep(10000);
}
try{
    (new App\Staging\StagingCapability($ctx))->authorize($signed,1,$c['merchant'],$c['action'],$c['resource'],1,$c['command']);
    exit(0);
}catch(PDOException $e){
    exit($e->getCode()==='23000'?3:4);
}
PHP;
            file_put_contents($dir.'/race.php', $child);
            $processes = [];
            try {
                foreach ([1, 2] as $i) {
                    $processes[] = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0', '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,proc_open,exec,shell_exec,system,passthru,popen', $dir.'/race.php', base_path('vendor/autoload.php'), (string) $i], [['pipe', 'r'], ['file', $dir.'/out-'.$i, 'w'], ['file', $dir.'/err-'.$i, 'w']], $pipes, null, null, ['bypass_shell' => true]);
                    fwrite($pipes[0], serialize([$ctx, $signed]));
                    fclose($pipes[0]);
                }
                $limit = microtime(true) + 10;
                while ((! is_file($dir.'/ready-1') || ! is_file($dir.'/ready-2')) && microtime(true) < $limit) {
                    usleep(10000);
                }
                $this->assertFileExists($dir.'/ready-1');
                $this->assertFileExists($dir.'/ready-2');
                touch($dir.'/go');
                $codes = array_map('proc_close', $processes);
                sort($codes);
                $this->assertSame([0, 3], $codes);
            } finally {
                foreach ($processes as $process) {
                    if (is_resource($process)) {
                        proc_terminate($process);
                        proc_close($process);
                    }
                }
            }
            $db = new \PDO('sqlite:'.$dir.'/admission.sqlite');
            $this->assertSame(1, $db->query('SELECT count(*) FROM commands')->fetchColumn());
            $cap = new StagingCapability($ctx);
            $call = fn ($consume) => $cap->authorize($signed, 1, $claim['merchant'], $claim['action'], $claim['resource'], 1, $claim['command'], $consume);
            $call(false);
            StagingCommandState::begin($claim);
            $this->denies(fn () => StagingCommandState::assertNotUnresolved($claim));
            StagingCommandState::finish($claim, 'unresolved');
            $this->denies(fn () => $call(true));
            $this->denies(fn () => StagingCommandState::assertNotUnresolved($claim));
            $db->prepare('INSERT INTO revoked VALUES(?)')->execute([$claim['id']]);
            $this->denies(fn () => $call(false));
            $financial = new \PDO('sqlite:'.$dir.'/financial.sqlite');
            foreach (['ledger_postings', 'ledger_lifecycle_postings', 'funds_dispatches', 'analytics_methods', 'p10_deliveries'] as $table) {
                $this->assertSame(0, $financial->query("SELECT count(*) FROM $table")->fetchColumn());
            }
        });
    }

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
        StagingIngressAuthority::transition(['phase' => 'onboarding', 'actors' => $actors], $actors, 'quota');
        foreach (['bootstrap', 'p10', 'quota'] as $phase) {
            $this->denies(fn () => StagingIngressAuthority::transition(['phase' => $phase, 'actors' => $actors], $actors, 'quota'));
        }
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
