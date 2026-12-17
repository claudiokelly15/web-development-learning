<?php

namespace App\Staging;

use App\Actions\Payments\LedgerAdmission;
use App\Actions\Payments\MerchantAnalytics;
use App\Actions\Payments\MethodAttestationProtocol;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\PaymentStore;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Str;

require_once __DIR__.'/../backend/vendor/autoload.php';

/** Pinned fictional chain. Only the custodian entrypoint may claim steps. */
final class R27AcceptanceFixtures
{
    public static function validate(array $manifest, array $plan): array
    {
        StagingIdentity::check(array_keys($manifest) === ['actor', 'merchant', 'payments', 'settlements', 'withdrawals', 'notifications', 'expected']);
        StagingIdentity::check(is_int($manifest['actor']) && in_array($manifest['actor'], array_column($plan['actors'], 'actor'), true) && in_array($manifest['merchant'], $plan['merchants'], true));
        $owners = array_filter($plan['actors'], fn (array $a): bool => $a['actor'] === $manifest['actor'] && $a['role'] === 'merchant' && $a['merchant'] === $manifest['merchant']);
        StagingIdentity::check(count($owners) === 1);
        foreach (['payments', 'settlements', 'withdrawals', 'notifications'] as $kind) {
            StagingIdentity::check(is_array($manifest[$kind]) && array_is_list($manifest[$kind]) && count($manifest[$kind]) >= 1 && count($manifest[$kind]) <= 8);
        }
        $ids = [];
        $uuid = function (mixed $value) use (&$ids): void {
            StagingIdentity::check(is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value) === 1 && ! in_array($value, $ids, true));
            $ids[] = $value;
        };
        $amount = fn (mixed $v): bool => is_int($v) && $v > 0 && $v <= 1000000;
        foreach ($manifest['payments'] as $p) {
            StagingIdentity::check(array_keys($p) === ['reference', 'confirmation', 'amount_tzs', 'method'] && $amount($p['amount_tzs']) && in_array($p['method'], ['synthetic_mpesa', 'synthetic_mixx', 'synthetic_airtel', 'synthetic_halo', 'synthetic_bank', 'synthetic_other'], true));
            $uuid($p['reference']);
            $uuid($p['confirmation']);
        }
        foreach ($manifest['settlements'] as $s) {
            StagingIdentity::check(array_keys($s) === ['source', 'amount_tzs'] && $amount($s['amount_tzs']));
            $uuid($s['source']);
        }
        foreach ($manifest['withdrawals'] as $w) {
            StagingIdentity::check(array_keys($w) === ['reference', 'amount_tzs', 'destination', 'advice_event', 'payout_event', 'payout_evidence', 'reconciled'] && $amount($w['amount_tzs']) && $w['reconciled'] === true && $w['destination'] === 'fictional-destination-0042');
            foreach (['reference', 'advice_event', 'payout_event', 'payout_evidence'] as $key) {
                $uuid($w[$key]);
            }
        }
        $channels = [];
        foreach ($manifest['notifications'] as $n) {
            StagingIdentity::check(array_keys($n) === ['kind', 'channel', 'recipient', 'delivery', 'outcome'] && in_array($n['kind'], ['payment', 'withdrawal'], true) && in_array($n['channel'], $n['kind'] === 'payment' ? ['email'] : ['email', 'sms'], true) && in_array($n['outcome'], ['accepted', 'delivered', 'failed', 'unknown'], true));
            StagingIdentity::check($n['channel'] === 'sms' ? $n['recipient'] === '+255000000001' : preg_match('/^[a-z0-9-]+@example\.test$/D', $n['recipient']) === 1);
            $uuid($n['delivery']);
            $channels[] = $n['kind'].':'.$n['channel'];
        }
        foreach (['payment:email', 'withdrawal:email', 'withdrawal:sms'] as $category) {
            StagingIdentity::check(in_array($category, $channels, true));
        }
        $expected = $manifest['expected'];
        StagingIdentity::check(array_keys($expected) === ['confirmed_tzs', 'settled_tzs', 'payout_tzs']);
        foreach (['payments' => 'confirmed_tzs', 'settlements' => 'settled_tzs', 'withdrawals' => 'payout_tzs'] as $rows => $key) {
            StagingIdentity::check(is_int($expected[$key]) && $expected[$key] === array_sum(array_column($manifest[$rows], 'amount_tzs')));
        }
        StagingIdentity::check($expected['confirmed_tzs'] >= $expected['settled_tzs'] && $expected['settled_tzs'] >= $expected['payout_tzs']);

        return $manifest;
    }

    public static function custody(array $envelope, array $context, array $plan): array
    {
        $v = StagingIdentity::verified($envelope, $context['public']);
        StagingIdentity::check(array_keys($v) === ['purpose', 'runtime', 'generation', 'release', 'store', 'plan', 'issued', 'expires', 'manifest']);
        foreach (['runtime', 'generation', 'release', 'store'] as $key) {
            StagingIdentity::check($v[$key] === $context[$key]);
        }
        StagingIdentity::check($v['purpose'] === 'fictional-r27-fixtures-v1' && $v['plan'] === $plan['id'] && $plan['phase'] === 'p10' && is_int($v['issued']) && is_int($v['expires']) && $v['issued'] <= time() && $v['expires'] > time() && $v['expires'] <= $plan['expires']);

        return self::validate($v['manifest'], $plan);
    }

    private const ACTIONS = ['r24.payment.create', 'r24.mock.event', 'r24.ledger.post', 'r24.ledger.post', 'r25.settlement.apply', 'r25.withdrawal.request', 'r25.withdrawal.dispatch', 'r25.payout.event', 'r25.withdrawal.reconcile'];

    private const DESTINATION = 'fictional-destination-0042';

    private static ?array $active = null;

    private static function digest(array $data): string
    {
        return hash('sha256', StagingIdentity::encode($data));
    }

    private static function save(string $file, array $value, array $ctx): array
    {
        $envelope = StagingIdentity::signed($value, StagingIngressAuthority::secret($ctx));
        $handle = fopen($file, 'x');
        StagingIdentity::check($handle !== false);
        try {
            $bytes = StagingIdentity::encode($envelope);
            StagingIdentity::check(fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle));
        } finally {
            fclose($handle);
        }

        return $envelope;
    }

    private static function entry(): void
    {
        StagingIdentity::check(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && app()->runningInConsole() && ! app()->runningUnitTests() && app()->environment('staging') && getenv('XLIPA_SYNTHETIC_ONLY') === '0');
    }

    private static function metadata(array $ctx, string $merchant): array
    {
        $root = $ctx['root'];
        $meta = StagingP10MethodVerifier::metadata(StagingIngressAuthority::canonical($root.'/r27-method.json'), $ctx, $ctx['public'], $merchant);
        $custody = StagingIngressAuthority::canonical($root.'/r27-method-key.json');
        $key = base64_decode($custody['key'], true);
        StagingIdentity::check($custody['key_id'] === $meta['key_id'] && is_string($key) && strlen($key) === 32 && $key !== str_repeat('A', 32) && hash('sha256', $key) === $meta['key_hash']);

        return $meta;
    }

    private static function scope(array $ctx, array $plan): array
    {
        self::entry();
        $root = $ctx['root'];
        StagingIdentity::check($plan['phase'] === 'p10' && ! file_exists($root.'/retired'));
        $owner = array_values(array_filter($plan['actors'], fn ($a) => $a['role'] === 'merchant'))[0];
        $user = User::query()->findOrFail($owner['actor']);
        $merchant = Merchant::query()->findOrFail($owner['merchant']);
        $claims = StagingP10Authority::actorClaims($user, $merchant, 'r27.reports.read');
        $registry = StagingIdentity::read($root.'/r27-recipients.json')[$merchant->id];
        StagingIdentity::check($registry === ['fictional' => true, 'owner' => $user->id, 'email' => $user->email, 'sms' => '+255000000001'] && str_ends_with($user->email, '@example.test') && in_array($claims['application'], $plan['applications'], true));
        $program = StagingIdentity::verified(StagingIngressAuthority::canonical($root.'/r27-program.json'), $ctx['public']);
        StagingIdentity::check(isset($program['method']['key']) && $merchant->created_by_user_id === $user->id);
        $claims['mock_pin'] = hash_file('sha256', StagingIdentity::path($root.'/r24-keys.json'));
        $destination = StagingIdentity::verified(StagingIdentity::read($root.'/funds-destinations.json')[$merchant->id.'|'.self::DESTINATION], $ctx['public']);
        foreach (['runtime', 'generation', 'release', 'store'] as $field) {
            StagingIdentity::check($destination[$field] === $ctx[$field]);
        }
        StagingIdentity::check($destination['purpose'] === 'r25.destination' && $destination['actor'] === $user->id && $destination['merchant'] === $merchant->id && $destination['reference'] === self::DESTINATION && $destination['mask'] === 'Fictional destination **** 0042' && $destination['issued'] <= time() && $destination['expires'] > time());
        $meta = self::metadata($ctx, $merchant->id);

        return ['namespace' => $ctx['namespace'], 'issuer' => $ctx['issuer'], 'runtime' => $ctx['runtime'], 'generation' => $ctx['generation'], 'release' => $ctx['release'], 'store' => $ctx['store'], 'plan' => $plan['id'], 'program' => self::digest($program), 'key_id' => $meta['key_id'], 'destination_hash' => self::digest($destination), 'actor' => $user->id, 'merchant' => $merchant->id, 'version' => $user->auth_version, 'email_version' => $user->email_binding_version, ...$claims];
    }

    private static function authorize(array $ctx, array $plan): void
    {
        $scope = self::scope($ctx, $plan);
        $root = $ctx['root'];
        StagingIdentity::check(self::metadata($ctx, $scope['merchant'])['rows'] === []);
        $uuid = fn () => (string) Str::uuid();
        $notifications = [];
        foreach ([['payment', 'email'], ['withdrawal', 'email'], ['withdrawal', 'sms'], ['withdrawal', 'email'], ['withdrawal', 'sms']] as [$kind,$channel]) {
            $notifications[] = ['kind' => $kind, 'channel' => $channel, 'recipient' => StagingIdentity::read($root.'/r27-recipients.json')[$scope['merchant']][$channel], 'delivery' => $uuid(), 'outcome' => 'delivered'];
        }
        // UUIDs are intent identifiers. Database identities come only from service results.
        $manifest = ['actor' => $scope['actor'], 'merchant' => $scope['merchant'], 'payments' => [['reference' => $uuid(), 'confirmation' => $uuid(), 'amount_tzs' => 12500, 'method' => 'synthetic_mpesa']], 'settlements' => [['source' => $uuid(), 'amount_tzs' => 12500]], 'withdrawals' => [['reference' => $uuid(), 'amount_tzs' => 2500, 'destination' => self::DESTINATION, 'advice_event' => $uuid(), 'payout_event' => $uuid(), 'payout_evidence' => $uuid(), 'reconciled' => true]], 'notifications' => $notifications, 'expected' => ['confirmed_tzs' => 12500, 'settled_tzs' => 12500, 'payout_tzs' => 2500]];
        $custody = self::save($root.'/r27-fixture-custody.json', ['purpose' => 'fictional-r27-fixtures-v1', 'runtime' => $ctx['runtime'], 'generation' => $ctx['generation'], 'release' => $ctx['release'], 'store' => $ctx['store'], 'plan' => $plan['id'], 'issued' => time(), 'expires' => $plan['expires'], 'manifest' => self::validate($manifest, $plan)], $ctx);
        self::save($root.'/r27-fixture-plan.json', ['purpose' => 'fictional-r27-chain-v1', ...$scope, 'custody' => self::digest($custody), 'actions' => self::ACTIONS, 'commands' => array_map(fn () => bin2hex(random_bytes(16)), self::ACTIONS), 'issued' => time(), 'expires' => $plan['expires']], $ctx);
    }

    private static function loadChain(array $ctx): array
    {
        $plan = StagingIngressAuthority::current($ctx['runtime']);
        $scope = self::scope($ctx, $plan);
        $custody = StagingIngressAuthority::canonical($ctx['root'].'/r27-fixture-custody.json');
        $manifest = self::custody($custody, $ctx, $plan);
        $envelope = StagingIngressAuthority::canonical($ctx['root'].'/r27-fixture-plan.json');
        StagingIdentity::check(array_keys($custody) === ['value', 'signature'] && array_keys($envelope) === ['value', 'signature']);
        $chain = StagingIdentity::verified($envelope, $ctx['public']);
        StagingIdentity::check(count($manifest['payments']) === 1 && count($manifest['settlements']) === 1 && count($manifest['withdrawals']) === 1 && $manifest['payments'][0]['method'] === 'synthetic_mpesa' && $manifest['expected'] === ['confirmed_tzs' => 12500, 'settled_tzs' => 12500, 'payout_tzs' => 2500]);
        $registry = StagingIdentity::read($ctx['root'].'/r27-recipients.json')[$scope['merchant']];
        StagingIdentity::check(count($manifest['notifications']) === 5);
        foreach (['email', 'email', 'sms', 'email', 'sms'] as $index => $channel) {
            $intent = $manifest['notifications'][$index];
            StagingIdentity::check($intent['kind'] === ($index === 0 ? 'payment' : 'withdrawal') && $intent['channel'] === $channel && $intent['recipient'] === $registry[$channel] && $intent['outcome'] === 'delivered');
        }
        StagingIdentity::check(array_is_list($chain['commands']) && is_int($chain['issued']) && $chain['issued'] >= $custody['value']['issued']);
        foreach ($chain['commands'] as $id) {
            StagingIdentity::check(is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1);
        }
        $db = new \PDO('sqlite:'.StagingIdentity::path($ctx['root'].'/admission.sqlite'));
        $revoked = $db->prepare('SELECT 1 FROM revoked WHERE id IN (?,?,?,?,?,?,?,?,?)');
        $revoked->execute($chain['commands']);
        StagingIdentity::check(! $revoked->fetchColumn());
        StagingIdentity::check($chain === ['purpose' => 'fictional-r27-chain-v1', ...$scope, 'custody' => self::digest($custody), 'actions' => self::ACTIONS, 'commands' => $chain['commands'], 'issued' => $chain['issued'], 'expires' => $plan['expires']] && $chain['issued'] <= time() && count(array_unique($chain['commands'])) === 9 && count($chain['commands']) === 9);

        return [$chain, $manifest];
    }

    public static function input(array $chain, array $manifest, int $n, array $ids, int $time): array
    {
        $m = $chain['merchant'];
        $p = $manifest['payments'][0];
        $w = $manifest['withdrawals'][0];
        $amount = $n < 5 ? 12500 : 2500;
        $resource = match ($n) {
            0 => $p['reference'],1 => $ids['payment'],2,3,4 => $ids['confirmation'],5 => $w['reference'],6,7,8 => $ids['withdrawal']
        };
        $body = match ($n) {
            1 => ['event_id' => $p['confirmation'], 'reference' => $ids['payment'], 'correlation' => 'mock_'.$ids['payment'], 'amount_tzs' => 12500, 'currency' => 'TZS', 'result' => 'ok', 'sequence' => 1, 'occurred_at' => $time],
            3,4 => ['event_id' => $n === 3 ? $chain['commands'][3] : $manifest['settlements'][0]['source'], 'merchant_id' => $m, 'payment_reference' => $ids['payment'], 'confirmation_id' => $ids['confirmation'], 'amount_tzs' => 12500, 'currency' => 'TZS', ...($n === 3 ? ['method' => 'synthetic_mpesa'] : ['provider_transaction' => 'fictional_'.$ids['payment']]), 'occurred_at' => $time],
            7,8 => ['event_id' => $n === 7 ? 'event_'.$w['payout_event'] : 'query_'.$w['payout_evidence'], 'merchant_id' => $m, 'withdrawal_reference' => $ids['withdrawal'], 'destination_reference' => self::DESTINATION, 'amount_tzs' => 2500, 'currency' => 'TZS', 'provider_transaction' => 'fictional_'.$ids['withdrawal'], 'status' => 'confirmed', 'occurred_at' => $time],
            default => []
        };

        return ['resource' => $resource, 'amount_tzs' => $amount, 'currency' => 'TZS', 'destination' => $n >= 5 ? self::DESTINATION : null, 'time' => $time, 'body' => StagingIdentity::encode($body)];
    }

    public static function claim(array $chain, int $n, array $input, string $previous, int $issued): array
    {
        return ['purpose' => 'fictional-r27-step-v1', ...array_diff_key($chain, array_flip(['purpose', 'commands', 'actions', 'issued', 'expires'])), 'id' => $chain['commands'][$n], 'command' => $chain['commands'][$n], 'ordinal' => $n, 'action' => self::ACTIONS[$n], 'resource' => '/r27/fixtures/'.$chain['merchant'].'/'.$n.'/'.$input['resource'], 'input' => $input, 'payload_hash' => self::digest($input), 'predecessor' => $previous, 'issued' => $issued, 'expires' => min($chain['expires'], $issued + 240)];
    }

    public static function validateStep(array $signed, string $public, array $expected): array
    {
        $c = StagingIdentity::verified($signed, $public);
        StagingIdentity::check(array_keys($signed) === ['value', 'signature'] && $c === $expected && $c['issued'] <= time() && $c['expires'] > time());

        return $c;
    }

    public static function current(array $allowed): array
    {
        self::entry();
        StagingIdentity::check(self::$active !== null);
        [$envelope,$expected,$original] = self::$active;
        $ctx = StagingP10Authority::runtime();
        [$chain] = self::loadChain($ctx);
        $c = self::validateStep($envelope, $ctx['public'], $expected);
        $claimPath = $ctx['root'].'/workflow-command-'.$c['command'];
        StagingIdentity::check(! file_exists($claimPath.'.outcome') && StagingIngressAuthority::canonical($claimPath.'.claimed') === $c);
        StagingIdentity::check(StagingIngressAuthority::canonical($ctx['root'].'/r27-step-'.$c['ordinal'].'.json') === $envelope);
        StagingIdentity::check($original === $chain && in_array($c['action'], $allowed, true) && auth()->id() === $c['actor'] && session('auth_version') === $c['version']);
        (new StagingCapability($ctx))->authorize($envelope, $c['actor'], $c['merchant'], $c['action'], $c['resource'], $c['version'], $c['command'], false);

        return $c;
    }

    private static function perform(array $ctx, array $c, array $ids): array
    {
        $n = $c['ordinal'];
        $actor = auth()->user();
        $m = $c['merchant'];
        $i = $c['input'];
        $body = $i['body'];
        $root = $ctx['root'];
        if ($n < 4) {
            $services = new StagingFinancialServices;

            return $services->run(function ($s) use ($actor, $m, $n, $ids, $i, $body, $ctx, $root) {
                if ($n === 0) {
                    $payment = $s->payments->create($actor, $m, 12500, 'TZS', $i['resource']);
                    StagingIdentity::check($payment['status'] === 'pending' && $s->provider->creates === 1);

                    return ['payment' => $payment['reference']];
                }
                if ($n === 1) {
                    $facts = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
                    StagingIdentity::check($s->provider->eventBody($ids['payment'], 'ok', 1, $i['time'], $facts['event_id']) === $body);
                    StagingIdentity::check($s->payments->receive($body, $s->provider->signature($body))['status'] === 'applied');
                    $rows = $s->store->rows("SELECT id FROM payment_confirmations WHERE merchant_id=? AND payment_reference=? AND amount_tzs=12500 AND currency='TZS'", [$m, $ids['payment']]);
                    StagingIdentity::check(count($rows) === 1);

                    return ['confirmation' => $rows[0]['id']];
                }
                if ($n === 2) {
                    return ['journal' => $s->ledger->post($actor, $m, $ids['confirmation'], $ids['payment'], 12500, 'TZS')['id']];
                }
                // Only the attest transaction needs a ledger read within the posting chain.
                $admission = new class extends LedgerAdmission
                {
                    public function authorized(int $actor, string $merchant, string $operation): bool
                    {
                        $c = StagingFinancialAuthority::current();

                        return $c['ordinal'] === 3 && $operation === 'read' && $actor === $c['actor'] && $merchant === $c['merchant'];
                    }

                    public function milliseconds(): int
                    {
                        return (int) floor(microtime(true) * 1000);
                    }
                };
                $signer = new StagingFixtureMethodEvidence;
                $analytics = new MerchantAnalytics(new MockPaymentLedger($s->payments, $admission), $signer);
                $signature = $signer->signature($body, $i['time']);
                $analytics->attest($actor, $m, $body, $signature, $i['time']);
                $meta = self::metadata($ctx, $m);
                StagingIdentity::check($meta['rows'] === []);
                $meta['rows'][] = ['merchant' => $m, 'payment' => $ids['payment'], 'confirmation' => $ids['confirmation'], 'body_hash' => hash('sha256', $body), 'signature' => $signature, 'received_at' => $i['time'], 'provenance' => 'fresh-signed-fixture'];
                self::save($root.'/r27-method.json.new', $meta, $ctx);
                StagingIdentity::check(rename($root.'/r27-method.json.new', $root.'/r27-method.json'));

                return ['method' => self::digest($meta)];
            });
        }
        $s = new StagingFundsServices;

        return $s->store->guarded(fn () => StagingFundsAuthority::current(), function () use ($s, $n, $actor, $m, $i, $ids, $body, $ctx, $root, $c) {
            $evidence = StagingFundsServices::evidence();
            if ($n === 4) {
                return ['settlement' => $s->funds->settle($actor, $m, $body, $evidence->signature('settlement', $body))['journal_id']];
            }
            if ($n === 5) {
                return ['withdrawal' => $s->withdrawals->request($actor, $m, 2500, self::DESTINATION, $i['resource'])['reference']];
            }
            $ref = $ids['withdrawal'];
            if ($n === 6) {
                StagingIdentity::check($s->withdrawals->dispatch($actor, $m, $ref)['status'] === 'pending');

                return ['dispatch' => $c['command']];
            }
            $dir = StagingIdentity::path($root.'/funds-provider');
            $accepted = StagingIngressAuthority::canonical($dir.'/'.$ref.'.accepted.json');
            $row = $accepted['withdrawal'];
            StagingIdentity::check($accepted['runtime'] === $ctx['runtime'] && $accepted['command'] === $ids['dispatch'] && $row['merchant_id'] === $m && $row['actor_id'] === $actor->id && $row['reference'] === $ref && $row['amount_tzs'] === 2500 && $row['destination_reference'] === self::DESTINATION);
            $signature = $evidence->signature('payout', $body);
            if ($n === 7) {
                StagingIdentity::check($s->withdrawals->receive($actor, $m, $body, $signature)['status'] === 'recorded_pending_reconciliation');

                return ['callback' => hash('sha256', $body)];
            }
            // Independent fictional provider query derives from durable acceptance, never the callback.
            $query = [...array_intersect_key($ctx, array_flip(['runtime', 'generation', 'release', 'store'])), 'purpose' => 'r25.independent-query', 'issued' => time(), 'expires' => $c['expires'], 'body' => $body, 'signature' => $signature];
            self::save($dir.'/'.$ref.'.query.json', $query, $ctx);
            $receipt = $s->withdrawals->reconcile($actor, $m, $ref);
            StagingIdentity::check($receipt['status'] === 'confirmed_fictional_payout');

            return ['receipt' => $receipt['receipt_id'], 'query' => hash('sha256', $body)];
        });
    }

    private static function execute(array $ctx, array $chain, array $claim, array $ids): void
    {
        $path = $ctx['root'].'/r27-step-'.$claim['ordinal'];
        StagingIdentity::check(! file_exists($path.'.json') && ! file_exists($path.'.result.json'));
        $signed = self::save($path.'.json', $claim, $ctx);
        $c = self::validateStep($signed, $ctx['public'], $claim);
        StagingIdentity::check(self::loadChain(StagingP10Authority::runtime())[0] === $chain);
        (new StagingCapability($ctx))->authorize($signed, $c['actor'], $c['merchant'], $c['action'], $c['resource'], $c['version'], $c['command']);
        StagingCommandState::begin($c);
        $complete = false;
        try {
            self::$active = [$signed, $c, $chain];
            self::current([$c['action']]);
            $output = self::perform($ctx, $c, $ids);
            self::current([$c['action']]);
            self::save($path.'.result.json', ['purpose' => 'fictional-r27-output-v1', 'step' => self::digest($signed), 'output' => $output], $ctx);
            $complete = true;
        } finally {
            self::$active = null;
            StagingCommandState::finish($c, $complete ? 'completed' : 'unresolved');
        }
    }

    private static function store(array $ctx): PaymentStore
    {
        $pdo = new \PDO('sqlite:'.StagingIdentity::path($ctx['root'].'/financial.sqlite'));
        $store = new PaymentStore($pdo);
        FinancialSchema::assertReady($pdo, $ctx);
        $pdo->exec('PRAGMA query_only=ON');

        return $store;
    }

    public static function inventory(PaymentStore $store, string $merchant, array $ids, array $notifications): array
    {
        $rows = fn (string $sql) => $store->rows($sql, [$merchant]);
        $payments = $rows('SELECT c.id,c.payment_reference,c.amount_tzs,j.id AS journal FROM payment_confirmations c JOIN ledger_journals j ON j.confirmation_id=c.id AND j.merchant_id=c.merchant_id AND j.amount_tzs=c.amount_tzs JOIN ledger_seals s ON s.journal_id=j.id WHERE c.merchant_id=?');
        StagingIdentity::check($payments === [['id' => $ids['confirmation'], 'payment_reference' => $ids['payment'], 'amount_tzs' => 12500, 'journal' => $ids['journal']]]);
        $life = $rows('SELECT j.* FROM ledger_lifecycle_journals j JOIN ledger_lifecycle_seals s ON s.journal_id=j.id WHERE j.merchant_id=? ORDER BY j.kind');
        StagingIdentity::check(array_column($life, 'kind') === ['payout', 'reserve', 'settlement'] && array_column($life, 'amount_tzs') === [2500, 2500, 12500]);
        StagingIdentity::check($life[0]['id'] === $ids['receipt'] && $life[0]['related_withdrawal'] === $ids['withdrawal'] && hash('sha256', $life[0]['body']) === $ids['query'] && $life[1]['withdrawal_reference'] === $ids['withdrawal'] && $life[2]['id'] === $ids['settlement'] && $life[2]['source_journal'] === $ids['journal']);
        foreach (['ledger' => 1, 'ledger_lifecycle' => 3] as $prefix => $count) {
            $balances = $rows("SELECT j.id, sum(CASE WHEN p.direction='debit' THEN p.amount_tzs ELSE -p.amount_tzs END) AS balance FROM {$prefix}_journals j JOIN {$prefix}_postings p ON p.journal_id=j.id WHERE j.merchant_id=? GROUP BY j.id");
            StagingIdentity::check(array_column($balances, 'balance') === array_fill(0, $count, 0));
        }
        $dispatch = $rows('SELECT w.reference,w.amount_tzs,w.destination_reference FROM funds_withdrawals w JOIN funds_dispatches d ON w.reference=d.withdrawal_reference WHERE w.merchant_id=?');
        StagingIdentity::check($dispatch === [['reference' => $ids['withdrawal'], 'amount_tzs' => 2500, 'destination_reference' => self::DESTINATION]]);
        $events = $rows('SELECT id,kind,source_id FROM p10_events WHERE merchant_id=? ORDER BY kind');
        StagingIdentity::check(array_column($events, 'kind') === ['payment.confirmed', 'payout.confirmed', 'withdrawal.requested'] && array_column($events, 'source_id') === [$ids['confirmation'], $ids['receipt'], $ids['withdrawal']]);
        $documents = [];
        foreach (['payment' => $ids['confirmation'], 'settlement' => $ids['settlement'], 'advice' => $events[2]['id'], 'payout' => $events[1]['id']] as $kind => $source) {
            $documents[] = compact('kind', 'source');
        }
        $receipts = $rows("SELECT id,source_id,content,content_hash FROM p10_documents WHERE merchant_id=? AND kind='payout'");
        StagingIdentity::check(count($receipts) === 1 && $receipts[0]['source_id'] === $events[1]['id'] && hash('sha256', $receipts[0]['content']) === $receipts[0]['content_hash']);
        $deliveries = [];
        foreach ([0, 2, 2, 1, 1] as $k => $index) {
            $intent = $notifications[$k];
            $matches = $store->rows('SELECT id FROM p10_deliveries WHERE merchant_id=? AND event_id=? AND channel=? AND recipient_hash=?', [$merchant, $events[$index]['id'], $intent['channel'], hash('sha256', $intent['recipient'])]);
            StagingIdentity::check(count($matches) === 1);
            $deliveries[] = ['id' => $matches[0]['id'], 'event' => $events[$index]['id'], 'channel' => $intent['channel'], 'outcome' => $intent['outcome']];
        }
        StagingIdentity::check(count($rows('SELECT id FROM p10_deliveries WHERE merchant_id=?')) === 5 && count(array_unique(array_column($deliveries, 'id'))) === 5);

        return ['categories' => ['payment', 'method', 'settlement', 'withdrawal-advice', 'confirmed-reconciled-payout', 'payment-notification', 'withdrawal-notification'], 'confirmed_tzs' => $payments[0]['amount_tzs'], 'settled_tzs' => $life[2]['amount_tzs'], 'payout_tzs' => $life[0]['amount_tzs'], 'documents' => $documents, 'receipt_document' => $receipts[0]['id'], 'events' => $events, 'deliveries' => $deliveries];
    }

    public static function verifyResult(array $envelope, string $public, array $expected): array
    {
        $v = StagingIdentity::verified($envelope, $public);
        StagingIdentity::check(array_keys($envelope) === ['value', 'signature'] && $v === $expected && $v['purpose'] === 'fictional-r27-fixture-result-v1' && $v['expires'] > time());

        return $v;
    }

    private static function certify(array $ctx, array $chain, array $manifest, array $ids, string $previous, bool $publish): array
    {
        $root = $ctx['root'];
        $store = self::store($ctx);
        $merchant = $chain['merchant'];
        $inventory = self::inventory($store, $merchant, $ids, $manifest['notifications']);
        $meta = self::metadata($ctx, $merchant);
        StagingIdentity::check(self::digest($meta) === $ids['method'] && count($meta['rows']) === 1);
        $rows = $store->rows('SELECT * FROM analytics_methods WHERE merchant_id=?', [$merchant]);
        StagingIdentity::check(count($rows) === 1);
        $row = $rows[0];
        StagingIdentity::check($row['payment_reference'] === $ids['payment'] && $row['confirmation_id'] === $ids['confirmation'] && $row['event_id'] === $chain['commands'][3]);
        $callback = $store->rows('SELECT body,signature,body_hash FROM funds_events WHERE merchant_id=? AND withdrawal_reference=?', [$merchant, $ids['withdrawal']]);
        StagingIdentity::check(count($callback) === 1 && $callback[0]['body_hash'] === $ids['callback'] && hash('sha256', $callback[0]['body']) === $ids['callback']);
        $provider = StagingIdentity::path($root.'/funds-provider').'/'.$ids['withdrawal'];
        $accepted = StagingIngressAuthority::canonical($provider.'.accepted.json');
        $query = StagingIdentity::verified(StagingIngressAuthority::canonical($provider.'.query.json'), $ctx['public']);
        StagingIdentity::check($accepted['command'] === $ids['dispatch'] && $accepted['runtime'] === $ctx['runtime'] && $accepted['withdrawal'] === $store->rows('SELECT * FROM funds_withdrawals WHERE merchant_id=? AND reference=?', [$merchant, $ids['withdrawal']])[0]);
        StagingIdentity::check($query['purpose'] === 'r25.independent-query' && hash('sha256', $query['body']) === $ids['query'] && $ids['query'] !== $ids['callback']);
        foreach (['runtime', 'generation', 'release', 'store'] as $field) {
            StagingIdentity::check($query[$field] === $ctx[$field]);
        }
        $key = base64_decode(StagingIdentity::read($root.'/r27-method-key.json')['key'], true);
        $facts = MethodAttestationProtocol::verify($row['body'], $row['signature'], $row['received_at'], $key);
        StagingIdentity::check($facts['merchant_id'] === $merchant && $facts['payment_reference'] === $ids['payment'] && $facts['confirmation_id'] === $ids['confirmation'] && $facts['amount_tzs'] === 12500 && $row['method'] === 'synthetic_mpesa' && $facts['method'] === $row['method'] && $row['body_hash'] === hash('sha256', $row['body']));
        StagingIdentity::check($meta['rows'][0] === ['merchant' => $merchant, 'payment' => $ids['payment'], 'confirmation' => $ids['confirmation'], 'body_hash' => $row['body_hash'], 'signature' => $row['signature'], 'received_at' => $row['received_at'], 'provenance' => 'fresh-signed-fixture']);
        $value = ['purpose' => 'fictional-r27-fixture-result-v1', ...array_intersect_key($chain, array_flip(['runtime', 'generation', 'release', 'store', 'plan', 'actor', 'merchant', 'expires', 'custody', 'program', 'key_id'])), 'predecessor' => $previous, 'ids' => $ids, ...$inventory];
        $path = $root.'/r27-verified-fixture-result.json';
        if ($publish) {
            StagingIdentity::check($store->rows("SELECT id FROM p10_deliveries WHERE merchant_id=? AND (status!='pending' OR attempts!=0)", [$merchant]) === []);
            self::save($path, $value, $ctx);
        }

        return self::verifyResult(StagingIngressAuthority::canonical($path), $ctx['public'], $value);
    }

    public static function handle(string $operation): array
    {
        self::entry();
        $ctx = StagingP10Authority::runtime();
        $root = $ctx['root'];
        if ($operation === 'authorize') {
            self::authorize($ctx, StagingIngressAuthority::current($ctx['runtime']));

            return ['custody' => 'authorized'];
        }
        [$chain,$manifest] = self::loadChain($ctx);
        if ($operation === 'inspect') {
            return ['custody' => 'verified', 'merchant' => $chain['merchant'], 'commands' => $chain['commands']];
        }
        $start = match ($operation) {
            'prepare' => 0,'payout' => 6,'certify','verify' => 9
        };
        $end = $start === 0 ? 6 : 9;
        $previous = self::digest($chain);
        $ids = [];
        $old = auth()->user();
        $session = session()->all();
        try {
            auth()->setUser(User::query()->findOrFail($chain['actor']));
            session()->flush();
            session()->replace(['auth_version' => $chain['version']]);
            for ($n = 0; $n < $end; $n++) {
                $path = $root.'/r27-step-'.$n;
                if ($n === 6) {
                    $advice = self::store($ctx)->rows("SELECT id FROM p10_events WHERE merchant_id=? AND kind='withdrawal.requested' AND source_id=?", [$chain['merchant'], $ids['withdrawal']]);
                    StagingIdentity::check(count($advice) === 1);
                    $previous = self::digest([$previous, $advice[0]['id']]);
                }
                if ($n >= $start) {
                    $input = self::input($chain, $manifest, $n, $ids, (int) floor(microtime(true) * 1000));
                    self::execute($ctx, $chain, self::claim($chain, $n, $input, $previous, time()), $ids);
                }
                $signed = StagingIngressAuthority::canonical($path.'.json');
                $c = StagingIdentity::verified($signed, $ctx['public']);
                $input = self::input($chain, $manifest, $n, $ids, $c['input']['time']);
                StagingIdentity::check($c === self::claim($chain, $n, $input, $previous, $c['issued']));
                $base = $root.'/workflow-command-'.$c['command'];
                StagingIdentity::check(StagingIngressAuthority::canonical($base.'.claimed') === $c && file_get_contents(StagingIdentity::path($base.'.outcome')) === 'completed');
                $admission = new \PDO('sqlite:'.StagingIdentity::path($root.'/admission.sqlite'));
                $check = $admission->prepare('SELECT count(*) FROM commands WHERE id=? AND capability=? AND NOT EXISTS (SELECT 1 FROM revoked WHERE id=?)');
                $check->execute([$c['command'], $c['id'], $c['id']]);
                StagingIdentity::check((int) $check->fetchColumn() === 1);
                $check->closeCursor();
                unset($check, $admission);
                $result = StagingIdentity::verified(StagingIngressAuthority::canonical($path.'.result.json'), $ctx['public']);
                StagingIdentity::check($result['purpose'] === 'fictional-r27-output-v1' && $result['step'] === self::digest($signed));
                $ids = [...$ids, ...$result['output']];
                $previous = self::digest($result);
            }
            StagingIdentity::check(self::loadChain(StagingP10Authority::runtime())[0] === $chain);

            return $start === 9 ? self::certify($ctx, $chain, $manifest, $ids, $previous, $operation === 'certify') : ['completed' => $operation, 'next' => 'separately authorized P10 sweep'];
        } finally {
            session()->flush();
            session()->replace($session);
            $old === null ? auth()->forgetUser() : auth()->setUser($old);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        StagingIdentity::check(PHP_SAPI === 'cli' && count($argv) === 3 && in_array($argv[2], ['authorize', 'inspect', 'prepare', 'payout', 'certify', 'verify'], true));
        $context = StagingIdentity::load($argv[1]);
        StagingRuntime::application($context);
        echo StagingIdentity::encode(R27AcceptanceFixtures::handle($argv[2])).PHP_EOL;
    } catch (\Throwable) {
        fwrite(STDERR, "Fictional fixture operation denied; inspect retained claims before any further action.\n");
        exit(1);
    }
}
