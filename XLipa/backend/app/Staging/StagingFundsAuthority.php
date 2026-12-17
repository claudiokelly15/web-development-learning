<?php

namespace App\Staging;

use App\Models\Merchant;
use App\Models\PlatformRoleAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class StagingFundsAuthority
{
    public const VERSION = 'fictional-funds-r25-v1';

    public const OPERATIONS = ['r25.wallet.read' => 'read', 'r25.transactions.read' => 'read', 'r25.transaction.read' => 'read', 'r25.settlement.apply' => 'settle', 'r25.withdrawal.request' => 'withdraw', 'r25.withdrawal.dispatch' => 'dispatch', 'r25.payout.event' => 'event', 'r25.withdrawal.reconcile' => 'reconcile', 'r25.chief.read' => 'admin_read'];

    public const ACTIONS = ['r25.wallet.read', 'r25.transactions.read', 'r25.transaction.read', 'r25.settlement.apply', 'r25.withdrawal.request', 'r25.withdrawal.dispatch', 'r25.payout.event', 'r25.withdrawal.reconcile', 'r25.chief.read'];

    public static function runtime(): array
    {
        $context = app('staging.context');
        $verified = StagingIdentity::load($context['runtime']);
        StagingIdentity::check(($verified['funds_program'] ?? null) === self::VERSION);
        foreach (['runtime', 'root', 'store', 'release', 'generation'] as $key) {
            StagingIdentity::check($context[$key] === $verified[$key]);
        }
        StagingIdentity::check(DB::connection()->getDatabaseName() === $verified['root'].'/workflow.sqlite');

        return $verified;
    }

    public static function digest(array $input): string
    {
        unset($input['_token']);
        ksort($input);

        return hash('sha256', StagingIdentity::encode($input));
    }

    public static function role(User $user): array
    {
        return (array) DB::table('platform_role_assignments')->where('user_id', $user->id)->sole();
    }

    public static function current(): array
    {
        if (PHP_SAPI === 'cli' && class_exists(R27AcceptanceFixtures::class, false)
            && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(dirname(__DIR__, 3).'/scripts/r27-acceptance-fixtures.php')
            && is_file(dirname(__DIR__, 3).'/scripts/r27-acceptance-fixtures.php')) {
            return R27AcceptanceFixtures::current(['r25.settlement.apply', 'r25.withdrawal.request', 'r25.withdrawal.dispatch', 'r25.payout.event', 'r25.withdrawal.reconcile']);
        }
        StagingIdentity::check(PHP_SAPI === 'cli-server' && ! app()->runningInConsole() && ! app()->runningUnitTests() && request()->getSchemeAndHttpHost() === StagingIdentity::ORIGIN);
        $context = self::runtime();
        $envelope = request()->attributes->get('staging.funds.command');
        StagingIdentity::check(is_array($envelope));
        $c = StagingIdentity::verified($envelope, $context['public']);
        StagingIdentity::check(in_array($c['action'], self::ACTIONS, true) && auth()->id() === $c['actor']);
        StagingIdentity::check(request()->method() === $c['method'] && hash_equals($c['payload_hash'], self::digest(request()->isMethod('GET') ? request()->query() : request()->post())));
        $user = User::query()->findOrFail($c['actor']);
        StagingIdentity::check($user->getRawOriginal('account_status') === 'active' && $user->email_verified_at !== null && $user->auth_version === $c['version'] && session('auth_version') === $user->auth_version && $user->email_binding_version === $c['email_version']);
        $merchant = Merchant::query()->findOrFail($c['merchant']);
        StagingIdentity::check(! in_array($merchant->operational_status->value, ['suspended', 'closed'], true));
        if ($c['action'] === 'r25.chief.read') {
            Gate::forUser($user)->authorize('viewChiefWorkspace', PlatformRoleAssignment::class);
            StagingIdentity::check(hash_equals($c['role_hash'], self::digest(self::role($user))));
            StagingIdentity::check($merchant->created_by_user_id !== $user->id && ! DB::table('merchant_memberships')->where('merchant_id', $merchant->id)->where('user_id', $user->id)->exists() && ! DB::table('merchant_applications')->where('merchant_id', $merchant->id)->where('submitted_by_user_id', $user->id)->exists());
        } else {
            Gate::forUser($user)->authorize('manageVerification', $merchant);
            StagingIdentity::check(DB::table('merchant_memberships')->where('id', $c['membership'])->where('merchant_id', $merchant->id)->where('user_id', $user->id)->where('role', 'owner')->where('status', 'active')->whereNull('revoked_at')->where('authority_version', $c['authority_version'])->exists());
            StagingIdentity::check(DB::table('merchant_applications')->where('id', $c['application'])->where('merchant_id', $merchant->id)->where('current_slot', 1)->where('status', 'approved')->where('profile_version', $c['profile_version'])->exists() && $merchant->profile_version === $c['profile_version']);
        }
        (new StagingCapability($context))->authorize($envelope, $user->id, $merchant->id, $c['action'], request()->getPathInfo(), $user->auth_version, $c['command'], false);

        return $c;
    }

    public static function allowsOperation(string $operation): bool
    {
        try {
            return self::OPERATIONS[self::current()['action']] === $operation;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function merchantAllowed(): bool
    {
        try {
            return self::current()['action'] !== 'r25.chief.read';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function evidenceAllowed(): bool
    {
        try {
            if (PHP_SAPI === 'cli' && app()->bound('r25.custodian') && app('r25.custodian') === true) {
                self::runtime();

                return true;
            }
            self::current();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
