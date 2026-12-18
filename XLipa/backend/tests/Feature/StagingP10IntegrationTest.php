<?php

namespace Tests\Feature;

use App\Models\PlatformRoleAssignment;
use App\Models\User;
use App\Staging\FinancialSchema;
use App\Staging\StagingBoundary;
use App\Staging\StagingCapability;
use App\Staging\StagingCommandState;
use App\Staging\StagingFinancialAuthority;
use App\Staging\StagingFundsAuthority;
use App\Staging\StagingIdentity;
use App\Staging\StagingIngressAuthority;
use App\Staging\StagingP10Authority as Authority;
use App\Staging\StagingP10FundsAdmission;
use App\Staging\StagingP10LedgerAdmission;
use App\Staging\StagingP10Middleware;
use App\Staging\StagingP10NotificationTransport;
use App\Staging\StagingP10PaymentAdmission;
use App\Staging\StagingP10ServiceProvider;
use App\Staging\StagingP10Services;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\MockPaymentJourney;
use Tests\TestCase;

class StagingP10IntegrationTest extends TestCase
{
    use MockPaymentJourney;

    private string $merchant = '01m97v4cj7hxwhdzxgp09wgave';

    private string $source = '01234567-89ab-cdef-0123-456789abcdef';

    public static string $fixtureAnchor;

    /** Execute trusted source in a test namespace; never relax the production CLI/server guard or use its trust anchor. */
    public static function loadBoundaryFixture(): void
    {
        if (class_exists('Tests\\Feature\\R27BoundaryFixture\\StagingBoundary', false)) {
            return;
        }
        $aliases = 'use App\\Staging\\{FinancialSchema, StagingFinancialAuthority, StagingFundsAuthority, StagingCapability, StagingCommandState, WorkflowProvisioner, StagingDeveloperMiddleware, StagingDeveloperAuthority, StagingFundsMiddleware};';
        foreach (['StagingIdentity', 'StagingP10Authority', 'StagingIngressAuthority', 'StagingP10MethodVerifier', 'StagingBoundary', 'StagingP10Middleware'] as $class) {
            $source = file_get_contents(app_path('Staging/'.$class.'.php'));
            $source = str_replace('namespace App\\Staging;', 'namespace Tests\\Feature\\R27BoundaryFixture; '.$aliases, $source, $count);
            if ($count !== 1) {
                throw new \LogicException('Unexpected fixture namespace.');
            }
            $source = str_replace('__DIR__', var_export(dirname(app_path('Staging/'.$class.'.php')), true), $source);
            if ($class === 'StagingIdentity') {
                $source = str_replace("return str_replace('\\\\', '/', dirname(".var_export(app_path('Staging'), true).", 3)).'/scripts/.staging';", 'return \\Tests\\Feature\\StagingP10IntegrationTest::$fixtureAnchor;', $source, $count);
                if ($count !== 1) {
                    throw new \LogicException('Unexpected fixture trust anchor.');
                }
            }
            if ($class === 'StagingBoundary' || $class === 'StagingP10Authority') {
                $source = str_replace("PHP_SAPI === 'cli-server' && ! app()->runningInConsole() && ! app()->runningUnitTests()", "PHP_SAPI === 'cli' && app()->runningUnitTests()", $source, $count);
                if ($count !== 1) {
                    throw new \LogicException('Unexpected production entry guard.');
                }
            }
            eval(substr($source, 5));
        }
        // Stop valid command fixtures before real service construction: no operational trust or business work.
        eval('namespace Tests\\Feature\\R27BoundaryFixture; final class StagingP10Services { public function __construct() { throw new \\RuntimeException("Isolated interruption after command begin"); } }');
    }

    /** Ephemeral signing/store fixtures, never StagingRuntime provisioning, a listener, or a custodian command. */
    public static function withBoundaryFixture(callable $work): mixed
    {
        self::loadBoundaryFixture();
        $directory = str_replace('\\', '/', sys_get_temp_dir()).'/xlipa-r27-boundary-'.bin2hex(random_bytes(8));
        mkdir($directory);
        self::$fixtureAnchor = $directory;
        $id = 'run-'.bin2hex(random_bytes(16));
        $root = $directory.'/'.$id;
        mkdir($root);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $save = fn (string $path, array $value) => file_put_contents($path, StagingIdentity::encode($value));
        $save($directory.'/issuer-public.json', ['issuer' => 'isolated-boundary', 'public' => base64_encode($public)]);
        $save($root.'/owner.json', ['runtime' => $id, 'generation' => $id, 'namespace' => 'xlipa-fictional-r21']);
        $save($root.'/app-key.json', ['key' => 'base64:'.base64_encode(str_repeat('T', 32))]);
        foreach (['storage', 'storage/framework', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache'] as $path) {
            mkdir($root.'/'.$path);
        }
        $context = ['namespace' => 'xlipa-fictional-r21', 'issuer' => 'isolated-boundary', 'runtime' => $id, 'generation' => $id, 'store' => bin2hex(random_bytes(16)), 'root' => $root,
            'origin' => StagingIdentity::ORIGIN, 'profile' => 'foundation', 'release' => StagingIdentity::release(), 'issued' => time() - 1, 'expires' => time() + 300,
            'financial_profile' => FinancialSchema::VERSION, 'financial_program' => StagingFinancialAuthority::VERSION, 'funds_program' => StagingFundsAuthority::VERSION];
        DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($root.'/workflow.sqlite'));
        foreach (['workflow', 'financial', 'admission'] as $kind) {
            $pdo = new PDO('sqlite:'.$root.'/'.$kind.'.sqlite');
            $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON; PRAGMA application_id=17027; PRAGMA user_version=1');
            $context['headers'][$kind] = ['application' => 17027, 'version' => 1];
            if ($kind !== 'workflow') {
                $pdo->exec('CREATE TABLE staging_identity(runtime TEXT NOT NULL,generation TEXT NOT NULL,profile TEXT NOT NULL)');
                $pdo->prepare('INSERT INTO staging_identity VALUES(?,?,?)')->execute([$id, $id, $kind === 'financial' ? 'unprovisioned-r22' : 'admission-r21']);
            }
            if ($kind === 'financial') {
                FinancialSchema::create($pdo, $context);
            }
            if ($kind === 'admission') {
                $pdo->exec('CREATE TABLE revoked(id TEXT PRIMARY KEY); CREATE TABLE clock(observed INTEGER); INSERT INTO clock VALUES(0); CREATE TABLE commands(id TEXT PRIMARY KEY,capability TEXT NOT NULL)');
            }
            $context['schemas'][$kind] = StagingIdentity::schema($pdo);
            $pdo = null;
        }
        $save($root.'/manifest.json', StagingIdentity::signed($context, $secret));
        foreach (['r27-custody.json', 'r27-recipients.json', 'r25-keys.json'] as $file) {
            $save($root.'/'.$file, ['fixture' => bin2hex(random_bytes(16))]);
        }
        $program = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'generation', 'release', 'store', 'root', 'expires'])), 'program' => Authority::VERSION];
        foreach (['r27-custody.json', 'r27-recipients.json', 'r25-keys.json'] as $file) {
            $program['files'][$file] = hash_file('sha256', $root.'/'.$file);
        }
        foreach (['merchants/p10', 'admin/p10'] as $view) {
            $program['views'][$view] = hash_file('sha256', resource_path('views/'.$view.'.blade.php'));
        }
        $program['control'] = hash_file('sha256', base_path('../scripts/p10-control.php'));
        $save($root.'/r27-program.json', StagingIdentity::signed($program, $secret));
        $save($root.'/r27-capabilities.json', ['chief-scopes' => [], 'grants' => []]);
        $originalContext = app()->bound('staging.context') ? app('staging.context') : null;
        $originalDatabase = config('database.connections.sqlite.database');
        try {
            config(['database.connections.sqlite.database' => $root.'/workflow.sqlite']);
            DB::purge('sqlite');
            $context['public'] = $public;
            app()->instance('staging.context', $context);

            return $work($context, $secret, $program, $save);
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => $originalDatabase]);
            app()->offsetUnset('staging.context');
            if ($originalContext !== null) {
                app()->instance('staging.context', $originalContext);
            }
            gc_collect_cycles();
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }

    public static function boundaryResponse(Request $request, ?callable $next = null): Response
    {
        app()->instance('request', $request);

        return (new R27BoundaryFixture\StagingBoundary)->handle($request, $next ?? fn () => response('<html><body>Fictional fixture</body></html>', 200, ['Content-Type' => 'text/html', 'X-Content-Type-Options' => 'nosniff']));
    }

    private function httpDenied(callable $work, int $status = 403): void
    {
        try {
            $work();
            $this->fail('Boundary accepted a denied fixture.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    public function test_production_boundary_still_denies_unit_test_entry(): void
    {
        app()->instance('staging.context', []);
        $this->httpDenied(fn () => (new StagingBoundary)->handle(Request::create(StagingIdentity::ORIGIN.'/admin/reports'), fn () => $this->fail('Production entry reached callback.')), 503);
    }

    public function test_boundary_revalidates_signed_program_runtime_and_each_pinned_artifact(): void
    {
        self::withBoundaryFixture(function (array $context, string $secret, array $program, callable $save): void {
            $request = Request::create(StagingIdentity::ORIGIN.'/admin/reports');
            $this->assertSame(200, self::boundaryResponse($request)->getStatusCode());
            $path = $context['root'].'/r27-program.json';
            $valid = StagingIdentity::signed($program, $secret);
            unlink($path);
            $this->httpDenied(fn () => self::boundaryResponse($request));
            $save($path, ['value' => $program, 'signature' => base64_encode(str_repeat('x', 64))]);
            $this->httpDenied(fn () => self::boundaryResponse($request));
            $otherPair = sodium_crypto_sign_keypair();
            $save($path, StagingIdentity::signed($program, sodium_crypto_sign_secretkey($otherPair)));
            $this->httpDenied(fn () => self::boundaryResponse($request));
            foreach (['issuer', 'runtime', 'generation', 'release', 'store', 'program', 'expires'] as $key) {
                $save($path, StagingIdentity::signed([...$program, $key => $key === 'expires' ? time() - 1 : 'wrong'], $secret));
                $this->httpDenied(fn () => self::boundaryResponse($request));
            }
            foreach (['r27-custody.json', 'r27-recipients.json', 'r25-keys.json'] as $file) {
                $save($path, $valid);
                $original = file_get_contents($context['root'].'/'.$file);
                file_put_contents($context['root'].'/'.$file, '{}');
                $this->httpDenied(fn () => self::boundaryResponse($request));
                file_put_contents($context['root'].'/'.$file, $original);
            }
            foreach (['merchants/p10', 'admin/p10', 'control'] as $pin) {
                $bad = $program;
                if ($pin === 'control') {
                    $bad['control'] = str_repeat('0', 64);
                } else {
                    $bad['views'][$pin] = str_repeat('0', 64);
                }
                $save($path, StagingIdentity::signed($bad, $secret));
                $this->httpDenied(fn () => self::boundaryResponse($request));
            }
            $save($path, $valid);
            $manifest = StagingIdentity::verified(StagingIdentity::read($context['root'].'/manifest.json'), $context['public']);
            $save($context['root'].'/manifest.json', StagingIdentity::signed([...$manifest, 'expires' => time() - 1], $secret));
            $this->httpDenied(fn () => self::boundaryResponse($request));
            $save($context['root'].'/manifest.json', StagingIdentity::signed($manifest, $secret));
            $this->assertSame(200, self::boundaryResponse($request)->getStatusCode());
        });
    }

    public function test_boundary_admits_only_exact_http_shapes_and_preserves_html_attachment_and_error_headers(): void
    {
        self::withBoundaryFixture(function (): void {
            $base = '/merchants/'.$this->merchant;
            $paths = [$base.'/reports', $base.'/notifications', $base.'/documents/payment/'.$this->source, $base.'/documents/settlement/'.$this->source, $base.'/notifications/'.$this->source.'/document', '/admin/reports', '/admin/reports?format=csv', '/admin/reports?format=pdf'];
            foreach ($paths as $path) {
                $response = self::boundaryResponse(Request::create(StagingIdentity::ORIGIN.$path));
                $this->assertSame(200, $response->getStatusCode());
                $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
                $this->assertStringContainsString("script-src 'self'", $response->headers->get('Content-Security-Policy'));
                $this->assertStringContainsString('data-xlipa-staging="fictional"', $response->getContent());
            }
            foreach (['csv' => 'text/csv', 'pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $format => $type) {
                foreach ([200, 403, 503] as $status) {
                    $response = self::boundaryResponse(Request::create(StagingIdentity::ORIGIN.$base.'/reports/export/'.$format), fn () => response('fixture', $status, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="fixture.'.$format.'"', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff']));
                    $this->assertSame($status, $response->getStatusCode());
                    $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
                    $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
                    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                    $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
                    $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
                    $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
                }
            }
            foreach (['HEAD', 'POST', 'PUT', 'DELETE'] as $method) {
                $this->httpDenied(fn () => self::boundaryResponse(Request::create(StagingIdentity::ORIGIN.$base.'/reports', $method)));
            }
            foreach ([$base.'/reports/export/json', $base.'/reports/extra', $base.'/documents/payment/not-a-uuid', '/merchants/short/reports', $base.'/notifications/sweep', '/r27/merchants/'.$this->merchant.'/notifications/sweep', '/r27/merchants/'.$this->merchant.'/notifications/deliveries/'.$this->source.'/attempt', '/admin/reports?format=xlsx', $base.'/notifications?extra=1', $base.'/reports?range=today&%72ange=week', $base.'/reports?range[]=today', $base.'/reports?tenant=other'] as $path) {
                $this->httpDenied(fn () => self::boundaryResponse(Request::create(StagingIdentity::ORIGIN.$path)));
            }
            $blank = Request::create(StagingIdentity::ORIGIN.$base.'/reports?range=month&from=&to=');
            $blank->query->replace(['range' => 'month', 'from' => null, 'to' => null]);
            $this->assertSame(200, self::boundaryResponse($blank)->getStatusCode());
            $this->httpDenied(fn () => self::boundaryResponse(Request::create('http://127.0.0.1:18762'.$base.'/reports')));
            $post = Request::create(StagingIdentity::ORIGIN.$base.'/notifications/preferences', 'POST', ['mode' => 'daily'], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'mode=daily');
            $this->httpDenied(fn () => self::boundaryResponse($post));
            $post->headers->set('Origin', StagingIdentity::ORIGIN);
            $this->assertSame(200, self::boundaryResponse($post)->getStatusCode());
            $post->setUserResolver(fn () => new User);
            $post->setLaravelSession(app('session')->driver());
            $next = fn (Request $request) => (new R27BoundaryFixture\StagingP10Middleware)->handle($request, fn () => $this->fail('Missing CSRF reached controller.'));
            $this->httpDenied(fn () => self::boundaryResponse($post, $next));
            $invalidToken = Request::create(StagingIdentity::ORIGIN.$base.'/notifications/preferences', 'POST', ['mode' => 'daily', '_token' => 'wrong'], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ORIGIN' => StagingIdentity::ORIGIN], 'mode=daily&_token=wrong');
            $invalidToken->setUserResolver(fn () => new User);
            $invalidToken->setLaravelSession(app('session')->driver());
            $this->httpDenied(fn () => self::boundaryResponse($invalidToken, $next));
            $post->headers->set('Origin', 'https://example.test');
            $this->httpDenied(fn () => self::boundaryResponse($post));
        });
    }

    public function test_global_program_eligibility_never_grants_controller_authority_and_interrupted_commands_stay_unresolved(): void
    {
        [$owner, $merchant] = $this->eligible();
        $owner = $owner->fresh();
        $merchant = $merchant->fresh();
        self::withBoundaryFixture(function (array $context, string $secret, array $program, callable $save) use ($owner, $merchant): void {
            $resource = '/merchants/'.$merchant->id.'/reports/export/pdf';
            $request = Request::create(StagingIdentity::ORIGIN.$resource);
            $request->setUserResolver(fn () => $owner);
            $request->setLaravelSession(app('session')->driver());
            $request->session()->put('auth_version', $owner->auth_version);
            $next = fn (Request $request) => (new R27BoundaryFixture\StagingP10Middleware)->handle($request, fn () => $this->fail('Unadmitted controller operation executed.'));
            $before = hash_file('sha256', $context['root'].'/financial.sqlite');
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $claims = R27BoundaryFixture\StagingP10Authority::actorClaims($owner, $merchant, 'r27.reports.export');
            $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), 'id' => bin2hex(random_bytes(16)), 'issued' => time() - 1, 'expires' => time() + 60,
                'actor' => $owner->id, 'merchant' => $merchant->id, 'action' => 'r27.reports.export', 'resource' => $resource, 'method' => 'GET', 'payload_hash' => Authority::digest('r27.reports.export', []), 'version' => $owner->auth_version, 'email_version' => $owner->email_binding_version, 'command' => bin2hex(random_bytes(16)), ...$claims];
            $key = Authority::key($owner->id, $merchant->id, $c['action'], $resource);
            $save($context['root'].'/r27-capabilities.json', ['chief-scopes' => [], 'grants' => [$key => ['value' => $c, 'signature' => base64_encode(str_repeat('x', 64))]]]);
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $save($context['root'].'/r27-capabilities.json', ['chief-scopes' => [], 'grants' => [$key => StagingIdentity::signed($c, $secret)]]);
            $request->query->set('range', 'today');
            $request->server->set('QUERY_STRING', 'range=today');
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $request->query->replace([]);
            $request->server->set('QUERY_STRING', '');
            $request->session()->put('auth_version', $owner->auth_version + 1);
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $request->session()->put('auth_version', $owner->auth_version);
            $pdo = new PDO('sqlite:'.$context['root'].'/admission.sqlite');
            $this->assertSame(0, (int) $pdo->query('SELECT count(*) FROM commands')->fetchColumn());
            unset($pdo);
            try {
                self::boundaryResponse($request, $next);
                $this->fail('Expected fixture interruption.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Isolated interruption after command begin', $error->getMessage());
            }
            $this->assertSame('unresolved', file_get_contents($context['root'].'/workflow-command-'.$c['command'].'.outcome'));
            $this->assertFalse($request->attributes->has('staging.p10.command'));
            $this->denied(fn () => StagingCommandState::assertNotUnresolved($c));
            file_put_contents($context['root'].'/workflow-command-'.$c['command'].'.outcome', 'unknown');
            $this->denied(fn () => StagingCommandState::assertNotUnresolved($c));
            file_put_contents($context['root'].'/workflow-command-'.$c['command'].'.outcome', 'unresolved');
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $this->assertSame($before, hash_file('sha256', $context['root'].'/financial.sqlite'));
            $pdo = new PDO('sqlite:'.$context['root'].'/admission.sqlite');
            $this->assertSame(1, (int) $pdo->query('SELECT count(*) FROM commands')->fetchColumn());
            unset($pdo);
        });
    }

    public function test_scoped_method_verifier_checks_signed_provenance_and_historical_received_clock(): void
    {
        [$owner, $merchant] = $this->eligible();
        $owner = $owner->fresh();
        $merchant = $merchant->fresh();
        self::withBoundaryFixture(function (array $context, string $secret, array $program, callable $save) use ($owner, $merchant): void {
            $key = random_bytes(32);
            $clock = 1700000000000;
            $facts = ['event_id' => $this->source, 'merchant_id' => $merchant->id, 'payment_reference' => $this->source, 'confirmation_id' => '11234567-89ab-cdef-0123-456789abcdef', 'amount_tzs' => 12500, 'currency' => 'TZS', 'method' => 'synthetic_bank', 'occurred_at' => $clock];
            $body = StagingIdentity::encode($facts);
            $signature = hash_hmac('sha256', 'xlipa-fictional-method-v1:'.$body, $key);
            $keyId = bin2hex(random_bytes(16));
            $save($context['root'].'/r27-method-key.json', ['key_id' => $keyId, 'key' => base64_encode($key)]);
            $program['method'] = ['key' => hash_file('sha256', $context['root'].'/r27-method-key.json')];
            $save($context['root'].'/r27-program.json', StagingIdentity::signed($program, $secret));
            $metadata = ['purpose' => 'fictional-r27-method-v1'];
            foreach (['runtime', 'generation', 'release', 'store'] as $field) {
                $metadata[$field] = $context[$field];
            }
            $metadata = [...$metadata, 'key_id' => $keyId, 'key_hash' => hash('sha256', $key), 'merchants' => [$merchant->id], 'rows' => [['merchant' => $merchant->id, 'payment' => $facts['payment_reference'], 'confirmation' => $facts['confirmation_id'], 'body_hash' => hash('sha256', $body), 'signature' => $signature, 'received_at' => $clock, 'provenance' => 'fresh-signed-fixture']], 'issued' => time(), 'expires' => $context['expires']];
            $save($context['root'].'/r27-method.json', StagingIdentity::signed($metadata, $secret));
            $resource = '/merchants/'.$merchant->id.'/reports';
            $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), 'id' => bin2hex(random_bytes(16)), 'issued' => time() - 1, 'expires' => time() + 60,
                'actor' => $owner->id, 'merchant' => $merchant->id, 'action' => 'r27.reports.read', 'resource' => $resource, 'method' => 'GET', 'payload_hash' => Authority::digest('r27.reports.read', []), 'version' => $owner->auth_version, 'email_version' => $owner->email_binding_version, 'command' => null, ...R27BoundaryFixture\StagingP10Authority::actorClaims($owner, $merchant, 'r27.reports.read')];
            $request = Request::create(StagingIdentity::ORIGIN.$resource);
            $request->setLaravelSession(app('session')->driver());
            $request->session()->put('auth_version', $owner->auth_version);
            $request->attributes->set('staging.p10.command', StagingIdentity::signed($c, $secret));
            app()->instance('request', $request);
            auth()->setUser($owner);
            $verifier = new R27BoundaryFixture\StagingP10MethodVerifier;
            $this->assertSame($facts, $verifier->verify($body, $signature, $clock));
            $this->httpDenied(fn () => $verifier->verify($body, hash_hmac('sha256', 'xlipa-fictional-method-v1:'.$body, random_bytes(32)), $clock), 401);
            $this->httpDenied(fn () => $verifier->verify($body, $signature, $clock + 600000), 422);
            $save($context['root'].'/r27-method.json', StagingIdentity::signed([...$metadata, 'rows' => []], $secret));
            $withoutProvenance = new R27BoundaryFixture\StagingP10MethodVerifier;
            $this->denied(fn () => $withoutProvenance->verify($body, $signature, $clock));
            $this->denied(fn () => $verifier->verify($body, $signature, $clock));
            $save($context['root'].'/r27-method-key.json', ['key_id' => $keyId, 'key' => base64_encode(random_bytes(32))]);
            $this->denied(fn () => new R27BoundaryFixture\StagingP10MethodVerifier);
            $this->assertFalse(method_exists($verifier, 'signature'));
        });
    }

    public function test_signed_checkpoint_stops_before_services_and_preserves_consumption_and_unresolved_outcome(): void
    {
        [$owner, $merchant] = $this->eligible();
        $owner = $owner->fresh();
        $merchant = $merchant->fresh();
        self::withBoundaryFixture(function (array $context, string $secret, array $program, callable $save) use ($owner, $merchant): void {
            $resource = '/merchants/'.$merchant->id.'/reports/export/pdf';
            $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), 'id' => bin2hex(random_bytes(16)), 'issued' => time() - 1, 'expires' => time() + 60,
                'actor' => $owner->id, 'merchant' => $merchant->id, 'action' => 'r27.reports.export', 'resource' => $resource, 'method' => 'GET', 'payload_hash' => Authority::digest('r27.reports.export', []), 'version' => $owner->auth_version, 'email_version' => $owner->email_binding_version, 'command' => bin2hex(random_bytes(16)), ...R27BoundaryFixture\StagingP10Authority::actorClaims($owner, $merchant, 'r27.reports.export')];
            $save($context['root'].'/r27-capabilities.json', ['chief-scopes' => [], 'grants' => [Authority::key($owner->id, $merchant->id, $c['action'], $resource) => StagingIdentity::signed($c, $secret)]]);
            $plan = ['namespace' => $context['namespace'], 'purpose' => StagingIngressAuthority::PURPOSE];
            foreach (['issuer', 'runtime', 'generation', 'release', 'origin', 'store', 'headers', 'schemas'] as $field) {
                $plan[$field] = $context[$field];
            }
            $other = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
            $plan = [...$plan, 'pins' => StagingIngressAuthority::pins(), 'id' => bin2hex(random_bytes(16)), 'actors' => [['actor' => $owner->id, 'role' => 'merchant', 'merchant' => $merchant->id], ['actor' => $owner->id + 100, 'role' => 'merchant', 'merchant' => $other], ['actor' => $owner->id + 101, 'role' => 'chief_admin', 'merchant' => null], ['actor' => $owner->id + 102, 'role' => 'admin', 'merchant' => null]], 'merchants' => [$merchant->id, $other], 'applications' => [], 'phase' => 'p10', 'issued' => time() - 1, 'expires' => $context['expires']];
            $save($context['root'].'/r27-ingress.json', StagingIdentity::signed($plan, $secret));
            $checkpoint = ['purpose' => 'fictional-r27-after-begin'];
            foreach (['runtime', 'generation', 'release', 'store', 'actor', 'merchant', 'action', 'resource', 'command', 'expires'] as $field) {
                $checkpoint[$field] = $c[$field];
            }
            $request = Request::create(StagingIdentity::ORIGIN.$resource);
            $request->setUserResolver(fn () => $owner);
            $request->setLaravelSession(app('session')->driver());
            $request->session()->put('auth_version', $owner->auth_version);
            $next = fn (Request $r) => (new R27BoundaryFixture\StagingP10Middleware)->handle($r, fn () => $this->fail('Checkpoint invoked a business service.'));
            $before = hash_file('sha256', $context['root'].'/financial.sqlite');
            $save($context['root'].'/r27-interruption.json', ['value' => $checkpoint, 'signature' => base64_encode(str_repeat('x', 64))]);
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $this->assertFileDoesNotExist($context['root'].'/workflow-command-'.$c['command'].'.claimed');
            $save($context['root'].'/r27-interruption.json', StagingIdentity::signed($checkpoint, $secret));
            try {
                self::boundaryResponse($request, $next);
                $this->fail('Signed checkpoint did not interrupt.');
            } catch (\Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException $error) {
                $this->assertSame(503, $error->getStatusCode());
                $this->assertSame('Authorized fictional checkpoint after durable begin.', $error->getMessage());
            }
            $this->assertSame('unresolved', file_get_contents($context['root'].'/workflow-command-'.$c['command'].'.outcome'));
            $this->httpDenied(fn () => self::boundaryResponse($request, $next));
            $this->denied(fn () => StagingCommandState::assertNotUnresolved($c));
            $this->assertSame($before, hash_file('sha256', $context['root'].'/financial.sqlite'));
        });
    }

    private function fixture(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [['namespace' => 'xlipa-fictional-r21', 'issuer' => 'isolated-issuer', 'runtime' => 'fixture', 'release' => 'fixture-release', 'generation' => 'fixture-generation', 'store' => 'fixture-store', 'expires' => time() + 300, 'public' => sodium_crypto_sign_publickey($pair)], sodium_crypto_sign_secretkey($pair)];
    }

    private function grant(array $context, string $secret, string $action, string $resource, string $method = 'GET', array $input = []): array
    {
        $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), 'id' => bin2hex(random_bytes(16)), 'issued' => time() - 1, 'expires' => time() + 60,
            'actor' => 1, 'merchant' => $this->merchant, 'action' => $action, 'resource' => $resource, 'method' => $method, 'payload_hash' => Authority::digest($action, $input), 'version' => 1, 'email_version' => 1,
            'command' => Authority::mutating($action) ? bin2hex(random_bytes(16)) : null,
            ...(Authority::chief($action) ? ['role_hash' => 'role'] : ['membership' => 'member', 'authority_version' => 1, 'application' => 'application', 'profile_version' => 1])];

        return StagingIdentity::signed($c, $secret);
    }

    private function denied(callable $work): void
    {
        try {
            $work();
            $this->fail('Independent P10 boundary accepted an invalid claim.');
        } catch (\LogicException|BindingResolutionException|AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_all_eleven_signed_actions_bind_exact_resource_method_query_and_command_class(): void
    {
        [$context, $secret] = $this->fixture();
        $base = '/merchants/'.$this->merchant;
        $cases = [
            ['r27.reports.read', $base.'/reports', 'GET', ['range' => 'today']],
            ['r27.reports.export', $base.'/reports/export/xlsx', 'GET', []],
            ['r27.notifications.read', $base.'/notifications', 'GET', []],
            ['r27.preferences.update', $base.'/notifications/preferences', 'POST', ['mode' => 'daily']],
            ['r27.documents.payment', $base.'/documents/payment/'.$this->source, 'GET', []],
            ['r27.documents.settlement', $base.'/documents/settlement/'.$this->source, 'GET', []],
            ['r27.documents.notification', $base.'/notifications/'.$this->source.'/document', 'GET', []],
            ['r27.chief.reports.read', '/admin/reports', 'GET', []],
            ['r27.chief.reports.export', '/admin/reports', 'GET', ['format' => 'pdf']],
            ['r27.notifications.sweep', '/r27/merchants/'.$this->merchant.'/notifications/sweep', 'CLI', []],
            ['r27.notifications.attempt', '/r27/merchants/'.$this->merchant.'/notifications/deliveries/'.$this->source.'/attempt', 'CLI', ['outcome' => 'accepted']],
        ];
        $this->assertSame(Authority::ACTIONS, array_column($cases, 0));
        foreach ($cases as [$action, $resource, $method, $input]) {
            $envelope = $this->grant($context, $secret, $action, $resource, $method, $input);
            $this->assertSame($action, Authority::binding($envelope, $context, 1, $this->merchant, $action, $resource, $method, $input, 1)['action']);
            $this->denied(fn () => Authority::binding($envelope, $context, 2, $this->merchant, $action, $resource, $method, $input, 1));
            $this->denied(fn () => Authority::binding($envelope, $context, 1, str_repeat('a', 26), $action, $resource, $method, $input, 1));
            $this->denied(fn () => Authority::binding($envelope, $context, 1, $this->merchant, $action, $resource.'/extra', $method, $input, 1));
            $this->denied(fn () => Authority::binding($envelope, $context, 1, $this->merchant, $action, $resource, 'HEAD', $input, 1));
            $this->denied(fn () => Authority::binding($envelope, $context, 1, $this->merchant, $action, $resource, $method, $input, 2));
        }
    }

    public function test_signed_but_stale_forged_or_wrong_identity_claims_are_rejected(): void
    {
        [$context, $secret] = $this->fixture();
        $resource = '/merchants/'.$this->merchant.'/reports';
        $grant = $this->grant($context, $secret, 'r27.reports.read', $resource);
        foreach (['namespace', 'issuer', 'runtime', 'release', 'generation', 'store', 'action', 'resource', 'payload_hash'] as $field) {
            $bad = $grant['value'];
            $bad[$field] = 'wrong';
            $this->denied(fn () => Authority::binding(StagingIdentity::signed($bad, $secret), $context, 1, $this->merchant, 'r27.reports.read', $resource, 'GET', [], 1));
        }
        foreach ([['expires' => time() - 1], ['issued' => time() + 60], ['expires' => time() + 301], ['command' => str_repeat('a', 32)], ['extra' => 'claim']] as $changes) {
            $this->denied(fn () => Authority::binding(StagingIdentity::signed([...$grant['value'], ...$changes], $secret), $context, 1, $this->merchant, 'r27.reports.read', $resource, 'GET', [], 1));
        }
        $grant['value']['actor'] = 2;
        $this->denied(fn () => Authority::binding($grant, $context, 2, $this->merchant, 'r27.reports.read', $resource, 'GET', [], 1));
    }

    public function test_audited_get_replay_revocation_retirement_and_clock_rollback_use_durable_admission(): void
    {
        [$context, $secret] = $this->fixture();
        $directory = str_replace('\\', '/', sys_get_temp_dir()).'/xlipa-r27-unit-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $context['root'] = $directory;
        $pdo = new PDO('sqlite:'.$directory.'/admission.sqlite');
        $pdo->exec('CREATE TABLE revoked(id TEXT PRIMARY KEY); CREATE TABLE clock(observed INTEGER); INSERT INTO clock VALUES(0); CREATE TABLE commands(id TEXT PRIMARY KEY,capability TEXT NOT NULL)');
        $resource = '/merchants/'.$this->merchant.'/reports/export/pdf';
        $grant = $this->grant($context, $secret, 'r27.reports.export', $resource);
        $c = $grant['value'];
        $capability = new StagingCapability($context);
        $call = fn (bool $consume = true) => $capability->authorize($grant, 1, $this->merchant, $c['action'], $resource, 1, $c['command'], $consume);
        try {
            $this->denied(fn () => $call(false));
            $call();
            $call(false);
            $this->assertSame(1, (int) $pdo->query('SELECT count(*) FROM commands')->fetchColumn());
            try {
                $call();
                $this->fail('Audited GET replay was accepted.');
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
            $pdo->exec('UPDATE clock SET observed='.(time() + 600));
            $this->denied(fn () => $call(false));
            $pdo->exec('UPDATE clock SET observed=0');
            $pdo->prepare('INSERT INTO revoked VALUES(?)')->execute([$c['id']]);
            $this->denied(fn () => $call(false));
            $pdo->exec('DELETE FROM revoked');
            file_put_contents($directory.'/retired', 'retired isolated fixture');
            $this->denied(fn () => $call(false));
        } finally {
            unset($capability, $pdo);
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_query_and_form_aliases_duplicates_unknown_claims_and_nested_values_are_rejected(): void
    {
        foreach (['range=today&range=week', 'ra.nge=today', 'range[]=today', 'range=today&%72ange=week'] as $query) {
            $request = Request::create('/merchants/'.$this->merchant.'/reports?'.$query);
            $this->denied(fn () => Authority::requestInput($request));
        }
        foreach ([['tenant' => $this->merchant], ['range' => ['today']]] as $input) {
            $this->denied(fn () => Authority::input('r27.reports.read', $input));
        }
        $this->denied(fn () => Authority::input('r27.chief.reports.export', ['format' => 'xlsx']));
        $this->denied(fn () => Authority::input('r27.preferences.update', ['mode' => 'sms']));
        $this->assertNull(Authority::action('/merchants/'.$this->merchant.'/reports', 'HEAD'));
        $this->assertTrue(Authority::covers('/merchants/'.$this->merchant.'/reports'));
        $this->assertFalse(Authority::covers('/merchants/'.$this->merchant.'/finances/wallet'));
    }

    public function test_signed_report_filters_preserve_blank_dates_after_laravel_normalization(): void
    {
        [$context, $secret] = $this->fixture();
        $resource = '/merchants/'.$this->merchant.'/reports';
        $input = ['range' => 'month', 'from' => '', 'to' => '', 'status' => '', 'method' => '', 'source' => ''];
        $request = Request::create($resource.'?'.http_build_query($input));
        $request->query->replace(['range' => 'month', 'from' => null, 'to' => null, 'status' => null, 'method' => null, 'source' => null]);
        $this->assertSame($input, Authority::requestInput($request));
        $grant = $this->grant($context, $secret, 'r27.reports.read', $resource, 'GET', $input);
        $this->assertSame('r27.reports.read', Authority::binding($grant, $context, 1, $this->merchant, 'r27.reports.read', $resource, 'GET', Authority::requestInput($request), 1)['action']);
        $request->query->set('range', 'week');
        $this->denied(fn () => Authority::requestInput($request));
    }

    public function test_current_owner_and_non_conflicted_chief_claims_do_not_grant_staff_or_cross_role_access(): void
    {
        [$owner, $merchant] = $this->eligible();
        $owner = $owner->fresh();
        $merchant = $merchant->fresh();
        $claims = Authority::actorClaims($owner, $merchant, 'r27.reports.read');
        $this->assertSame($merchant->profile_version, $claims['profile_version']);
        $chief = $this->chief();
        $this->assertArrayHasKey('role_hash', Authority::actorClaims($chief, $merchant, 'r27.chief.reports.read'));
        $this->denied(fn () => Authority::actorClaims($chief, $merchant, 'r27.preferences.update'));
        $this->denied(fn () => Authority::actorClaims($chief, $merchant, 'r27.notifications.sweep'));
        $this->denied(fn () => Authority::actorClaims($chief, $merchant, 'r27.notifications.attempt'));
        $conflictedMerchant = clone $merchant;
        $conflictedMerchant->created_by_user_id = $chief->id;
        $this->denied(fn () => Authority::actorClaims($chief, $conflictedMerchant, 'r27.chief.reports.read'));
        $staff = User::factory()->create()->fresh();
        PlatformRoleAssignment::factory()->create(['user_id' => $staff->id, 'role' => 'admin']);
        $this->signIn($staff);
        $this->denied(fn () => Authority::actorClaims($staff, $merchant, 'r27.chief.reports.read'));
        $this->denied(fn () => Authority::actorClaims($staff, $merchant, 'r27.reports.read'));
        $owner->account_status = 'suspended';
        $owner->syncOriginalAttribute('account_status');
        $this->denied(fn () => Authority::actorClaims($owner, $merchant, 'r27.reports.read'));
        $this->assertFalse(Authority::allowsOperation('admin_read'));
        $this->assertFalse(Authority::allowsOperation('read'));
    }

    public function test_request_local_scope_restores_shared_non_shared_and_unbound_services_after_exceptions(): void
    {
        $scope = new \ReflectionMethod(StagingP10Services::class, 'scoped');
        $abstract = 'r27.test.scope';
        $original = new \stdClass;
        app()->instance($abstract, $original);
        foreach (['shared', 'non_shared', 'unresolved', 'unbound'] as $case) {
            if ($case === 'non_shared' || $case === 'unresolved') {
                app()->offsetUnset($abstract);
                app()->bind($abstract, fn (): \stdClass => new \stdClass);
                if ($case === 'non_shared') {
                    app($abstract);
                }
            } elseif ($case === 'unbound') {
                $abstract = \stdClass::class;
                app($abstract);
                $this->assertFalse(app()->bound($abstract));
            }
            $temporary = new \stdClass;
            try {
                $scope->invoke(null, [$abstract => $temporary], function () use ($abstract, $temporary): never {
                    $this->assertSame($temporary, app($abstract));
                    throw new \RuntimeException('Isolated scoped callback failure');
                });
                $this->fail('Scoped failure must propagate.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Isolated scoped callback failure', $error->getMessage());
            }
            if ($case === 'shared') {
                $this->assertSame($original, app($abstract));
            } elseif ($case === 'unbound') {
                $this->assertFalse(app()->bound($abstract));
            } else {
                $this->assertTrue(app()->bound($abstract));
                $this->assertFalse(app()->isShared($abstract));
                $this->assertNotSame(app($abstract), app($abstract));
            }
        }
        app()->offsetUnset('r27.test.scope');
        app()->offsetUnset(\stdClass::class);
    }

    public function test_services_admissions_transport_and_middleware_fail_closed_without_signed_runtime(): void
    {
        foreach ([new StagingP10PaymentAdmission, new StagingP10LedgerAdmission, new StagingP10FundsAdmission] as $admission) {
            foreach (['read', 'admin_read', 'post', 'reconcile', 'settle', 'withdraw', 'dispatch', 'event', 'create', 'query'] as $operation) {
                $this->assertFalse($admission->authorized(1, $this->merchant, $operation));
            }
        }
        $this->assertFalse((new StagingP10PaymentAdmission)->eventsAuthorized('fictional_mock'));
        $this->assertNull((new StagingP10FundsAdmission)->destination(1, $this->merchant, 'destination'));
        $this->denied(fn () => new StagingP10Services);
        $this->denied(fn () => app()->register(StagingP10ServiceProvider::class));
        $this->denied(fn () => (new StagingP10NotificationTransport)->send('sms', '+255700000001', 'subject', 'message', $this->source));
        $called = false;
        try {
            (new StagingP10Middleware)->handle(Request::create('/merchants/'.$this->merchant.'/reports'), function () use (&$called) {
                $called = true;

                return response('unexpected');
            });
            $this->fail('Middleware continued without independent authority.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertFalse($called);
    }
}
