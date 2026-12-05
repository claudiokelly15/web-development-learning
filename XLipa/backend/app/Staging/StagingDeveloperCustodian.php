<?php

namespace App\Staging;

use App\Models\Merchant;
use App\Models\PlatformRoleAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PDO;

/** Called only by the approved OS custodian entrypoint. No secret-bearing API input files. */
final class StagingDeveloperCustodian
{
    private static function save(string $path, array $data): void
    {
        StagingIdentity::path(str_replace('\\', '/', dirname($path)));
        StagingIdentity::check(! file_exists($path.'.new') && ! is_link($path));
        if (file_exists($path)) {
            StagingIdentity::path($path);
        }
        $handle = fopen($path.'.new', 'x');
        StagingIdentity::check($handle !== false);
        try {
            $body = StagingIdentity::encode($data);
            StagingIdentity::check(fwrite($handle, $body) === strlen($body) && fflush($handle) && fsync($handle));
        } finally {
            fclose($handle);
        }
        StagingIdentity::check(rename($path.'.new', $path));
    }

    public static function handle(string $operation, array $context, array $arguments): array
    {
        StagingIdentity::check(PHP_SAPI === 'cli' && ($context['financial_program'] ?? null) === StagingFinancialAuthority::VERSION);
        $root = $context['root'];
        $secret = base64_decode(StagingIdentity::read(StagingIdentity::anchor().'/issuer-secret.json')['secret'], true);
        if ($operation === 'developer-enable') {
            StagingIdentity::check(! file_exists($root.'/developer-program.json'));
            self::save($root.'/r26-custody.json', ['key' => base64_encode(random_bytes(32))]);
            self::save($root.'/r26-dns.json', ['receiver.example.test' => ['93.184.216.34'], 'mixed.example.test' => ['93.184.216.34', '127.0.0.1'], 'private.example.test' => ['10.0.0.1'], 'cgnat.example.test' => ['100.100.0.1'], 'ipv6.example.test' => ['2606:4700:4700::1111']]);
            $program = array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store', 'root', 'expires']));
            $program['program'] = StagingDeveloperAuthority::VERSION;
            foreach (['r26-custody.json', 'r26-dns.json'] as $name) {
                $program['files'][$name] = hash_file('sha256', $root.'/'.$name);
            }
            $program['view'] = hash_file('sha256', dirname(__DIR__, 2).'/resources/views/merchants/staging-developers.blade.php');
            self::save($root.'/developer-program.json', StagingIdentity::signed($program, $secret));

            return ['program' => $program['program'], 'enabled' => true];
        }
        StagingRuntime::application($context);
        StagingDeveloperAuthority::runtime();
        $pdo = new PDO('sqlite:'.StagingIdentity::path($root.'/financial.sqlite'), null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        if ($operation === 'developer-status') {
            $counts = [];
            foreach (['api_credentials', 'api_rate_windows', 'payment_confirmations', 'merchant_webhook_events', 'merchant_webhook_deliveries', 'merchant_webhook_attempts', 'ledger_journals', 'funds_withdrawals'] as $table) {
                $counts[$table] = (int) $pdo->query('SELECT count(*) FROM '.$table)->fetchColumn();
            }

            $rows = [];
            $merchant = $arguments[0] ?? '';
            if (preg_match('/^[A-Za-z0-9]{26}$/D', $merchant)) {
                foreach (['credentials' => 'SELECT id,merchant_id,scopes,created_at,expires_at,last_four,rotated_from,revoked_at FROM api_credentials WHERE merchant_id=?', 'deliveries' => 'SELECT d.id,d.event_id,d.endpoint_id,d.status,d.attempts,d.next_at,d.http_status,c.payment_reference FROM merchant_webhook_deliveries d JOIN merchant_webhook_events v ON v.id=d.event_id JOIN payment_confirmations c ON c.id=v.confirmation_id WHERE d.merchant_id=?', 'quota' => 'SELECT r.credential_id,r.window,r.count FROM api_rate_windows r JOIN api_credentials c ON c.id=r.credential_id WHERE c.merchant_id=?'] as $name => $sql) {
                    $statement = $pdo->prepare($sql);
                    $statement->execute([$merchant]);
                    $rows[$name] = $statement->fetchAll();
                }
            }

            return ['fictional_only' => true, 'counts' => $counts, ...$rows];
        }
        StagingIdentity::check(in_array($operation, ['developer-grant', 'developer-execute'], true));
        $user = User::where('email', $arguments[0] ?? '')->firstOrFail();
        StagingIdentity::check(str_ends_with($user->email, '@example.test') && $user->getRawOriginal('account_status') === 'active' && $user->email_verified_at !== null);
        $spec = json_decode($arguments[1] ?? '', true, 32, JSON_THROW_ON_ERROR);
        StagingIdentity::check(is_array($spec) && array_diff(array_keys($spec), ['action', 'merchant', 'resource', 'method', 'input', 'raw', 'credential', 'idempotency', 'response', 'dns_case', 'interrupt', 'ttl', 'delivery']) === []);
        $action = $spec['action'] ?? '';
        StagingIdentity::check(in_array($action, StagingDeveloperAuthority::ACTIONS, true));
        $merchant = Merchant::query()->findOrFail($spec['merchant'] ?? '');
        $extra = ['email_version' => $user->email_binding_version];
        if ($action === 'r26.chief.read') {
            Gate::forUser($user)->authorize('viewChiefWorkspace', PlatformRoleAssignment::class);
            $role = (array) DB::table('platform_role_assignments')->where('user_id', $user->id)->sole();
            $extra['role_hash'] = hash('sha256', StagingIdentity::encode($role));
        } else {
            Gate::forUser($user)->authorize('manageVerification', $merchant);
            $member = DB::table('merchant_memberships')->where('user_id', $user->id)->where('merchant_id', $merchant->id)->where('role', 'owner')->where('status', 'active')->whereNull('revoked_at')->sole();
            $application = DB::table('merchant_applications')->where('merchant_id', $merchant->id)->where('current_slot', 1)->where('status', 'approved')->sole();
            $extra = [...$extra, 'membership' => $member->id, 'authority_version' => $member->authority_version, 'profile_version' => $merchant->profile_version, 'application' => $application->id];
        }
        $api = str_starts_with($action, 'r26.api.');
        $cli = in_array($action, ['r26.webhooks.sweep', 'r26.webhooks.attempt'], true);
        StagingIdentity::check(($operation === 'developer-execute') === $cli);
        $method = $cli ? 'CUSTODIAN' : ($spec['method'] ?? 'GET');
        $resource = $cli ? 'custodian:'.$action.':'.($spec['delivery'] ?? $merchant->id) : ($spec['resource'] ?? '');
        if (! $cli) {
            StagingIdentity::check(str_contains($resource, $merchant->id) && StagingDeveloperMiddleware::action(ltrim($resource, '/'), $method) === $action);
        }
        $input = $spec['input'] ?? [];
        StagingIdentity::check(is_array($input));
        unset($input['_token']);
        array_walk_recursive($input, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
        });
        ksort($input);
        $extra['payload_hash'] = hash('sha256', $api ? ($spec['raw'] ?? '') : StagingIdentity::encode($input));
        $extra['method'] = $method;
        if ($api) {
            $statement = $pdo->prepare('SELECT * FROM api_credentials WHERE id=? AND merchant_id=?');
            $statement->execute([$spec['credential'] ?? '', $merchant->id]);
            $credential = $statement->fetch();
            StagingIdentity::check($credential !== false && json_decode($credential['authority'], true, flags: JSON_THROW_ON_ERROR)['actor_id'] === $user->id);
            $extra['token_hash'] = $credential['token_hash'];
            $extra['idempotency'] = $spec['idempotency'] ?? '';
        }
        if ($cli) {
            $extra['response'] = $spec['response'] ?? 204;
            $extra['dns_case'] = $spec['dns_case'] ?? 'public';
            $extra['interrupt'] = $spec['interrupt'] ?? false;
            $extra['delivery'] = $spec['delivery'] ?? null;
            StagingIdentity::check(is_int($extra['response']) && $extra['response'] >= 100 && $extra['response'] <= 599 && in_array($extra['dns_case'], ['public', 'private'], true) && is_bool($extra['interrupt']));
            if ($action === 'r26.webhooks.attempt') {
                StagingIdentity::check(is_string($extra['delivery']) && preg_match('/^[a-f0-9-]{36}$/D', $extra['delivery']));
            }
        }
        $ttl = $spec['ttl'] ?? 600;
        StagingIdentity::check(is_int($ttl) && $ttl >= 0 && $ttl <= 600);
        $grant = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), ...$extra,
            'id' => bin2hex(random_bytes(16)), 'actor' => $user->id, 'merchant' => $merchant->id, 'action' => $action, 'resource' => $resource,
            'version' => $user->auth_version, 'command' => $method === 'GET' ? null : bin2hex(random_bytes(16)), 'issued' => time(), 'expires' => min(time() + $ttl, $context['expires'])];
        $key = StagingDeveloperAuthority::key($user->id, $action, $merchant->id, $resource);
        $grants = StagingIdentity::read($root.'/capabilities.json');
        if (isset($grants[$key]) && in_array($action, ['r26.credentials.issue', 'r26.webhooks.register'], true)) {
            StagingCommandState::assertNotUnresolved(StagingIdentity::verified($grants[$key], $context['public']));
        }
        $envelope = StagingIdentity::signed($grant, $secret);
        $grants[$key] = $envelope;
        self::save($root.'/capabilities.json', $grants);
        if (! $cli) {
            return ['action' => $action, 'command' => $grant['command'], 'admission' => base64_encode(StagingIdentity::encode($envelope))];
        }
        (new StagingCapability($context))->authorize($envelope, $user->id, $merchant->id, $action, $resource, $user->auth_version, $grant['command']);
        app()->instance('r26.custodian.command', $envelope);
        auth()->setUser($user);
        session(['auth_version' => $user->auth_version]);
        StagingDeveloperAuthority::current();
        StagingCommandState::begin($grant);
        try {
            $service = new StagingDeveloperServices;
            $result = $service->run(fn (StagingDeveloperServices $s): array => $action === 'r26.webhooks.sweep' ? $s->webhooks->enqueue($user, $merchant->id) : $s->webhooks->deliver($user, $merchant->id, $extra['delivery']));
            StagingCommandState::finish($grant, 'completed');

            return ['fictional_only' => true, 'data' => $result];
        } catch (\Throwable $error) {
            StagingCommandState::finish($grant, 'unresolved');
            throw $error;
        } finally {
            auth()->forgetUser();
            session()->flush();
            app()->forgetInstance('r26.custodian.command');
        }
    }
}
