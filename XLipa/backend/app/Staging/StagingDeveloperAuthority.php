<?php

namespace App\Staging;

use App\Models\Merchant;
use App\Models\PlatformRoleAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Independent R2.6 admission. A bearer or approved merchant alone grants no staging execution. */
final class StagingDeveloperAuthority
{
    private static ?array $runtimeCache = null;

    public const VERSION = 'fictional-developers-r26-v1';

    public const ACTIONS = ['r26.products.read', 'r26.credentials.issue', 'r26.credentials.revoke', 'r26.webhooks.register', 'r26.webhooks.disable', 'r26.api.links.read', 'r26.api.links.create', 'r26.api.payments.read', 'r26.webhooks.sweep', 'r26.webhooks.attempt', 'r26.chief.read'];

    public static function enabled(array $context): bool
    {
        return isset($context['public']) && is_file($context['root'].'/developer-program.json');
    }

    public static function runtime(): array
    {
        $context = app('staging.context');
        if (self::$runtimeCache !== null && self::$runtimeCache['context'] === $context) {
            return self::$runtimeCache['verified'];
        }
        $verified = StagingIdentity::load($context['runtime']);
        StagingIdentity::check(self::enabled($verified) && ($verified['financial_program'] ?? null) === StagingFinancialAuthority::VERSION);
        $program = StagingIdentity::verified(StagingIdentity::read($verified['root'].'/developer-program.json'), $verified['public']);
        foreach (['namespace', 'issuer', 'runtime', 'release', 'generation', 'store', 'root', 'expires'] as $key) {
            StagingIdentity::check($context[$key] === $verified[$key] && $program[$key] === $verified[$key]);
        }
        StagingIdentity::check($program['program'] === self::VERSION && DB::connection()->getDatabaseName() === $verified['root'].'/workflow.sqlite');
        foreach (['r26-custody.json', 'r26-dns.json'] as $name) {
            StagingIdentity::check(hash_equals($program['files'][$name], hash_file('sha256', StagingIdentity::path($verified['root'].'/'.$name))));
        }
        StagingIdentity::check(hash_equals($program['view'], hash_file('sha256', dirname(__DIR__, 2).'/resources/views/merchants/staging-developers.blade.php')));
        self::$runtimeCache = ['context' => $context, 'verified' => $verified];

        return $verified;
    }

    public static function digest(Request $request): string
    {
        if (str_starts_with($request->path(), 'fictional-api/')) {
            return hash('sha256', $request->getContent());
        }
        $input = $request->isMethod('GET') ? $request->query() : $request->except('_token');
        ksort($input);

        return hash('sha256', StagingIdentity::encode($input));
    }

    public static function key(int $actor, string $action, string $merchant, string $resource): string
    {
        return $actor.'|'.$action.'|'.$merchant.'|'.hash('sha256', $resource);
    }

    public static function current(): array
    {
        $cli = PHP_SAPI === 'cli' && app()->bound('r26.custodian.command');
        StagingIdentity::check($cli || (PHP_SAPI === 'cli-server' && ! app()->runningInConsole() && ! app()->runningUnitTests() && request()->getSchemeAndHttpHost() === StagingIdentity::ORIGIN));
        $context = self::runtime();
        $envelope = $cli ? app('r26.custodian.command') : request()->attributes->get('staging.developer.command');
        StagingIdentity::check(is_array($envelope));
        $c = StagingIdentity::verified($envelope, $context['public']);
        StagingIdentity::check(in_array($c['action'], self::ACTIONS, true));
        $api = str_starts_with($c['action'], 'r26.api.');
        if ($cli) {
            StagingIdentity::check(in_array($c['action'], ['r26.webhooks.sweep', 'r26.webhooks.attempt'], true));
        } else {
            StagingIdentity::check(request()->method() === $c['method'] && hash_equals($c['payload_hash'], self::digest(request())));
            if ($api) {
                StagingIdentity::check(request()->query() === [] && request()->header('Origin') === null);
                $authorization = request()->header('Authorization', '');
                abort_unless(str_starts_with($authorization, 'Bearer ') && hash_equals($c['token_hash'], hash('sha256', substr($authorization, 7))), 401);
                StagingIdentity::check(hash_equals($c['idempotency'], request()->header('Idempotency-Key', '')));
            } else {
                StagingIdentity::check(auth()->id() === $c['actor'] && session('auth_version') === $c['version']);
            }
        }
        $user = User::query()->findOrFail($c['actor']);
        StagingIdentity::check($user->getRawOriginal('account_status') === 'active' && $user->email_verified_at !== null && $user->auth_version === $c['version'] && $user->email_binding_version === $c['email_version']);
        $merchant = Merchant::query()->findOrFail($c['merchant']);
        StagingIdentity::check(! in_array($merchant->operational_status->value, ['suspended', 'closed'], true));
        if ($c['action'] === 'r26.chief.read') {
            Gate::forUser($user)->authorize('viewChiefWorkspace', PlatformRoleAssignment::class);
            $role = (array) DB::table('platform_role_assignments')->where('user_id', $user->id)->sole();
            StagingIdentity::check(hash_equals($c['role_hash'], hash('sha256', StagingIdentity::encode($role))));
        } else {
            Gate::forUser($user)->authorize('manageVerification', $merchant);
            StagingIdentity::check(DB::table('merchant_memberships')->where('id', $c['membership'])->where('user_id', $user->id)->where('merchant_id', $merchant->id)->where('role', 'owner')->where('status', 'active')->whereNull('revoked_at')->where('authority_version', $c['authority_version'])->exists());
            StagingIdentity::check($merchant->profile_version === $c['profile_version'] && DB::table('merchant_applications')->where('id', $c['application'])->where('merchant_id', $merchant->id)->where('current_slot', 1)->where('status', 'approved')->where('profile_version', $c['profile_version'])->exists());
        }
        (new StagingCapability($context))->authorize($envelope, $user->id, $merchant->id, $c['action'], $cli ? $c['resource'] : request()->getPathInfo(), $user->auth_version, $c['command'], false);

        return $c;
    }

    public static function allows(array $actions): bool
    {
        try {
            return in_array(self::current()['action'], $actions, true);
        } catch (\Throwable) {
            return false;
        }
    }
}
