<?php

namespace App\Staging;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Issuer-scoped ingress eligibility; never an actor or business capability. */
final class StagingIngressAuthority
{
    public const PURPOSE = 'fictional-r27-ingress-v1';

    public const SOURCES = ['scripts/r26-four-worker-proxy.cjs', 'scripts/Start-R27-Ingress.ps1', 'scripts/R26-Four-Worker.ps1', 'scripts/staging-control.php', 'scripts/r27-acceptance-fixtures.php', 'scripts/Test-R27-Acceptance.cjs'];

    public static function pins(): array
    {
        $pins = [];
        foreach (self::SOURCES as $file) {
            $pins[$file] = hash_file('sha256', dirname(__DIR__, 3).'/'.$file);
        }

        return $pins;
    }

    public static function validate(array $envelope, array $context, string $public, int $now): array
    {
        StagingIdentity::check(array_keys($envelope) === ['value', 'signature']);
        $v = StagingIdentity::verified($envelope, $public);
        StagingIdentity::check(array_keys($v) === ['namespace', 'purpose', 'issuer', 'runtime', 'generation', 'release', 'origin', 'store', 'headers', 'schemas', 'pins', 'id', 'actors', 'merchants', 'applications', 'phase', 'issued', 'expires']);
        foreach (['namespace', 'issuer', 'runtime', 'generation', 'release', 'origin', 'store', 'headers', 'schemas'] as $key) {
            StagingIdentity::check($v[$key] === $context[$key]);
        }
        StagingIdentity::check($v['purpose'] === self::PURPOSE && $v['pins'] === self::pins());
        StagingIdentity::check(is_string($v['id']) && preg_match('/^[a-f0-9]{32}$/D', $v['id']) === 1);
        StagingIdentity::check(in_array($v['phase'], ['bootstrap', 'onboarding', 'p10', 'quota'], true));
        StagingIdentity::check(is_int($v['issued']) && is_int($v['expires']) && $v['issued'] <= $now && $v['expires'] > $now && $v['expires'] <= $context['expires'] && $v['expires'] - $v['issued'] <= 28800);
        StagingIdentity::check(is_array($v['merchants']) && array_is_list($v['merchants']) && count($v['merchants']) >= 1 && count($v['merchants']) <= 2 && count(array_unique($v['merchants'])) === count($v['merchants']));
        foreach ([$v['merchants'], $v['applications']] as $ids) {
            StagingIdentity::check(is_array($ids) && array_is_list($ids) && count($ids) <= 4 && count(array_unique($ids)) === count($ids));
            foreach ($ids as $id) {
                StagingIdentity::check(is_string($id) && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/iD', $id) === 1);
            }
        }
        StagingIdentity::check(is_array($v['actors']) && array_is_list($v['actors']) && count($v['actors']) === 4);
        $actors = [];
        $roles = [];
        foreach ($v['actors'] as $actor) {
            StagingIdentity::check(is_array($actor) && array_keys($actor) === ['actor', 'role', 'merchant'] && is_int($actor['actor']) && $actor['actor'] > 0 && ! in_array($actor['actor'], $actors, true));
            StagingIdentity::check(in_array($actor['role'], ['merchant', 'chief_admin', 'admin'], true));
            StagingIdentity::check($actor['role'] === 'merchant' ? in_array($actor['merchant'], $v['merchants'], true) : $actor['merchant'] === null);
            $actors[] = $actor['actor'];
            $roles[] = $actor['role'];
        }
        sort($roles);
        StagingIdentity::check($roles === ['admin', 'chief_admin', 'merchant', 'merchant']);
        StagingIdentity::check(count(array_unique(array_column(array_filter($v['actors'], fn (array $a): bool => $a['role'] === 'merchant'), 'merchant'))) === 2);

        return $v;
    }

    public static function current(string $runtime): array
    {
        $context = StagingIdentity::load($runtime);
        $plan = self::validate(self::canonical($context['root'].'/r27-ingress.json'), $context, $context['public'], time());
        $pdo = new \PDO('sqlite:'.StagingIdentity::path($context['root'].'/admission.sqlite'));
        $query = $pdo->prepare('SELECT count(*) FROM revoked WHERE id=?');
        $query->execute([$plan['id']]);
        StagingIdentity::check((int) $query->fetchColumn() === 0);
        StagingIdentity::check(! file_exists($context['root'].'/r27-ingress.revoked'));

        return $plan;
    }

    public static function canonical(string $path): array
    {
        $value = StagingIdentity::read($path);
        StagingIdentity::check(file_get_contents($path) === StagingIdentity::encode($value));

        return $value;
    }

    public static function issue(array $context, array $actors, string $phase): array
    {
        StagingIdentity::check(PHP_SAPI === 'cli');
        $root = $context['root'];
        $previous = null;
        if (is_file($root.'/r27-ingress.json')) {
            $previous = self::current($context['runtime']);
        }
        self::transition($previous, $actors, $phase);
        $merchants = [];
        foreach ($actors as $a) {
            $user = User::query()->findOrFail($a['actor']);
            StagingIdentity::check(str_ends_with($user->email, '@example.test') && $user->getRawOriginal('account_status') === 'active');
            if ($a['role'] === 'merchant') {
                StagingIdentity::check(DB::table('merchant_memberships')->where('user_id', $user->id)->where('merchant_id', $a['merchant'])->where('role', 'owner')->where('status', 'active')->exists());
                $merchants[] = $a['merchant'];
            } else {
                StagingIdentity::check(DB::table('platform_role_assignments')->where('user_id', $user->id)->where('role', $a['role'])->exists());
            }
        }
        if ($phase === 'p10') {
            StagingP10Authority::runtime();
        }
        if ($phase === 'quota') {
            StagingIdentity::check(! StagingP10Authority::enabled($context));
            StagingDeveloperAuthority::runtime();
        }
        $applications = DB::table('merchant_applications')->whereIn('merchant_id', $merchants)->orderBy('id')->pluck('id')->all();
        $v = [...array_intersect_key($context, array_flip(['namespace'])), 'purpose' => self::PURPOSE];
        foreach (['issuer', 'runtime', 'generation', 'release', 'origin', 'store', 'headers', 'schemas'] as $key) {
            $v[$key] = $context[$key];
        }
        $v = [...$v, 'pins' => self::pins(), 'id' => bin2hex(random_bytes(16)), 'actors' => $actors, 'merchants' => $merchants, 'applications' => $applications, 'phase' => $phase, 'issued' => time(), 'expires' => $context['expires']];
        self::validate(StagingIdentity::signed($v, self::secret($context)), $context, $context['public'], time());
        if ($previous !== null) {
            $pdo = new \PDO('sqlite:'.StagingIdentity::path($root.'/admission.sqlite'));
            $pdo->prepare('INSERT INTO revoked(id) VALUES(?)')->execute([$previous['id']]);
        }

        return StagingIdentity::signed($v, self::secret($context));
    }

    public static function transition(?array $previous, array $actors, string $phase): void
    {
        StagingIdentity::check($previous === null ? $phase === 'bootstrap' : ($actors === $previous['actors'] && (($previous['phase'] === 'bootstrap' && $phase === 'onboarding') || ($previous['phase'] === 'onboarding' && in_array($phase, ['onboarding', 'p10', 'quota'], true)))));
    }

    public static function secret(array $context): string
    {
        StagingIdentity::check(PHP_SAPI === 'cli');
        $secret = base64_decode(StagingIdentity::read(StagingIdentity::anchor().'/issuer-secret.json')['secret'], true);
        StagingIdentity::check(is_string($secret) && strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES && hash_equals($context['public'], sodium_crypto_sign_publickey_from_secretkey($secret)));

        return $secret;
    }

    /** Exact signed checkpoint: denial after begin leaves durable unresolved state. */
    public static function checkpoint(array $context, array $command, bool $fire = true): void
    {
        $path = $context['root'].'/r27-interruption.json';
        if (! is_file($path)) {
            return;
        }
        $plan = self::current($context['runtime']);
        StagingIdentity::check($plan['phase'] === 'p10');
        $v = StagingIdentity::verified(self::canonical($path), $context['public']);
        StagingIdentity::check(array_keys($v) === ['purpose', 'runtime', 'generation', 'release', 'store', 'actor', 'merchant', 'action', 'resource', 'command', 'expires']);
        if ($v['command'] !== $command['command']) {
            return;
        }
        foreach (['runtime', 'generation', 'release', 'store', 'actor', 'merchant', 'action', 'resource', 'command'] as $key) {
            StagingIdentity::check($v[$key] === $command[$key]);
        }
        StagingIdentity::check($v['purpose'] === 'fictional-r27-after-begin' && is_int($v['expires']) && $v['expires'] > time() && $v['expires'] <= min($command['expires'], $plan['expires']));
        StagingIdentity::check(in_array($v['merchant'], $plan['merchants'], true) && in_array($v['actor'], array_column($plan['actors'], 'actor'), true));
        if ($fire) {
            throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(
                null, 'Authorized fictional checkpoint after durable begin.'
            );
        }
    }
}
