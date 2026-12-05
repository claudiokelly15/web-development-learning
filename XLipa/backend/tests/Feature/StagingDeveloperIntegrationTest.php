<?php

namespace Tests\Feature;

use App\Actions\Payments\FictionalWebhookTransport;
use App\Actions\Payments\PaymentStore;
use App\Models\User;
use App\Staging\StagingCapability;
use App\Staging\StagingDeveloperAuthority;
use App\Staging\StagingDeveloperLinkAdmission;
use App\Staging\StagingDeveloperMiddleware;
use App\Staging\StagingDeveloperPaymentAdmission;
use App\Staging\StagingDeveloperPaymentProvider;
use App\Staging\StagingDeveloperServiceProvider;
use App\Staging\StagingDeveloperServices;
use App\Staging\StagingIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class StagingDeveloperIntegrationTest extends TestCase
{
    public static function routes(): array
    {
        $merchant = str_repeat('0', 26);
        $id = '00000000-0000-4000-8000-000000000000';
        $base = 'merchants/'.$merchant.'/developer-products/';
        $api = 'fictional-api/v1/merchants/'.$merchant.'/';

        return [
            [$base.'credentials', 'GET', 'r26.products.read'],
            [$base.'credentials', 'POST', 'r26.credentials.issue'],
            [$base.'credentials/'.$id.'/revoke', 'POST', 'r26.credentials.revoke'],
            [$base.'webhooks', 'POST', 'r26.webhooks.register'],
            [$base.'webhooks/'.$id.'/disable', 'POST', 'r26.webhooks.disable'],
            [$api.'links', 'GET', 'r26.api.links.read'],
            [$api.'links', 'POST', 'r26.api.links.create'],
            [$api.'payments/'.$id, 'GET', 'r26.api.payments.read'],
            ['admin/developer-products/'.$merchant, 'GET', 'r26.chief.read'],
            [$api.'links', 'DELETE', null], [$api.'links', 'OPTIONS', null],
            [$api.'payments', 'POST', null], [$api.'webhooks', 'POST', null],
            [$api.'withdrawals', 'POST', null], [$base.'docs', 'POST', null],
            [$base.'webhooks/'.$id.'/replay', 'POST', null],
            ['admin/developer-products/'.$merchant, 'POST', null],
            [$api.'links/extra', 'GET', null], [$api.'links/', 'GET', null],
        ];
    }

    #[DataProvider('routes')]
    public function test_exact_method_and_resource_allowlist(string $path, string $method, ?string $action): void
    {
        $this->assertSame($action, StagingDeveloperMiddleware::action($path, $method));
    }

    public function test_operational_boot_has_no_developer_routes_or_payment_bindings(): void
    {
        $this->assertFalse(app()->bound('staging.context'));
        $this->assertFalse(Route::has('r26.products'));
        $this->assertFalse(Route::has('r26.api.links'));
        $this->assertFalse(app()->bound(PaymentStore::class));
        $this->assertFalse(StagingDeveloperAuthority::allows(StagingDeveloperAuthority::ACTIONS));
        $this->getJson('/fictional-api/v1/merchants/'.str_repeat('0', 26).'/links')->assertNotFound();
    }

    public function test_browser_payload_binding_ignores_only_csrf_and_canonicalizes_field_order(): void
    {
        $first = Request::create('/merchants/example/developer-products/credentials', 'POST', ['_token' => 'one', 'scopes' => ['links:read'], 'expires_at' => '1796500000000']);
        $second = Request::create('/merchants/example/developer-products/credentials', 'POST', ['expires_at' => '1796500000000', 'scopes' => ['links:read'], '_token' => 'two']);
        $this->assertSame(StagingDeveloperAuthority::digest($first), StagingDeveloperAuthority::digest($second));
        $second->request->set('scopes', ['links:write']);
        $this->assertNotSame(StagingDeveloperAuthority::digest($first), StagingDeveloperAuthority::digest($second));
        $second->request->set('extra', 'forged');
        $this->assertNotSame(StagingDeveloperAuthority::digest($first), StagingDeveloperAuthority::digest($second));
    }

    public function test_api_admission_binds_exact_raw_bytes(): void
    {
        $one = Request::create('/fictional-api/v1/merchants/example/links', 'POST', [], [], [], [], '{"amount_tzs":1}');
        $two = Request::create('/fictional-api/v1/merchants/example/links', 'POST', [], [], [], [], '{ "amount_tzs":1 }');
        $this->assertNotSame(StagingDeveloperAuthority::digest($one), StagingDeveloperAuthority::digest($two));
        $this->assertSame(hash('sha256', '{"amount_tzs":1}'), StagingDeveloperAuthority::digest($one));
    }

    public function test_admissions_deny_all_operations_without_independent_runtime(): void
    {
        $payment = new StagingDeveloperPaymentAdmission;
        foreach (['read', 'create', 'query', 'settle', 'withdraw'] as $operation) {
            $this->assertFalse($payment->authorized(1, 'merchant', $operation));
        }
        $this->assertFalse($payment->eventsAuthorized('fictional_mock'));
        $link = new StagingDeveloperLinkAdmission;
        $this->assertFalse($link->authorized(1, 'merchant'));
        foreach (['resolve', 'initiate', 'status'] as $operation) {
            $this->assertFalse($link->customerAuthorized('merchant', $operation));
        }
        $this->expectException(\LogicException::class);
        new StagingDeveloperServices;
    }

    public function test_read_only_provider_cannot_execute_or_validate_payment_events(): void
    {
        $provider = new StagingDeveloperPaymentProvider;
        $this->assertSame('fictional_mock', $provider->id());
        $this->assertSame([], $provider->capabilities());
        foreach ([fn () => $provider->create([]), fn () => $provider->query([]), fn () => $provider->verifyEvent('{}', 'forged', 0)] as $work) {
            try {
                $work();
                $this->fail('Developer provider executed a financial operation');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_transport_recorder_is_not_an_execution_bypass(): void
    {
        $before = getenv('XLIPA_SYNTHETIC_ONLY');
        $called = false;
        putenv('XLIPA_SYNTHETIC_ONLY=0');
        try {
            $transport = new FictionalWebhookTransport(function () use (&$called): int {
                $called = true;

                return 204;
            });
            try {
                $transport->send('https://receiver.example.test/events', '93.184.216.34', '{}', []);
                $this->fail('Transport admitted without signed runtime');
            } catch (HttpExceptionInterface $error) {
                $this->assertSame(503, $error->getStatusCode());
            }
            $this->assertFalse($called);
            $this->assertSame([], $transport->requests);
        } finally {
            putenv('XLIPA_SYNTHETIC_ONLY='.$before);
        }
    }

    public function test_developer_provider_does_not_register_without_signed_program_context(): void
    {
        app()->instance('staging.context', ['root' => str_replace('\\', '/', sys_get_temp_dir()).'/nonexistent-xlipa-r26']);
        $this->expectException(\LogicException::class);
        app()->register(StagingDeveloperServiceProvider::class);
    }

    public function test_capability_lookup_is_scoped_to_actor_merchant_action_and_resource(): void
    {
        $key = StagingDeveloperAuthority::key(1, 'r26.products.read', 'one', '/credentials');
        foreach ([[2, 'r26.products.read', 'one', '/credentials'], [1, 'r26.products.read', 'two', '/credentials'], [1, 'r26.credentials.issue', 'one', '/credentials'], [1, 'r26.products.read', 'one', '/webhooks']] as $parameters) {
            $this->assertNotSame($key, StagingDeveloperAuthority::key(...$parameters));
        }
    }

    public function test_signed_developer_capabilities_preserve_every_independent_binding_and_replay_check(): void
    {
        $root = str_replace('\\', '/', sys_get_temp_dir()).'/xlipa-r26-capability-'.bin2hex(random_bytes(8));
        mkdir($root);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $context = ['root' => $root, 'namespace' => 'xlipa-fictional-r21', 'issuer' => 'synthetic-custodian', 'runtime' => 'synthetic-runtime', 'release' => 'synthetic-release', 'generation' => 'synthetic-generation', 'store' => 'synthetic-store', 'expires' => time() + 600, 'public' => sodium_crypto_sign_publickey($pair)];
        $pdo = new \PDO('sqlite:'.$root.'/admission.sqlite');
        $pdo->exec('CREATE TABLE revoked(id TEXT PRIMARY KEY); CREATE TABLE commands(id TEXT PRIMARY KEY,capability TEXT NOT NULL); CREATE TABLE clock(observed INTEGER)');
        $pdo->exec('INSERT INTO clock VALUES('.time().')');
        $grant = [...array_diff_key($context, array_flip(['root', 'public'])), 'id' => str_repeat('a', 32), 'actor' => 7, 'merchant' => 'merchant-one', 'action' => 'r26.api.links.create', 'resource' => '/fictional-api/v1/merchants/merchant-one/links', 'version' => 3, 'issued' => time() - 1, 'expires' => time() + 300, 'command' => str_repeat('b', 32)];
        $service = new StagingCapability($context);
        $authorize = fn (array $claims) => $service->authorize(StagingIdentity::signed($claims, $secret), 7, 'merchant-one', 'r26.api.links.create', $grant['resource'], 3, $grant['command']);
        try {
            foreach (['namespace', 'issuer', 'runtime', 'release', 'generation', 'store', 'merchant', 'action', 'resource', 'command'] as $field) {
                try {
                    $authorize([...$grant, $field => 'wrong-binding']);
                    $this->fail('Accepted wrong '.$field);
                } catch (\LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
            foreach ([['actor' => 8], ['version' => 2], ['issued' => PHP_INT_MAX], ['expires' => 0]] as $change) {
                try {
                    $authorize([...$grant, ...$change]);
                    $this->fail('Accepted stale actor/version/time');
                } catch (\LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
            $authorize($grant);
            $this->assertSame(1, (int) $pdo->query('SELECT count(*) FROM commands')->fetchColumn());
            try {
                $authorize($grant);
                $this->fail('Accepted replayed developer command');
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $pdo = null;
            unlink($root.'/admission.sqlite');
            rmdir($root);
        }
    }

    public function test_staging_route_names_reuse_the_accepted_sidebar_without_editing_its_view(): void
    {
        $root = str_replace('\\', '/', sys_get_temp_dir()).'/xlipa-r26-route-'.bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root.'/developer-program.json', '{}');
        app()->instance('staging.context', ['root' => $root, 'public' => str_repeat('P', 32)]);
        try {
            app()->register(StagingDeveloperServiceProvider::class);
            foreach (['api', 'credentials', 'qr', 'buttons', 'webhooks', 'docs'] as $tab) {
                $this->assertSame('/merchants/'.str_repeat('0', 26).'/developer-products/'.$tab, route('isolated.developers.'.$tab, ['merchant' => str_repeat('0', 26)], false));
            }
            $this->assertSame('/admin/developer-products/'.str_repeat('0', 26), route('isolated.admin.api-governance', ['merchant' => str_repeat('0', 26)], false));
            $this->assertFalse(StagingDeveloperAuthority::allows(StagingDeveloperAuthority::ACTIONS));
            $limiter = RateLimiter::limiter('r26-management');
            $one = Request::create('/');
            $one->setUserResolver(fn () => (new User)->forceFill(['id' => 7]));
            $route = new \Illuminate\Routing\Route('POST', '/merchants/{merchant}', fn () => null);
            $route->bind(Request::create('/merchants/one', 'POST'));
            $one->setRouteResolver(fn () => $route);
            $first = $limiter($one);
            $this->assertSame(10, $first->maxAttempts);
            $route->setParameter('merchant', 'two');
            $this->assertNotSame($first->key, $limiter($one)->key);
        } finally {
            unlink($root.'/developer-program.json');
            rmdir($root);
        }
    }
}
