<?php

/** Local fictional custodian. Never loaded by the HTTP router. */
require __DIR__.'/../backend/vendor/autoload.php';

use App\Actions\Payments\PaymentStore;
use App\Models\User;
use App\Staging\StagingFundsAuthority as Authority;
use App\Staging\StagingFundsServices;
use App\Staging\StagingIdentity as Identity;
use App\Staging\StagingRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

function saveFundsJson(string $path, array $data): void
{
    Identity::check(! file_exists($path.'.new'));
    if (file_exists($path)) {
        Identity::path($path);
    }
    $handle = fopen($path.'.new', 'x');
    Identity::check($handle !== false);
    try {
        $body = Identity::encode($data);
        Identity::check(fwrite($handle, $body) === strlen($body) && fflush($handle) && fsync($handle));
    } finally {
        fclose($handle);
    }
    Identity::check(rename($path.'.new', $path));
}

try {
    Identity::check(PHP_SAPI === 'cli');
    $context = Identity::load($argv[1] ?? '');
    Identity::check(($context['funds_program'] ?? null) === Authority::VERSION);
    StagingRuntime::application($context);
    Authority::runtime();
    app()->instance('r25.custodian', true);
    $root = $context['root'];
    $operation = $argv[2] ?? '';
    $user = User::where('email', $argv[3] ?? '')->firstOrFail();
    Identity::check(str_ends_with($user->email, '@example.test') && $user->getRawOriginal('account_status') === 'active' && $user->email_verified_at !== null);
    $secret = base64_decode(Identity::read(Identity::anchor().'/issuer-secret.json')['secret'], true);
    $pdo = new PDO('sqlite:'.Identity::path($root.'/financial.sqlite'), null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $store = new PaymentStore($pdo);
    if ($operation === 'chief') {
        $merchant = $argv[4] ?? '';
        Identity::check((bool) preg_match('/^[A-Za-z0-9]{26}$/D', $merchant));
        Gate::forUser($user)->authorize('viewChiefWorkspace', \App\Models\PlatformRoleAssignment::class);
        Identity::check(DB::table('merchants')->where('id', $merchant)->where('created_by_user_id', '!=', $user->id)->exists()
            && ! DB::table('merchant_memberships')->where('merchant_id', $merchant)->where('user_id', $user->id)->exists()
            && ! DB::table('merchant_applications')->where('merchant_id', $merchant)->where('submitted_by_user_id', $user->id)->exists());
        $extra = ['role_hash' => Authority::digest(Authority::role($user))];
        $action = 'r25.chief.read';
        $resource = '/admin/finances/'.$merchant;
        $input = [];
    } else {
        $member = DB::table('merchant_memberships')->where('user_id', $user->id)->where('role', 'owner')->where('status', 'active')->whereNull('revoked_at')->sole();
        $merchant = $member->merchant_id;
        $application = DB::table('merchant_applications')->where('merchant_id', $merchant)->where('current_slot', 1)->where('status', 'approved')->sole();
        $extra = ['membership' => $member->id, 'authority_version' => $member->authority_version, 'application' => $application->id, 'profile_version' => $application->profile_version];
        $base = '/merchants/'.$merchant.'/finances';
        $reference = $argv[5] ?? '';
        $input = isset($argv[6]) ? json_decode($argv[6], true, 16, JSON_THROW_ON_ERROR) : [];
        Identity::check(is_array($input));
        if ($operation === 'destination') {
            Identity::check((bool) preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $argv[4] ?? ''));
            $destinations = Identity::read($root.'/funds-destinations.json');
            $key = $merchant.'|'.$argv[4];
            Identity::check(! isset($destinations[$key]));
            $destinations[$key] = Identity::signed([...array_intersect_key($context, array_flip(['runtime', 'generation', 'store', 'release'])), 'purpose' => 'r25.destination', 'actor' => $user->id, 'merchant' => $merchant, 'reference' => $argv[4], 'mask' => 'Fictional destination **** 0042', 'issued' => time(), 'expires' => $context['expires']], $secret);
            saveFundsJson($root.'/funds-destinations.json', $destinations);
            echo Identity::encode(['status' => 'fictional_destination_authorized']).PHP_EOL;
            exit;
        }
        $action = $argv[4] ?? '';
        Identity::check(in_array($action, Authority::ACTIONS, true) && $action !== 'r25.chief.read');
        $resource = match ($action) {
            'r25.wallet.read' => $base.'/wallet',
            'r25.transactions.read' => $base.'/transactions',
            'r25.transaction.read' => $base.'/transactions/'.$reference,
            'r25.settlement.apply' => $base.'/settlements',
            'r25.withdrawal.request' => $base.'/withdrawals',
            'r25.withdrawal.dispatch' => $base.'/withdrawals/'.$reference.'/dispatch',
            'r25.payout.event' => $base.'/withdrawals/'.$reference.'/event',
            'r25.withdrawal.reconcile' => $base.'/withdrawals/'.$reference.'/reconcile',
        };
        Identity::check(\App\Staging\StagingFundsMiddleware::action(ltrim($resource, '/'), str_ends_with($action, '.read') ? 'GET' : 'POST') === $action);
    }
    $method = str_ends_with($action, '.read') ? 'GET' : 'POST';
    $command = $method === 'POST' ? bin2hex(random_bytes(16)) : null;
    if ($action === 'r25.settlement.apply') {
        $source = $store->rows('SELECT j.* FROM ledger_journals j JOIN ledger_seals s ON s.journal_id=j.id WHERE j.merchant_id=? AND j.id=?', [$merchant, $reference])[0] ?? null;
        Identity::check($source !== null);
        $facts = ['event_id' => (string) Str::uuid(), 'merchant_id' => $merchant, 'payment_reference' => $source['payment_reference'], 'confirmation_id' => $source['confirmation_id'], 'amount_tzs' => $source['amount_tzs'], 'currency' => 'TZS', 'provider_transaction' => 'fictional_settlement_'.$source['id'], 'occurred_at' => (int) floor(microtime(true) * 1000)];
        $evidence = StagingFundsServices::evidence();
        $body = $evidence->body($facts);
        saveFundsJson($root.'/funds-proof-'.$command.'.json', ['body' => $body, 'signature' => $evidence->signature('settlement', $body)]);
        $extra['evidence_hash'] = hash('sha256', $body);
    }
    if (in_array($action, ['r25.payout.event', 'r25.withdrawal.reconcile'], true)) {
        $accepted = Identity::read($root.'/funds-provider/'.$reference.'.accepted.json');
        $row = $accepted['withdrawal'];
        Identity::check($accepted['runtime'] === $context['runtime'] && $row['merchant_id'] === $merchant);
        $status = $argv[7] ?? 'unresolved';
        Identity::check(in_array($status, ['pending', 'confirmed', 'failed', 'unresolved'], true));
        $evidence = StagingFundsServices::evidence();
        $body = $evidence->body(['event_id' => ($action === 'r25.withdrawal.reconcile' ? 'query_' : 'event_').Str::uuid(), 'merchant_id' => $merchant, 'withdrawal_reference' => $reference, 'destination_reference' => $row['destination_reference'], 'amount_tzs' => $row['amount_tzs'], 'currency' => 'TZS', 'provider_transaction' => 'fictional_'.$reference, 'status' => $status, 'occurred_at' => (int) floor(microtime(true) * 1000)]);
        $proof = ['body' => $body, 'signature' => $evidence->signature('payout', $body)];
        if ($action === 'r25.payout.event') {
            saveFundsJson($root.'/funds-proof-'.$command.'.json', $proof);
            $extra['evidence_hash'] = hash('sha256', $body);
        } else {
            $query = [...array_intersect_key($context, array_flip(['runtime', 'generation', 'store', 'release'])), 'purpose' => 'r25.independent-query', 'issued' => time(), 'expires' => min(time() + 240, $context['expires']), ...$proof];
            saveFundsJson($root.'/funds-provider/'.$reference.'.query.json', Identity::signed($query, $secret));
        }
    }
    $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'])), 'id' => bin2hex(random_bytes(16)), 'actor' => $user->id, 'merchant' => $merchant, 'action' => $action, 'resource' => $resource, 'version' => $user->auth_version, 'email_version' => $user->email_binding_version, 'command' => $command, 'issued' => time(), 'expires' => min(time() + 240, $context['expires']), 'method' => $method, 'payload_hash' => Authority::digest($input), ...$extra];
    $grants = Identity::read($root.'/capabilities.json');
    $grants[$user->id.'|'.$action.'|'.$merchant] = Identity::signed($c, $secret);
    saveFundsJson($root.'/capabilities.json', $grants);
    echo Identity::encode(['status' => 'independently_admitted_fictional_action', 'action' => $action, 'resource' => $resource, 'command' => $command]).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Fictional funds custodian denied the operation.\n");
    exit(1);
}
