<?php

namespace App\Staging;

use App\Models\Merchant;
use App\Models\PlatformRoleAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Independent P10 authority. Sessions and service bindings never confer admission. */
final class StagingP10Authority
{
    public const VERSION = 'fictional-p10-r27-v1';

    public const ACTIONS = ['r27.reports.read', 'r27.reports.export', 'r27.notifications.read', 'r27.preferences.update', 'r27.documents.payment', 'r27.documents.settlement', 'r27.documents.notification', 'r27.chief.reports.read', 'r27.chief.reports.export', 'r27.notifications.sweep', 'r27.notifications.attempt'];

    public static function enabled(array $context): bool
    {
        return isset($context['root'], $context['public']) && is_file($context['root'].'/r27-program.json');
    }

    public static function chief(string $action): bool
    {
        return in_array($action, ['r27.chief.reports.read', 'r27.chief.reports.export'], true);
    }

    public static function mutating(string $action): bool
    {
        StagingIdentity::check(in_array($action, self::ACTIONS, true));

        return ! in_array($action, ['r27.reports.read', 'r27.notifications.read', 'r27.chief.reports.read', 'r27.chief.reports.export'], true);
    }

    public static function action(string $path, string $method, array $input = []): ?string
    {
        if ($method === 'GET' && $path === '/admin/reports') {
            return $input === [] ? 'r27.chief.reports.read' : 'r27.chief.reports.export';
        }
        if (! preg_match('~^/merchants/[A-Za-z0-9]{26}/(.*)$~D', $path, $match)) {
            return null;
        }
        $suffix = $match[1];
        $uuid = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';

        return match (true) {
            $method === 'GET' && $suffix === 'reports' => 'r27.reports.read',
            $method === 'GET' && (bool) preg_match('~^reports/export/(csv|pdf|xlsx)$~D', $suffix) => 'r27.reports.export',
            $method === 'GET' && $suffix === 'notifications' => 'r27.notifications.read',
            $method === 'POST' && $suffix === 'notifications/preferences' => 'r27.preferences.update',
            $method === 'GET' && (bool) preg_match('~^documents/payment/'.$uuid.'$~D', $suffix) => 'r27.documents.payment',
            $method === 'GET' && (bool) preg_match('~^documents/settlement/'.$uuid.'$~D', $suffix) => 'r27.documents.settlement',
            $method === 'GET' && (bool) preg_match('~^notifications/'.$uuid.'/document$~D', $suffix) => 'r27.documents.notification',
            default => null,
        };
    }

    /** Includes unsupported methods so HEAD cannot bypass an audited GET command. */
    public static function covers(string $path): bool
    {
        return $path === '/admin/reports' || (bool) preg_match('~^/merchants/[^/]+/(reports|notifications|documents)(/|$)~D', $path);
    }

    public static function input(string $action, array $input): array
    {
        StagingIdentity::check(in_array($action, self::ACTIONS, true));
        $allowed = match ($action) {
            'r27.reports.read', 'r27.reports.export' => ['range', 'from', 'to', 'status', 'method', 'source'],
            'r27.preferences.update' => ['mode'],
            'r27.chief.reports.export' => ['format'],
            'r27.notifications.attempt' => ['outcome'],
            default => [],
        };
        StagingIdentity::check(array_diff(array_keys($input), $allowed) === []);
        foreach ($input as $value) {
            StagingIdentity::check(is_string($value) && strlen($value) <= 100);
        }
        if ($action === 'r27.preferences.update') {
            StagingIdentity::check(isset($input['mode']) && in_array($input['mode'], ['individual', 'daily', 'weekly', 'off'], true));
        }
        if ($action === 'r27.chief.reports.export') {
            StagingIdentity::check(isset($input['format']) && in_array($input['format'], ['csv', 'pdf'], true));
        }
        if ($action === 'r27.notifications.attempt') {
            StagingIdentity::check(isset($input['outcome']) && in_array($input['outcome'], ['queued', 'accepted', 'delivered', 'failed'], true));
        }
        ksort($input);

        return $input;
    }

    public static function digest(string $action, array $input): string
    {
        return hash('sha256', StagingIdentity::encode(self::input($action, $input)));
    }

    /** Flat form/query grammar rejects duplicate and PHP-normalized aliases before hashing. */
    public static function requestInput(Request $request): array
    {
        StagingIdentity::check($request->isMethod('GET') || $request->isMethod('POST'));
        StagingIdentity::check($request->isMethod('GET') || ($request->query() === [] && $request->getContentTypeFormat() === 'form'));
        $raw = $request->isMethod('GET') ? $request->server('QUERY_STRING', '') : $request->getContent();
        $input = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $pair) {
            StagingIdentity::check(str_contains($pair, '='));
            [$name, $value] = explode('=', $pair, 2);
            $key = urldecode($name);
            StagingIdentity::check((bool) preg_match('/^[a-z_]+$/D', $key) && ! array_key_exists($key, $input));
            $input[$key] = urldecode($value);
        }
        $parsed = $request->isMethod('GET') ? $request->query() : $request->request->all();
        StagingIdentity::check(count($parsed) === count($input) && array_diff(array_keys($parsed), array_keys($input)) === []);
        foreach ($input as $key => $value) {
            StagingIdentity::check($parsed[$key] === $value || ($value === '' && $parsed[$key] === null));
        }
        if ($request->isMethod('POST')) {
            unset($input['_token']);
        }

        return $input;
    }

    public static function key(int $actor, string $merchant, string $action, string $resource): string
    {
        return $actor.'|'.$merchant.'|'.$action.'|'.hash('sha256', $resource);
    }

    public static function runtime(): array
    {
        $context = app('staging.context');
        $verified = StagingIdentity::load($context['runtime']);
        StagingIdentity::check(self::enabled($verified) && ($verified['financial_program'] ?? null) === StagingFinancialAuthority::VERSION && ($verified['funds_program'] ?? null) === StagingFundsAuthority::VERSION);
        $program = StagingIdentity::verified(StagingIdentity::read($verified['root'].'/r27-program.json'), $verified['public']);
        foreach (['namespace', 'issuer', 'runtime', 'generation', 'release', 'store', 'root', 'expires'] as $key) {
            StagingIdentity::check($context[$key] === $verified[$key] && $program[$key] === $verified[$key]);
        }
        StagingIdentity::check($program['program'] === self::VERSION && DB::connection()->getDatabaseName() === $verified['root'].'/workflow.sqlite');
        if (isset($program['method'])) {
            StagingIdentity::check(array_keys($program['method']) === ['key'] && hash_equals($program['method']['key'], hash_file('sha256', StagingIdentity::path($verified['root'].'/r27-method-key.json'))));
        }
        foreach (['r27-custody.json', 'r27-recipients.json', 'r25-keys.json'] as $file) {
            StagingIdentity::check(hash_equals($program['files'][$file], hash_file('sha256', StagingIdentity::path($verified['root'].'/'.$file))));
        }
        foreach (['merchants/p10', 'admin/p10'] as $view) {
            StagingIdentity::check(hash_equals($program['views'][$view], hash_file('sha256', dirname(__DIR__, 2).'/resources/views/'.$view.'.blade.php')));
        }
        StagingIdentity::check(hash_equals($program['control'], hash_file('sha256', dirname(__DIR__, 3).'/scripts/p10-control.php')));

        return $verified;
    }

    public static function actorClaims(User $user, Merchant $merchant, string $action): array
    {
        StagingIdentity::check($user->getRawOriginal('account_status') === 'active' && $user->email_verified_at !== null && ! in_array($merchant->operational_status->value, ['suspended', 'closed'], true));
        if (self::chief($action)) {
            Gate::forUser($user)->authorize('viewChiefWorkspace', PlatformRoleAssignment::class);
            StagingIdentity::check($merchant->created_by_user_id !== $user->id && ! DB::table('merchant_memberships')->where('merchant_id', $merchant->id)->where('user_id', $user->id)->exists() && ! DB::table('merchant_applications')->where('merchant_id', $merchant->id)->where('submitted_by_user_id', $user->id)->exists());

            return ['role_hash' => hash('sha256', StagingIdentity::encode((array) DB::table('platform_role_assignments')->where('user_id', $user->id)->sole()))];
        }
        Gate::forUser($user)->authorize('manageVerification', $merchant);
        $membership = DB::table('merchant_memberships')->where('merchant_id', $merchant->id)->where('user_id', $user->id)->where('role', 'owner')->where('status', 'active')->whereNull('revoked_at')->sole();
        $application = DB::table('merchant_applications')->where('merchant_id', $merchant->id)->where('current_slot', 1)->where('status', 'approved')->where('profile_version', $merchant->profile_version)->sole();

        return ['membership' => $membership->id, 'authority_version' => $membership->authority_version, 'application' => $application->id, 'profile_version' => $merchant->profile_version];
    }

    /** Signature/binding validation is separate from durable replay consumption and store admission. */
    public static function binding(array $envelope, array $context, int $actor, string $merchant, string $action, string $resource, string $method, array $input, int $version): array
    {
        $c = StagingIdentity::verified($envelope, $context['public']);
        $keys = ['id', 'namespace', 'issuer', 'runtime', 'release', 'generation', 'store', 'issued', 'expires', 'actor', 'merchant', 'action', 'resource', 'method', 'payload_hash', 'version', 'email_version', 'command', ...(self::chief($action) ? ['role_hash'] : ['membership', 'authority_version', 'application', 'profile_version'])];
        StagingIdentity::check(count($c) === count($keys) && array_diff(array_keys($c), $keys) === []);
        foreach (['namespace', 'issuer', 'runtime', 'release', 'generation', 'store'] as $key) {
            StagingIdentity::check($c[$key] === $context[$key]);
        }
        StagingIdentity::check(in_array($action, self::ACTIONS, true) && $c['actor'] === $actor && $c['merchant'] === $merchant && $c['action'] === $action && $c['resource'] === $resource && $c['method'] === $method && $c['version'] === $version);
        StagingIdentity::check(is_string($c['id']) && preg_match('/^[a-f0-9]{32}$/D', $c['id']) === 1 && preg_match('/^[A-Za-z0-9]{26}$/D', $merchant) === 1);
        StagingIdentity::check(is_int($c['issued']) && is_int($c['expires']) && $c['issued'] <= time() && $c['expires'] > time() && $c['expires'] <= $context['expires'] && $c['expires'] - $c['issued'] <= 300);
        StagingIdentity::check(hash_equals($c['payload_hash'], self::digest($action, $input)));
        StagingIdentity::check(self::mutating($action) ? is_string($c['command']) && preg_match('/^[a-f0-9]{32}$/D', $c['command']) === 1 : $c['command'] === null);
        if (in_array($action, ['r27.notifications.sweep', 'r27.notifications.attempt'], true)) {
            $suffix = $action === 'r27.notifications.sweep' ? 'sweep' : 'deliveries/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/attempt';
            StagingIdentity::check($method === 'CLI' && preg_match('~^/r27/merchants/'.$merchant.'/notifications/'.$suffix.'$~D', $resource) === 1);
        } else {
            StagingIdentity::check(self::action($resource, $method, $input) === $action && (self::chief($action) || str_starts_with($resource, '/merchants/'.$merchant.'/')));
        }

        return $c;
    }

    public static function current(): array
    {
        return self::currentWithContext()[0];
    }

    /** Return the exact runtime verified for this admission. Never cache across checks.
     * @return array{0: array, 1: array}
     */
    public static function currentWithContext(): array
    {
        $cli = PHP_SAPI === 'cli' && app()->bound('r27.custodian.command');
        StagingIdentity::check($cli || (PHP_SAPI === 'cli-server' && ! app()->runningInConsole() && ! app()->runningUnitTests() && request()->getSchemeAndHttpHost() === StagingIdentity::ORIGIN));
        $context = self::runtime();
        $envelope = $cli ? app('r27.custodian.command') : request()->attributes->get('staging.p10.command');
        StagingIdentity::check(is_array($envelope));
        $signed = StagingIdentity::verified($envelope, $context['public']);
        $input = $cli ? app('r27.custodian.input') : self::requestInput(request());
        StagingIdentity::check($cli || ! request()->isMethod('GET') || $input === request()->query());
        $c = self::binding($envelope, $context, (int) auth()->id(), $signed['merchant'], $signed['action'], $cli ? $signed['resource'] : request()->getPathInfo(), $cli ? 'CLI' : request()->method(), $input, (int) session('auth_version'));
        StagingIdentity::check($cli === in_array($c['action'], ['r27.notifications.sweep', 'r27.notifications.attempt'], true));
        $user = User::query()->findOrFail($c['actor']);
        StagingIdentity::check(auth()->id() === $user->id && session('auth_version') === $user->auth_version && $user->auth_version === $c['version'] && $user->email_binding_version === $c['email_version']);
        foreach (self::actorClaims($user, Merchant::query()->findOrFail($c['merchant']), $c['action']) as $key => $value) {
            StagingIdentity::check($c[$key] === $value);
        }
        (new StagingCapability($context))->authorize($envelope, $user->id, $c['merchant'], $c['action'], $c['resource'], $c['version'], $c['command'], false);

        return [$c, $context];
    }

    public static function allowsOperation(string $operation): bool
    {
        try {
            $c = self::current();

            return $operation === (self::chief($c['action']) ? 'admin_read' : 'read');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function evidenceAllowed(): bool
    {
        return self::allowsOperation('read') || self::allowsOperation('admin_read');
    }
}
