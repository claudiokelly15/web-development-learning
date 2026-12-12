<?php

namespace App\Staging;

use App\Models\Merchant;
use App\Models\User;

/** OS custodian only. No automatic provisioning or command replay on process start. */
final class StagingP10Custodian
{
    private static function save(string $path, array $data): void
    {
        StagingIdentity::path(str_replace('\\', '/', dirname($path)));
        StagingIdentity::check(! is_link($path) && ! file_exists($path.'.new'));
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

    public static function handle(array $context, string $operation, array $arguments): array
    {
        StagingIdentity::check(PHP_SAPI === 'cli' && in_array($operation, ['enable', 'grant', 'execute'], true));
        StagingIdentity::check(($context['financial_program'] ?? null) === StagingFinancialAuthority::VERSION && ($context['funds_program'] ?? null) === StagingFundsAuthority::VERSION);
        $secret = base64_decode(StagingIdentity::read(StagingIdentity::anchor().'/issuer-secret.json')['secret'], true);
        StagingIdentity::check(is_string($secret) && hash_equals($context['public'], sodium_crypto_sign_publickey_from_secretkey($secret)));
        StagingRuntime::application($context);
        $root = $context['root'];
        if ($operation === 'enable') {
            StagingIdentity::check(count($arguments) === 1 && ! file_exists($root.'/r27-program.json') && ! file_exists($root.'/r27-custody.json') && ! file_exists($root.'/r27-recipients.json') && ! file_exists($root.'/r27-capabilities.json'));
            $merchants = json_decode($arguments[0], true, 8, JSON_THROW_ON_ERROR);
            StagingIdentity::check(is_array($merchants) && array_is_list($merchants) && count($merchants) > 0 && count($merchants) <= 20 && count(array_unique($merchants)) === count($merchants));
            $registry = [];
            foreach ($merchants as $id) {
                StagingIdentity::check(is_string($id) && preg_match('/^[A-Za-z0-9]{26}$/D', $id) === 1);
                $merchant = Merchant::query()->findOrFail($id);
                $owner = User::query()->findOrFail($merchant->created_by_user_id);
                StagingIdentity::check(str_ends_with($owner->email, '@example.test'));
                StagingP10Authority::actorClaims($owner, $merchant, 'r27.notifications.read');
                $registry[$id] = ['fictional' => true, 'owner' => $owner->id, 'email' => $owner->email, 'sms' => '+255000000001'];
            }
            $key = random_bytes(32);
            $appKey = StagingIdentity::read($root.'/app-key.json')['key'];
            StagingIdentity::check(is_string($appKey) && str_starts_with($appKey, 'base64:'));
            $otherKeys = [base64_decode(substr($appKey, 7), true), $secret, substr($secret, 0, 32), $context['public']];
            foreach (['r24-keys.json', 'r25-keys.json', 'r26-custody.json'] as $file) {
                if (is_file($root.'/'.$file)) {
                    foreach (StagingIdentity::read($root.'/'.$file) as $encoded) {
                        if (is_string($encoded)) {
                            $otherKeys[] = base64_decode($encoded, true);
                        }
                    }
                }
            }
            foreach ($otherKeys as $other) {
                StagingIdentity::check(! is_string($other) || ! hash_equals($key, $other));
            }
            self::save($root.'/r27-custody.json', ['key' => base64_encode($key)]);
            self::save($root.'/r27-recipients.json', $registry);
            self::save($root.'/r27-capabilities.json', ['chief-scopes' => [], 'grants' => []]);
            $program = array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'generation', 'release', 'store', 'root', 'expires']));
            $program['program'] = StagingP10Authority::VERSION;
            if (is_file($root.'/r27-ingress.json')) {
                $plan = StagingIngressAuthority::current($context['runtime']);
                StagingIdentity::check($plan['phase'] === 'onboarding' && array_diff($merchants, $plan['merchants']) === []);
                $methodKey = random_bytes(32);
                foreach ([...$otherKeys, $key, str_repeat('A', 32)] as $other) {
                    StagingIdentity::check(! is_string($other) || ! hash_equals($methodKey, $other));
                }
                $keyId = bin2hex(random_bytes(16));
                self::save($root.'/r27-method-key.json', ['key_id' => $keyId, 'key' => base64_encode($methodKey)]);
                $metadata = ['purpose' => 'fictional-r27-method-v1'];
                foreach (['runtime', 'generation', 'release', 'store'] as $field) {
                    $metadata[$field] = $context[$field];
                }
                $metadata = [...$metadata, 'key_id' => $keyId, 'key_hash' => hash('sha256', $methodKey), 'merchants' => $merchants, 'rows' => [], 'issued' => time(), 'expires' => $context['expires']];
                self::save($root.'/r27-method.json', StagingIdentity::signed($metadata, $secret));
                $program['method'] = ['key' => hash_file('sha256', $root.'/r27-method-key.json')];
            }
            foreach (['r27-custody.json', 'r27-recipients.json', 'r25-keys.json'] as $file) {
                $program['files'][$file] = hash_file('sha256', StagingIdentity::path($root.'/'.$file));
            }
            foreach (['merchants/p10', 'admin/p10'] as $view) {
                $program['views'][$view] = hash_file('sha256', dirname(__DIR__, 2).'/resources/views/'.$view.'.blade.php');
            }
            $program['control'] = hash_file('sha256', dirname(__DIR__, 3).'/scripts/p10-control.php');
            self::save($root.'/r27-program.json', StagingIdentity::signed($program, $secret));

            return ['program' => StagingP10Authority::VERSION, 'fictional_only' => true];
        }
        StagingP10Authority::runtime();
        StagingIdentity::check(count($arguments) === 2);
        $actor = User::query()->where('email', $arguments[0])->firstOrFail();
        StagingIdentity::check(str_ends_with($actor->email, '@example.test'));
        $spec = json_decode($arguments[1], true, 16, JSON_THROW_ON_ERROR);
        StagingIdentity::check(is_array($spec) && StagingIdentity::encode($spec) === $arguments[1]);
        if ($operation === 'execute') {
            StagingIdentity::check(array_keys($spec) === ['id']);
            $grants = StagingIdentity::read($root.'/r27-capabilities.json');
            $matches = array_values(array_filter($grants['grants'], fn (array $e): bool => ($e['value']['id'] ?? null) === $spec['id']));
            StagingIdentity::check(count($matches) === 1);

            return self::execute($matches[0], $actor, $context);
        }
        StagingIdentity::check(array_diff(array_keys($spec), ['merchant', 'action', 'resource', 'method', 'input', 'ttl']) === []);
        $action = $spec['action'] ?? '';
        StagingIdentity::check(in_array($action, StagingP10Authority::ACTIONS, true));
        $merchant = Merchant::query()->findOrFail($spec['merchant'] ?? '');
        $claims = StagingP10Authority::actorClaims($actor, $merchant, $action);
        $ttl = $spec['ttl'] ?? 120;
        StagingIdentity::check(is_int($ttl) && $ttl > 0 && $ttl <= 300 && is_string($spec['resource'] ?? null) && is_string($spec['method'] ?? null));
        $input = StagingP10Authority::input($action, $spec['input'] ?? []);
        $c = [...array_intersect_key($context, array_flip(['namespace', 'issuer', 'runtime', 'generation', 'release', 'store'])),
            'id' => bin2hex(random_bytes(16)), 'issued' => time(), 'expires' => min(time() + $ttl, $context['expires']), 'actor' => $actor->id, 'merchant' => $merchant->id, 'action' => $action,
            'resource' => $spec['resource'], 'method' => $spec['method'], 'payload_hash' => StagingP10Authority::digest($action, $input), 'version' => $actor->auth_version, 'email_version' => $actor->email_binding_version,
            'command' => StagingP10Authority::mutating($action) ? bin2hex(random_bytes(16)) : null, ...$claims];
        $envelope = StagingIdentity::signed($c, $secret);
        StagingP10Authority::binding($envelope, $context, $actor->id, $merchant->id, $action, $spec['resource'], $spec['method'], $input, $actor->auth_version);
        $lockPath = $root.'/r27-capabilities.lock';
        StagingIdentity::check(! is_link($lockPath));
        if (file_exists($lockPath)) {
            StagingIdentity::path($lockPath);
        }
        $lock = fopen($lockPath, 'c');
        StagingIdentity::check($lock !== false);
        try {
            StagingIdentity::check(flock($lock, LOCK_EX));
            $grants = StagingIdentity::read($root.'/r27-capabilities.json');
            $key = StagingP10Authority::key($actor->id, $merchant->id, $action, $c['resource']);
            if (isset($grants['grants'][$key]) && ($grants['grants'][$key]['value']['command'] ?? null) !== null) {
                StagingCommandState::assertNotUnresolved($grants['grants'][$key]['value']);
            }
            $grants['grants'][$key] = $envelope;
            if (StagingP10Authority::chief($action)) {
                $grants['chief-scopes'][(string) $actor->id] = $merchant->id;
            }
            self::save($root.'/r27-capabilities.json', $grants);
            if ($c['method'] === 'CLI') {
                self::save($root.'/r27-input-'.$c['id'].'.json', $input);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return ['id' => $c['id'], 'command' => $c['command'], 'action' => $action, 'resource' => $c['resource'], 'fictional_only' => true];
    }

    private static function execute(array $envelope, User $actor, array $context): array
    {
        $c = StagingIdentity::verified($envelope, $context['public']);
        StagingIdentity::check(in_array($c['action'], ['r27.notifications.sweep', 'r27.notifications.attempt'], true));
        $input = StagingIdentity::read($context['root'].'/r27-input-'.$c['id'].'.json');
        StagingP10Authority::binding($envelope, $context, $actor->id, $c['merchant'], $c['action'], $c['resource'], 'CLI', $input, $actor->auth_version);
        $previousUser = auth()->user();
        $previousSession = session()->all();
        $begun = false;
        try {
            auth()->setUser($actor);
            session()->flush();
            session()->replace(['auth_version' => $actor->auth_version]);
            app()->instance('r27.custodian.command', $envelope);
            app()->instance('r27.custodian.input', $input);
            (new StagingCapability($context))->authorize($envelope, $actor->id, $c['merchant'], $c['action'], $c['resource'], $c['version'], $c['command']);
            StagingP10Authority::current();
            StagingCommandState::begin($c);
            $begun = true;
            $services = new StagingP10Services;
            $result = $services->run(fn (): array => $c['action'] === 'r27.notifications.sweep'
                ? $services->notifications->sweep($actor, $c['merchant'])
                : $services->notifications->deliver($actor, $c['merchant'], explode('/', $c['resource'])[6]));
            StagingCommandState::finish($c, 'completed');
            $begun = false;

            return ['fictional_only' => true, 'action' => $c['action'], 'events' => count($result['events']), 'deliveries' => count($result['deliveries'])];
        } finally {
            app()->offsetUnset('r27.custodian.command');
            app()->offsetUnset('r27.custodian.input');
            session()->flush();
            session()->replace($previousSession);
            $previousUser === null ? auth()->forgetUser() : auth()->setUser($previousUser);
            if ($begun) {
                StagingCommandState::finish($c, 'unresolved');
            }
        }
    }
}
