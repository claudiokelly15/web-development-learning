<?php

namespace Tests\Feature;

use App\Actions\Payments\AnalyticsEvidence;
use App\Actions\Payments\FictionalFundsEvidence;
use App\Actions\Payments\FictionalMockProvider;
use App\Actions\Payments\FictionalPayoutProvider;
use App\Actions\Payments\FinancialReportExport;
use App\Actions\Payments\FundsAdmission;
use App\Actions\Payments\LedgerLifecycle;
use App\Actions\Payments\MerchantAnalytics;
use App\Actions\Payments\MerchantFinancialReports;
use App\Actions\Payments\MerchantNotificationService;
use App\Actions\Payments\MerchantWithdrawals;
use App\Actions\Payments\MethodAttestationProtocol;
use App\Actions\Payments\MethodAttestationVerifier;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\NotificationSchema;
use App\Actions\Payments\NotificationTransport;
use App\Actions\Payments\PaymentEngine;
use App\Actions\Payments\PaymentStore;
use App\Actions\Payments\ReconciledPayoutProvider;
use App\Models\PlatformRoleAssignment;
use App\Models\User;
use App\Staging\R27AcceptanceFixtures;
use App\Staging\StagingIdentity;
use App\Staging\StagingIngressAuthority;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\AnalyticsStoreFixture;
use Tests\Support\FakeFundsAdmission;
use Tests\Support\FakeLedgerAdmission;
use Tests\Support\FakePaymentAdmission;
use Tests\Support\LedgerStoreFixture;
use Tests\Support\LifecycleStoreFixture;
use Tests\Support\MockPaymentJourney;
use Tests\Support\PaymentLinkStoreFixture;
use Tests\TestCase;

class P10NotificationsReportsTest extends TestCase
{
    use MockPaymentJourney;

    private MockPaymentLedger $ledger;

    private LedgerLifecycle $funds;

    private FakeFundsAdmission $fundsAdmission;

    private FictionalFundsEvidence $evidence;

    private MerchantNotificationService $notifications;

    private MerchantFinancialReports $reports;

    private NotificationTransport $transport;

    public function test_r27_exact_service_chain_persists_balanced_verified_nonempty_inventory(): void
    {
        require_once base_path('../scripts/r27-acceptance-fixtures.php');
        [$actor,$merchant] = $this->ready();
        $m = $merchant->id;
        [$payment,$confirmation] = $this->confirm($actor, $merchant);
        $store = new PaymentStore($this->paymentPdo);
        $journal = $store->rows('SELECT id FROM ledger_journals')[0]['id'];
        $clock = $this->fundsAdmission->time;
        $facts = ['event_id' => (string) Str::uuid(), 'merchant_id' => $m, 'payment_reference' => $payment, 'confirmation_id' => $confirmation, 'amount_tzs' => 12500, 'currency' => 'TZS'];
        $body = json_encode([...$facts, 'method' => 'synthetic_mpesa', 'occurred_at' => $clock], JSON_THROW_ON_ERROR);
        $method = new AnalyticsEvidence(str_repeat('A', 32));
        $signature = $method->signature($body);
        $analytics = new MerchantAnalytics($this->ledger, $method);
        $analytics->attest($actor, $m, $body, $signature, $clock);
        foreach ([$clock - 30000, $clock + 300000] as $at) {
            $this->assertSame('synthetic_mpesa', $method->verify($body, $signature, $at)['method']);
        }
        foreach ([$clock - 30001, $clock + 300001] as $at) {
            $this->denied(422, fn () => $method->verify($body, $signature, $at));
        }
        $this->denied(401, fn () => $method->verify($body.' ', $signature, $clock));
        $this->denied(503, fn () => MethodAttestationProtocol::verify($body, $signature, $clock, random_bytes(31)));
        $this->denied(401, fn () => MethodAttestationProtocol::verify($body, $signature, $clock, random_bytes(32)));
        $admission = new class($actor->id, $m, $clock) extends FundsAdmission
        {
            public function __construct(private int $owner, private string $tenant, private int $clock) {}

            public function authorized(int $actor, string $merchant, string $operation): bool
            {
                return $actor === $this->owner && $merchant === $this->tenant && in_array($operation, ['read', 'withdraw', 'dispatch', 'event', 'reconcile', 'settle'], true);
            }

            public function milliseconds(): int
            {
                return $this->clock;
            }

            public function destination(int $actor, string $merchant, string $reference): ?array
            {
                return $this->authorized($actor, $merchant, 'withdraw') && $reference === 'fictional-destination-0042' ? ['reference' => $reference, 'mask' => 'Fictional destination **** 0042'] : null;
            }
        };
        $funds = new LedgerLifecycle($this->ledger, $admission, $this->evidence);
        $provider = new FictionalPayoutProvider($this->evidence);
        $withdrawals = new MerchantWithdrawals($funds, $admission, $this->evidence, $provider);
        $proof = fn (int $amount) => $this->evidence->body([...$facts, 'amount_tzs' => $amount, 'provider_transaction' => 'fictional_'.$payment, 'occurred_at' => $clock]);
        $settle = fn (string $raw) => $funds->settle($actor, $m, $raw, $this->evidence->signature('settlement', $raw));
        $this->denied(409, fn () => $settle($proof(12501)));
        $this->assertSame([], $store->rows('SELECT * FROM ledger_lifecycle_journals'));
        $settlement = $settle($proof(12500))['journal_id'];
        $this->denied(409, fn () => $withdrawals->request($actor, $m, 12501, 'fictional-destination-0042', 'fictional-overdraw-01'));
        $this->denied(422, fn () => $withdrawals->request($actor, $m, 2500, 'wrong', 'fictional-invalid-01'));
        $this->assertSame([], $store->rows('SELECT * FROM funds_withdrawals'));
        $withdrawal = $withdrawals->request($actor, $m, 2500, 'fictional-destination-0042', 'fictional-fixture-01')['reference'];
        $this->assertCount(3, $this->notifications->sweep($actor, $m)['deliveries']);
        $this->assertSame('pending', $withdrawals->dispatch($actor, $m, $withdrawal)['status']);
        $this->assertSame('pending_reconciliation', $withdrawals->dispatch($actor, $m, $withdrawal)['status']);
        $this->assertSame(1, $provider->creates);
        $this->assertCount(1, $store->rows('SELECT * FROM funds_dispatches'));
        $callback = $provider->eventBody($withdrawal, 'confirmed', $clock);
        $withdrawals->receive($actor, $m, $callback, $this->evidence->signature('payout', $callback));
        $this->assertCount(2, $this->notifications->sweep($actor, $m)['events']);
        $this->assertSame([], $store->rows("SELECT * FROM p10_documents WHERE kind='payout'"));
        $bad = new class($this->evidence, $callback) implements ReconciledPayoutProvider
        {
            public array $changes = ['amount_tzs' => 2501];

            public function __construct(private FictionalFundsEvidence $proof, private string $callback) {}

            public function id(): string
            {
                return 'fictional_payout';
            }

            public function create(array $withdrawal): array
            {
                throw new \LogicException;
            }

            public function reconciliationEvidence(string $reference, int $time): array
            {
                $body = $this->proof->body([...json_decode($this->callback, true, 16, JSON_THROW_ON_ERROR), ...$this->changes]);

                return ['body' => $body, 'signature' => $this->proof->signature('payout', $body)];
            }
        };
        $this->denied(409, fn () => (new MerchantWithdrawals($funds, $admission, $this->evidence, $bad))->reconcile($actor, $m, $withdrawal));
        foreach (['withdrawal_reference', 'merchant_id'] as $field) {
            $bad->changes = [$field => (string) Str::uuid()];
            $this->denied(404, fn () => (new MerchantWithdrawals($funds, $admission, $this->evidence, $bad))->reconcile($actor, $m, $withdrawal));
        }
        $this->assertSame(2500, $funds->overview($actor, $m)['position']['reserved_tzs']);
        $receipt = $withdrawals->reconcile($actor, $m, $withdrawal)['receipt_id'];
        $history = $this->notifications->sweep($actor, $m);
        $this->assertCount(5, $history['deliveries']);
        $query = hash('sha256', $store->rows("SELECT body FROM ledger_lifecycle_journals WHERE kind='payout'")[0]['body']);
        $this->assertNotSame(hash('sha256', $callback), $query);
        $ids = compact('payment', 'confirmation', 'journal', 'settlement', 'withdrawal', 'receipt', 'query');
        $intents = array_map(fn ($channel) => ['channel' => $channel, 'recipient' => $channel === 'email' ? $actor->email : '+255700000001', 'outcome' => 'delivered'], ['email', 'email', 'sms', 'email', 'sms']);
        $inventory = R27AcceptanceFixtures::inventory($store, $m, $ids, $intents);
        $this->assertSame([12500, 12500, 2500], [$inventory['confirmed_tzs'], $inventory['settled_tzs'], $inventory['payout_tzs']]);
        $this->assertCount(4, $inventory['documents']);
        $this->assertCount(5, $inventory['deliveries']);
        foreach (['advice', 'payout'] as $kind) {
            $event = array_values(array_filter($inventory['documents'], fn ($row) => $row['kind'] === $kind))[0]['source'];
            $this->assertStringStartsWith('%PDF', $this->notifications->document($actor, $m, $event)['content']);
        }
        $report = $this->reports->report($actor, $m, [], $clock);
        $this->assertSame(12500, $report['analytics']['methods']['synthetic_mpesa']['value_tzs']);
        $this->assertSame(12500, $report['funds']['position']['settled_simulated_tzs']);
        $this->assertSame(2500, $report['funds']['position']['completed_fictional_payout_tzs']);
        $this->assertSame(10000, $report['funds']['position']['simulated_available_tzs']);
        $this->assertSame(0, $report['funds']['position']['reserved_tzs']);
        foreach (['csv', 'pdf', 'xlsx'] as $format) {
            $export = $this->reports->export($actor, $m, [], $clock, $format);
            $this->assertNotEmpty($export['content']);
            if ($format === 'csv') {
                foreach ([$payment, '12500', '2500', 'synthetic_mpesa'] as $value) {
                    $this->assertStringContainsString($value, $export['content']);
                }
            }
        }
        $this->denied(503, fn () => $this->reports->report($actor, (string) Str::ulid(), [], $clock));
        $other = User::factory()->create();
        $this->denied(503, fn () => $this->reports->report($other, $m, [], $clock));
        $this->denied(503, fn () => $this->notifications->document($other, $m, $event));
        $this->assertSame(1, $provider->creates);
        $provider->scenario = 'unresolved';
        $lost = $withdrawals->request($actor, $m, 100, 'fictional-destination-0042', 'fictional-interrupted-02')['reference'];
        $this->assertSame('unresolved', $withdrawals->dispatch($actor, $m, $lost)['status']);
        $this->assertSame('pending_reconciliation', $withdrawals->dispatch($actor, $m, $lost)['status']);
        $this->assertSame(2, $provider->creates);
        $this->assertSame(100, $funds->overview($actor, $m)['position']['reserved_tzs']);
        $this->assertSame([], $this->transport->calls);
    }

    /** Same ephemeral boundary harness as the ingress tests. No CLI main, configured anchor or runtime bootstrap. */
    private function loadIsolatedChain(): void
    {
        if (class_exists(R27Chain\R27AcceptanceFixtures::class, false)) {
            return;
        }
        $aliases = 'use Tests\Feature\R27BoundaryFixture\{StagingIdentity,StagingIngressAuthority,StagingP10Authority,StagingP10MethodVerifier}; use App\Staging\{StagingCapability,StagingCommandState,FinancialSchema,StagingLinkAdmission,StagingFundsPaymentProvider};';
        foreach (['StagingFinancialAuthority', 'StagingFundsAuthority', 'StagingFixtureMethodEvidence', 'StagingFinancialServices', 'StagingFundsServices', 'StagingPaymentAdmission', 'StagingLedgerAdmission', 'StagingFundsAdmission', 'StagingFundsPaymentAdmission', 'StagingFundsLedgerAdmission', 'StagingFundsProviderRegistry', 'MerchantAnalytics', 'R27AcceptanceFixtures'] as $class) {
            $file = match ($class) {
                'MerchantAnalytics' => app_path('Actions/Payments/MerchantAnalytics.php'),
                'R27AcceptanceFixtures' => base_path('../scripts/r27-acceptance-fixtures.php'),
                default => app_path('Staging/'.$class.'.php')
            };
            $source = file_get_contents($file);
            if ($class === 'MerchantAnalytics') {
                $source = str_replace(['namespace App\Actions\Payments;', 'use App\Staging\StagingFixtureMethodEvidence;'], ['namespace Tests\Feature\R27Chain; use App\Actions\Payments\{MethodAttestationVerifier,MockPaymentLedger,AnalyticsEvidence,PaymentStore};', ''], $source);
            } else {
                $source = str_replace('namespace App\Staging;', 'namespace Tests\Feature\R27Chain; '.$aliases, $source);
            }
            if ($class === 'R27AcceptanceFixtures') {
                $source = substr($source, 0, strrpos($source, "\nif (realpath("));
                $source = str_replace(["require_once __DIR__.'/../backend/vendor/autoload.php';", 'use App\Actions\Payments\MerchantAnalytics;', '@example'], ['', '', '@fixture'], $source);
                $source = preg_replace('/StagingIdentity::check\(PHP_SAPI === .*?;/', 'StagingIdentity::check(app()->runningUnitTests());', $source, 1, $count);
                $this->assertSame(1, $count);
            }
            if (in_array($class, ['StagingFinancialAuthority', 'StagingFundsAuthority'], true)) {
                $source = preg_replace('/&& realpath\(.*?&& is_file\(.*?\)\) \{/s', '&& app()->runningUnitTests()) {', $source, 1, $count);
                $this->assertSame(1, $count);
            }
            eval(substr($source, 5));
        }
    }

    public function test_r27_ephemeral_signed_chain_reaches_certification_and_denies_changed_result(): void
    {
        [$actor,$merchant,$application] = $this->eligible();
        $this->loadIsolatedChain();
        $failure = StagingP10IntegrationTest::withBoundaryFixture(function ($ctx, $secret, $program, $save) use ($actor, $merchant, $application) {
            DB::statement('PRAGMA recursive_triggers=ON');
            $root = $ctx['root'];
            $m = $merchant->id;
            $sign = fn ($data) => StagingIdentity::signed($data, $secret);
            $save(dirname($root).'/issuer-secret.json', ['secret' => base64_encode($secret)]);
            $save($root.'/r24-keys.json', ['mock' => base64_encode(random_bytes(32))]);
            $settle = random_bytes(32);
            $payout = random_bytes(32);
            $save($root.'/r25-keys.json', ['settlement' => base64_encode($settle), 'payout' => base64_encode($payout)]);
            $save($root.'/r27-recipients.json', [$m => ['fictional' => true, 'owner' => $actor->id, 'email' => $actor->email, 'sms' => '+255000000001']]);
            foreach (array_keys($program['files']) as $file) {
                $program['files'][$file] = hash_file('sha256', $root.'/'.$file);
            }
            mkdir($root.'/funds-provider');
            $binding = ['runtime' => $ctx['runtime'], 'generation' => $ctx['generation'], 'release' => $ctx['release'], 'store' => $ctx['store']];
            $dates = ['issued' => time() - 1, 'expires' => $ctx['expires']];
            $save($root.'/funds-destinations.json', [$m.'|fictional-destination-0042' => $sign([...$binding, 'purpose' => 'r25.destination', 'actor' => $actor->id, 'merchant' => $m, 'reference' => 'fictional-destination-0042', 'mask' => 'Fictional destination **** 0042', ...$dates])]);
            $key = random_bytes(32);
            $id = bin2hex(random_bytes(16));
            $save($root.'/r27-method-key.json', ['key_id' => $id, 'key' => base64_encode($key)]);
            $save($root.'/r27-method.json', $sign(['purpose' => 'fictional-r27-method-v1', ...$binding, 'key_id' => $id, 'key_hash' => hash('sha256', $key), 'merchants' => [$m], 'rows' => [], ...$dates]));
            $program['method'] = ['key' => hash_file('sha256', $root.'/r27-method-key.json')];
            $save($root.'/r27-program.json', $sign($program));
            $other = (string) Str::ulid();
            $roles = [['actor' => $actor->id, 'role' => 'merchant', 'merchant' => $m], ['actor' => 9002, 'role' => 'merchant', 'merchant' => $other], ['actor' => 9003, 'role' => 'chief_admin', 'merchant' => null], ['actor' => 9004, 'role' => 'admin', 'merchant' => null]];
            $plan = ['purpose' => StagingIngressAuthority::PURPOSE];
            $plan = ['namespace' => $ctx['namespace'], 'purpose' => $plan['purpose'], 'issuer' => $ctx['issuer'], 'runtime' => $ctx['runtime'], 'generation' => $ctx['generation'], 'release' => $ctx['release'], 'origin' => $ctx['origin'], 'store' => $ctx['store'], 'headers' => $ctx['headers'], 'schemas' => $ctx['schemas'], 'pins' => StagingIngressAuthority::pins(), 'id' => bin2hex(random_bytes(16)), 'actors' => $roles, 'merchants' => [$m, $other], 'applications' => [$application->id], 'phase' => 'p10', ...$dates];
            $save($root.'/r27-ingress.json', $sign($plan));
            $runner = R27Chain\R27AcceptanceFixtures::class;
            try {
                $this->assertSame('authorized', $runner::handle('authorize')['custody']);
                $deny = function (callable $work) {
                    try {
                        $work();
                    } catch (\LogicException) {
                        $this->addToAssertionCount(1);

                        return;
                    }
                    $this->fail('Expected denial');
                };
                $path = $root.'/r27-fixture-plan.json';
                $chain = StagingIdentity::read($path)['value'];
                foreach (['actor', 'merchant', 'version', 'authority_version', 'membership', 'application', 'profile_version', 'program', 'custody', 'key_id', 'destination_hash', 'mock_pin', 'store', 'generation', 'runtime', 'release'] as $field) {
                    $save($path, $sign([...$chain, $field => 'wrong']));
                    $deny(fn () => $runner::handle('prepare'));
                }
                $save($path, $sign($chain));
                $db = new \PDO('sqlite:'.$root.'/admission.sqlite');
                $db->prepare('INSERT INTO revoked VALUES(?)')->execute([$chain['commands'][2]]);
                $deny(fn () => $runner::handle('prepare'));
                $db->prepare('DELETE FROM revoked WHERE id=?')->execute([$chain['commands'][2]]);
                $this->assertSame(0, $db->query('SELECT count(*) FROM commands')->fetchColumn());
                unset($db);
                $this->assertSame([], glob($root.'/workflow-command-*.claimed'));
                $before = new \PDO('sqlite:'.$root.'/financial.sqlite');
                foreach (['payment_intents', 'ledger_journals', 'analytics_methods', 'funds_withdrawals', 'funds_dispatches', 'ledger_lifecycle_journals', 'p10_events', 'p10_deliveries'] as $table) {
                    $this->assertSame(0, $before->query("SELECT count(*) FROM $table")->fetchColumn());
                }
                unset($before);
                $this->assertSame('prepare', $runner::handle('prepare')['completed']);
                $deny(fn () => $runner::handle('payout'));
                $this->assertCount(6, glob($root.'/workflow-command-*.claimed'));
                $store = new PaymentStore(new \PDO('sqlite:'.$root.'/financial.sqlite'));
                $payment = new FakePaymentAdmission;
                $payment->actor = $actor->id;
                $payment->merchant = $m;
                $payment->allow = true;
                $ledgerAdmission = new FakeLedgerAdmission;
                $fundsAdmission = new FakeFundsAdmission;
                foreach ([$ledgerAdmission, $fundsAdmission] as $a) {
                    $a->actor = $actor->id;
                    $a->merchant = $m;
                    $a->allow = true;
                }
                $engine = new PaymentEngine($store, new FictionalMockProvider(random_bytes(32)), $payment);
                $ledger = new MockPaymentLedger($engine, $ledgerAdmission);
                $funds = new LedgerLifecycle($ledger, $fundsAdmission, new FictionalFundsEvidence($settle, $payout));
                $transport = new class implements NotificationTransport
                {
                    public function send(string $channel, string $recipient, string $subject, string $message, string $deliveryId): array
                    {
                        throw new \LogicException('Transport forbidden');
                    }
                };
                $notifications = new MerchantNotificationService($ledger, $funds, fn () => (int) floor(microtime(true) * 1000), random_bytes(32), $transport, fn () => '+255000000001');
                $sweep = function () use ($notifications, $actor, $m, $payment, $ledgerAdmission, $fundsAdmission) {
                    $payment->time = $ledgerAdmission->time = $fundsAdmission->time = (int) floor(microtime(true) * 1000);

                    return $notifications->sweep($actor, $m);
                };
                $this->assertCount(3, $sweep()['deliveries']);
                $this->assertSame('payout', $runner::handle('payout')['completed']);
                $deny(fn () => $runner::handle('payout'));
                $deny(fn () => $runner::handle('prepare'));
                $this->assertCount(1, $store->rows('SELECT * FROM funds_dispatches'));
                $deny(fn () => $runner::handle('certify'));
                $this->assertFileDoesNotExist($root.'/r27-verified-fixture-result.json');
                $this->assertCount(5, $sweep()['deliveries']);
                $result = $runner::handle('certify');
                $this->assertSame(2500, $result['payout_tzs']);
                $this->assertSame($result, $runner::handle('verify'));
                $this->assertCount(9, glob($root.'/workflow-command-*.claimed'));
                $metadata = StagingIdentity::read($root.'/r27-method.json');
                $save($root.'/r27-method.json', $sign([...$metadata['value'], 'rows' => []]));
                $deny(fn () => $runner::handle('verify'));
                $save($root.'/r27-method.json', $metadata);
                $this->assertSame($result, $runner::handle('verify'));
            } catch (\Throwable $error) {
                return $error->getMessage().' '.implode(',', array_map(fn ($f) => ($f['function'] ?? '').':'.($f['line'] ?? 0), array_slice($error->getTrace(), 0, 12)));
            }
            $save($root.'/r27-verified-fixture-result.json', $sign([...$result, 'events' => []]));
            try {
                $runner::handle('verify');

                return 'Changed result accepted';
            } catch (\LogicException) {
                return null;
            }
        });
        $this->assertNull($failure, $failure ?? '');
    }

    private function ready(): array
    {
        [$owner,$merchant] = $this->eligible();
        LedgerStoreFixture::install($this->paymentPdo);
        PaymentLinkStoreFixture::install($this->paymentPdo);
        AnalyticsStoreFixture::install($this->paymentPdo);
        LifecycleStoreFixture::install($this->paymentPdo);
        foreach ([...NotificationSchema::statements(), ...NotificationSchema::completionStatements()] as $sql) {
            $this->paymentPdo->exec($sql);
        }
        $this->paymentAdmission->allow = true;
        $admission = new FakeLedgerAdmission;
        $admission->actor = $owner->id;
        $admission->merchant = $merchant->id;
        $admission->allow = true;
        $this->ledger = new MockPaymentLedger($this->payments->engine, $admission);
        $this->fundsAdmission = new FakeFundsAdmission;
        $this->fundsAdmission->actor = $owner->id;
        $this->fundsAdmission->merchant = $merchant->id;
        $this->fundsAdmission->allow = true;
        $this->evidence = new FictionalFundsEvidence(str_repeat('S', 32), str_repeat('P', 32));
        $this->funds = new LedgerLifecycle($this->ledger, $this->fundsAdmission, $this->evidence);
        $this->transport = new class implements NotificationTransport
        {
            public string $status = 'delivered';

            public array $calls = [];

            public function send(string $channel, string $recipient, string $subject, string $message, string $deliveryId): array
            {
                $this->calls[] = compact('channel', 'recipient', 'subject', 'message', 'deliveryId');

                return ['status' => $this->status, 'receipt' => $this->status === 'delivered' ? 'fake_receipt_'.$deliveryId : null];
            }
        };
        $this->notifications = new MerchantNotificationService($this->ledger, $this->funds, fn (): int => max($this->paymentAdmission->time, $this->fundsAdmission->time), str_repeat('N', 32), $this->transport, fn (string $id, int $ownerId): string => '+255700000001');
        $this->reports = new MerchantFinancialReports($this->ledger, $this->funds, new MerchantAnalytics($this->ledger, new AnalyticsEvidence(str_repeat('A', 32))));
        app()->instance(MerchantNotificationService::class, $this->notifications);
        app()->instance(MerchantFinancialReports::class, $this->reports);
        app()->instance('p10.clock', fn (): int => $this->paymentAdmission->time);

        return [$owner, $merchant];
    }

    private function confirm($owner, $merchant): array
    {
        $payment = $this->createPayment($merchant)->assertOk()->json();
        $reference = $payment['reference'];
        $this->receiveEvent($this->event($reference))->assertOk();
        $id = $this->paymentPdo->query('SELECT id FROM payment_confirmations')->fetchColumn();
        $this->ledger->post($owner, $merchant->id, $id, $reference, 12500, 'TZS');

        return [$reference, $id];
    }

    private function denied(int $status, \Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected rejection');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    public function test_nonempty_reports_and_exports_work_with_verification_interface_without_signing_access(): void
    {
        [$owner, $merchant] = $this->ready();
        [$reference, $confirmation] = $this->confirm($owner, $merchant);
        $clock = $this->paymentAdmission->time;
        $evidence = new AnalyticsEvidence(str_repeat('A', 32));
        $body = json_encode(['event_id' => (string) Str::uuid(), 'merchant_id' => $merchant->id, 'payment_reference' => $reference, 'confirmation_id' => $confirmation, 'amount_tzs' => 12500, 'currency' => 'TZS', 'method' => 'synthetic_bank', 'occurred_at' => $clock], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        (new MerchantAnalytics($this->ledger, $evidence))->attest($owner, $merchant->id, $body, $evidence->signature($body), $clock);
        $verifier = new class implements MethodAttestationVerifier
        {
            public function verify(string $body, string $signature, int $now): array
            {
                return MethodAttestationProtocol::verify($body, $signature, $now, str_repeat('A', 32));
            }
        };
        $readOnly = new MerchantFinancialReports($this->ledger, $this->funds, new MerchantAnalytics($this->ledger, $verifier));
        $normal = $this->reports->report($owner, $merchant->id, [], $clock);
        $this->assertSame($normal, $readOnly->report($owner, $merchant->id, [], $clock));
        $this->assertSame(12500, $normal['confirmed_tzs']);
        $this->assertSame(12500, $normal['analytics']['methods']['synthetic_bank']['value_tzs']);
        foreach (['csv', 'pdf', 'xlsx'] as $format) {
            $export = $readOnly->export($owner, $merchant->id, [], $clock, $format);
            $this->assertNotEmpty($export);
        }
        $this->assertSame([], $this->transport->calls);
        $this->assertFalse(method_exists($verifier, 'signature'));
    }

    public function test_payment_outbox_email_only_idempotency_retry_and_real_routes(): void
    {
        [$owner,$merchant] = $this->ready();
        $this->assertSame([], $this->notifications->sweep($owner, $merchant->id)['events']);
        [$reference] = $this->confirm($owner, $merchant);
        $history = $this->notifications->sweep($owner, $merchant->id);
        $this->assertCount(1, $history['events']);
        $this->assertCount(1, $history['deliveries']);
        $delivery = $history['deliveries'][0];
        $this->assertSame('email', $delivery['channel']);
        $this->assertSame('pending', $delivery['status']);
        $this->assertCount(1, $this->notifications->sweep($owner, $merchant->id)['events']);
        $this->transport->status = 'queued';
        $this->assertSame('queued', $this->notifications->deliver($owner, $merchant->id, $delivery['id'])['deliveries'][0]['status']);
        $this->assertCount(1, $this->transport->calls);
        $this->notifications->deliver($owner, $merchant->id, $delivery['id']);
        $this->assertCount(1, $this->transport->calls);
        $this->paymentAdmission->time += 61000;
        $this->transport->status = 'failed';
        $this->assertSame('retry_scheduled', $this->notifications->deliver($owner, $merchant->id, $delivery['id'])['deliveries'][0]['status']);
        $this->paymentAdmission->time += 61000;
        $this->transport->status = 'delivered';
        $this->assertSame('delivered', $this->notifications->deliver($owner, $merchant->id, $delivery['id'])['deliveries'][0]['status']);
        $this->notifications->deliver($owner, $merchant->id, $delivery['id']);
        $this->assertCount(3, $this->transport->calls);
        $this->assertSame($owner->email, $this->transport->calls[0]['recipient']);
        $this->assertStringContainsString($reference, $this->transport->calls[0]['message']);
        $this->assertStringContainsString('TZS 12,500', $this->transport->calls[0]['message']);
        $this->assertStringContainsString('EAT', $this->transport->calls[0]['message']);
        $this->assertStringNotContainsString($owner->email, json_encode($history));
        $base = '/merchants/'.$merchant->id;
        $this->get($base.'/notifications')->assertOk()->assertSee('Merchant notification history')->assertDontSee($owner->email);
        $this->get($base.'/reports')->assertOk()->assertSee('12,500');
        $csv = $this->get($base.'/reports/export/csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString($reference, $csv);
        $this->get($base.'/reports/export/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get($base.'/reports/export/xlsx')->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $filtered = $this->reports->report($owner, $merchant->id, ['status' => 'failed'], $this->paymentAdmission->time);
        $this->assertCount(0, $filtered['transactions']);
        $this->assertSame(0, $filtered['confirmed_tzs']);
        $this->denied(422, fn () => $this->reports->report($owner, $merchant->id, ['source' => 'made_up'], $this->paymentAdmission->time));
        $this->get($base.'/reports?range=custom&from=2026-11-14&to=2026-11-14')->assertOk();
        $this->get($base.'/reports?range=custom&from=2026-02-30&to=2026-11-14')->assertUnprocessable();
        $this->get($base.'/notifications/'.$history['events'][0]['id'].'/document')->assertNotFound();
        $this->createPayment($merchant, ['idempotency_key' => 'p10-second-confirmation'])->assertOk();
        $second = $this->paymentPdo->query('SELECT reference FROM payment_intents WHERE reference<>'.$this->paymentPdo->quote($reference))->fetchColumn();
        $this->receiveEvent($this->event($second))->assertOk();
        $this->transport->status = 'failed';
        $next = array_values(array_filter($this->notifications->sweep($owner, $merchant->id)['deliveries'], fn (array $row): bool => $row['id'] !== $delivery['id']))[0];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->notifications->deliver($owner, $merchant->id, $next['id']);
            $this->paymentAdmission->time += 61000;
        }
        $this->notifications->deliver($owner, $merchant->id, $next['id']);
        $next = array_values(array_filter($this->notifications->history($owner, $merchant->id)['deliveries'], fn (array $row): bool => $row['id'] === $next['id']))[0];
        $this->assertSame('permanently_failed', $next['status']);
        $this->assertSame(3, $next['attempts']);
        $this->assertCount(6, $this->transport->calls);
        $this->assertSame(2, count(array_unique(array_column($this->transport->calls, 'deliveryId'))));
        $other = User::factory()->create();
        $this->signIn($other);
        $this->get($base.'/reports')->assertNotFound();
        $this->get($base.'/notifications')->assertNotFound();
        $this->get($base.'/reports/export/pdf')->assertNotFound();
        $this->get($base.'/reports/export/xlsx')->assertNotFound();
        $this->denied(503, fn () => $this->notifications->preferences($other, $merchant->id, 'off'));
    }

    public function test_withdrawal_advice_is_not_receipt_and_confirmation_requires_reconciliation(): void
    {
        [$owner,$merchant] = $this->ready();
        [$reference,$confirmation] = $this->confirm($owner, $merchant);
        $body = $this->evidence->body(['event_id' => (string) Str::uuid(), 'merchant_id' => $merchant->id, 'payment_reference' => $reference, 'confirmation_id' => $confirmation, 'amount_tzs' => 12500, 'currency' => 'TZS', 'provider_transaction' => 'fictional_p10_settlement', 'occurred_at' => $this->fundsAdmission->time]);
        $settlement = $this->funds->settle($owner, $merchant->id, $body, $this->evidence->signature('settlement', $body));
        $this->assertSame(0, (int) $this->paymentPdo->query('SELECT count(*) FROM p10_documents')->fetchColumn());
        $settlementDocument = $this->get('/merchants/'.$merchant->id.'/documents/settlement/'.$settlement['journal_id'])->assertOk()->getContent();
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-settlement.pdf', $settlementDocument);
        $provider = new FictionalPayoutProvider($this->evidence);
        $withdrawals = new MerchantWithdrawals($this->funds, $this->fundsAdmission, $this->evidence, $provider);
        $request = $withdrawals->request($owner, $merchant->id, 2500, 'fictional_destination_1', 'p10-withdrawal-key-001');
        $history = $this->notifications->sweep($owner, $merchant->id);
        $advice = array_values(array_filter($history['events'], fn ($event) => $event['kind'] === 'withdrawal.requested'))[0];
        $this->assertCount(3, $history['deliveries']);
        $document = $this->notifications->document($owner, $merchant->id, $advice['id']);
        $this->assertStringContainsString('payout NOT confirmed', $document['content']);
        $this->assertStringNotContainsString('fictional_destination_1', $document['content']);
        $this->assertStringContainsString('**** 0001', $document['content']);
        $this->assertSame($document['content'], $this->notifications->document($owner, $merchant->id, $advice['id'])['content']);
        $withdrawals->dispatch($owner, $merchant->id, $request['reference']);
        $body = $provider->eventBody($request['reference'], 'confirmed', $this->fundsAdmission->time);
        $withdrawals->receive($owner, $merchant->id, $body, $this->evidence->signature('payout', $body));
        $this->assertCount(2, $this->notifications->sweep($owner, $merchant->id)['events']);
        $withdrawals->reconcile($owner, $merchant->id, $request['reference']);
        $history = $this->notifications->sweep($owner, $merchant->id);
        $this->assertCount(3, $history['events']);
        $this->assertCount(5, $history['deliveries']);
        $this->assertSame(1, (int) $this->paymentPdo->query("SELECT count(*) FROM p10_documents WHERE kind='payout'")->fetchColumn());
        $this->assertSame(1, (int) $this->paymentPdo->query("SELECT count(*) FROM p10_documents WHERE kind='advice'")->fetchColumn());
        $receipt = array_values(array_filter($history['events'], fn ($event) => $event['kind'] === 'payout.confirmed'))[0];
        $pdf = $this->get('/merchants/'.$merchant->id.'/notifications/'.$receipt['id'].'/document')->assertOk()->getContent();
        $this->assertStringContainsString('Independently confirmed fictional payout', $pdf);
        $this->assertSame('%PDF-1.4', substr($pdf, 0, 8));
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-receipt.pdf', $pdf);
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-advice.pdf', $document['content']);
        $beforeDelivery = $this->funds->overview($owner, $merchant->id)['position'];
        $this->notifications->preferences($owner, $merchant->id, 'off');
        foreach ($history['deliveries'] as $delivery) {
            $this->notifications->deliver($owner, $merchant->id, $delivery['id']);
        }
        $this->assertSame(2, count(array_filter($this->transport->calls, fn ($call) => $call['channel'] === 'sms')));
        $this->assertCount(4, $this->transport->calls);
        $this->assertSame($beforeDelivery, $this->funds->overview($owner, $merchant->id)['position']);
        $this->assertCount(5, $this->notifications->sweep($owner, $merchant->id)['deliveries']);
        $this->assertSame(0, $this->funds->overview($owner, $merchant->id)['position']['operational_available_tzs']);
        $forged = (string) Str::uuid();
        $forgedPayload = json_encode(['reference' => $request['reference'], 'amount_tzs' => 2500, 'status' => 'Confirmed payout', 'occurred_at' => $this->fundsAdmission->time, 'destination_mask' => '**** 0001', 'evidence' => 'unproven_source'], JSON_THROW_ON_ERROR);
        $this->paymentPdo->prepare('INSERT INTO p10_events VALUES(?,?,?,?,?,?,?,?)')->execute([$forged, $merchant->id, 'payout.confirmed', 'unproven_source', $forgedPayload, hash('sha256', $forgedPayload), $this->fundsAdmission->time, $this->fundsAdmission->time]);
        $this->denied(409, fn () => $this->notifications->document($owner, $merchant->id, $forged));
        $export = $this->reports->export($owner, $merchant->id, [], $this->paymentAdmission->time, 'pdf');
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-report.pdf', $export['content']);
        $chief = $this->chief();
        $this->fundsAdmission->chief = $chief->id;
        app()->instance(LedgerLifecycle::class, $this->funds);
        app()->instance('p10.chief-context', ['merchant' => $merchant->id, 'store' => new PaymentStore($this->paymentPdo), 'admission' => $this->fundsAdmission]);
        $this->get('/admin/reports')->assertOk()->assertSee('Chief application reporting');
        $this->get('/admin/reports')->assertOk()->assertSee('Scoped notification delivery')->assertDontSee($owner->email);
        $this->get('/admin/reports?format=csv')->assertOk();
        $this->get('/admin/reports?format=pdf')->assertOk();
        $staff = User::factory()->create();
        PlatformRoleAssignment::factory()->create(['user_id' => $staff->id, 'role' => 'admin']);
        $this->signIn($staff);
        $this->get('/admin/reports')->assertForbidden();
        $this->get('/admin/reports?format=pdf')->assertForbidden();
    }

    public function test_migration_constraints_retention_pdf_and_csv_safety(): void
    {
        config(['database.connections.p10_schema' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        $migration = require database_path('migrations/2026_11_22_140749_create_p10_notification_outbox.php');
        config(['database.default' => 'p10_schema']);
        try {
            $migration->up();
            $completionMigration = require database_path('migrations/2026_11_26_200746_create_p10_policy_documents.php');
            $completionMigration->up();
        } finally {
            config(['database.default' => 'sqlite']);
        }
        $db = DB::connection('p10_schema');
        $this->assertSame(':memory:', $db->getDatabaseName());
        $db->insert('INSERT INTO p10_events VALUES(?,?,?,?,?,?,?,?)', ['e1', 'm1', 'payment.confirmed', 'source', '{}', hash('sha256', '{}'), 1, 2]);
        $db->insert("INSERT INTO p10_deliveries VALUES('d1','m1','e1','email','encrypted','hash','pending',0,2,NULL,NULL)");
        foreach (["INSERT INTO p10_deliveries VALUES('d2','m2','e1','email','encrypted','hash','pending',0,2,NULL,NULL)", "INSERT INTO p10_deliveries VALUES('d2','m1','e1','sms','encrypted','hash','pending',0,2,NULL,NULL)", "UPDATE p10_events SET payload='changed' WHERE id='e1'", 'DELETE FROM p10_deliveries', "INSERT OR REPLACE INTO p10_events VALUES('e1','m1','payment.confirmed','source','changed','hash',1,2)"] as $sql) {
            try {
                $db->statement($sql);
                $this->fail('Constraint must reject mutation');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $migration->down();
            $this->fail('History must be retained');
        } catch (\LogicException) {
            $this->assertSame(1, $db->table('p10_events')->count());
        }
        $csv = FinancialReportExport::csv([['=SUM(1,1)', " \t@cmd", '+123', '-5', 'normal,quoted', '"quoted"']]);
        $this->assertStringContainsString("'=SUM", $csv);
        $this->assertStringContainsString("' \t@cmd", $csv);
        $this->assertStringContainsString("'+123", $csv);
        $pdf = FinancialReportExport::pdf('Safety', ['Literal (text) \\ <script>', $csv, ...array_fill(0, 60, 'A bounded report line')]);
        $this->assertStringContainsString('/Count 2', $pdf);
        $this->assertStringNotContainsString('/JavaScript', $pdf);
        $this->assertStringNotContainsString('/URI', $pdf);
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-multipage.pdf', $pdf);
        $xlsx = FinancialReportExport::xlsx([['=SUM(1,1)', '@cmd', "\t+formula", '<xml>', 12500]]);
        $this->assertSame('PK', substr($xlsx, 0, 2));
        $this->assertStringNotContainsString('<f>', $xlsx);
        $this->assertStringContainsString('t="inlineStr"', $xlsx);
        $this->assertStringContainsString('&lt;xml&gt;', $xlsx);
        $this->assertStringNotContainsString('TargetMode="External"', $xlsx);
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-safety.xlsx', $xlsx);
    }

    public function test_preferences_digests_eat_cutoffs_and_no_retroactive_duplicates(): void
    {
        [$owner,$merchant] = $this->ready();
        $base = '/merchants/'.$merchant->id;
        $this->assertSame('individual', $this->notifications->preferences($owner, $merchant->id)['mode']);
        $this->denied(422, fn () => $this->notifications->preferences($owner, $merchant->id, 'sms'));
        $this->notifications->preferences($owner, $merchant->id, 'daily');
        [$reference,$confirmation] = $this->confirm($owner, $merchant);
        $this->postJson($base.'/notifications/preferences', ['_token' => session()->token(), 'mode' => 'daily'])->assertRedirect();
        $this->postJson($base.'/notifications/preferences', ['_token' => session()->token(), 'mode' => 'sms'])->assertUnprocessable();
        $additional = $this->createPayment($merchant, ['idempotency_key' => 'p10-daily-second-payment'])->assertOk()->json('reference');
        $this->receiveEvent($this->event($additional))->assertOk();
        $history = $this->notifications->sweep($owner, $merchant->id);
        $this->assertCount(2, $history['events']);
        $this->assertCount(0, $history['deliveries']);
        $due = (int) $this->paymentPdo->query('SELECT due_at FROM p10_payment_modes')->fetchColumn();
        $this->assertStringContainsString('00:00:00 EAT', MerchantNotificationService::eat($due));
        $this->paymentAdmission->time = $due - 1;
        $this->assertCount(0, $this->notifications->sweep($owner, $merchant->id)['deliveries']);
        $this->paymentAdmission->time = $due;
        $history = $this->notifications->sweep($owner, $merchant->id);
        $this->assertCount(1, $history['digests']);
        $this->assertCount(1, $history['deliveries']);
        $this->notifications->deliver($owner, $merchant->id, $history['deliveries'][0]['id']);
        $this->assertStringContainsString('Daily payment digest', $this->transport->calls[0]['subject']);
        $this->assertStringContainsString($reference, $this->transport->calls[0]['message']);
        $this->assertStringContainsString('Count: 2', $this->transport->calls[0]['message']);
        $this->assertStringContainsString('Confirmed gross TZS: 25000', $this->transport->calls[0]['message']);
        $this->assertCount(1, $this->notifications->sweep($owner, $merchant->id)['deliveries']);
        $this->notifications->preferences($owner, $merchant->id, 'weekly');
        $second = $this->createPayment($merchant, ['idempotency_key' => 'p10-weekly-payment'])->assertOk()->json('reference');
        $this->receiveEvent($this->event($second))->assertOk();
        $this->notifications->sweep($owner, $merchant->id);
        $weeklyDue = (int) $this->paymentPdo->query("SELECT due_at FROM p10_payment_modes WHERE mode='weekly'")->fetchColumn();
        $this->assertSame('1', (new \DateTimeImmutable('@'.intdiv($weeklyDue, 1000)))->setTimezone(new \DateTimeZone('Africa/Nairobi'))->format('N'));
        $this->paymentAdmission->time = $weeklyDue;
        $history = $this->notifications->sweep($owner, $merchant->id);
        $this->assertCount(2, $history['digests']);
        $weekly = array_values(array_filter($history['deliveries'], fn ($d) => $d['status'] === 'pending'))[0];
        $this->transport->status = 'accepted';
        $accepted = $this->notifications->deliver($owner, $merchant->id, $weekly['id']);
        $this->assertContains('provider_accepted', array_column($accepted['history'], 'status'));
        $this->assertSame('queued', array_values(array_filter($accepted['deliveries'], fn ($d) => $d['id'] === $weekly['id']))[0]['status']);
        $this->paymentAdmission->time += 61000;
        $this->transport->status = 'delivered';
        $this->notifications->deliver($owner, $merchant->id, $weekly['id']);
        $this->assertSame($this->transport->calls[1]['deliveryId'], $this->transport->calls[2]['deliveryId']);
        $this->assertStringContainsString('Weekly payment digest', $this->transport->calls[1]['subject']);
        $this->notifications->preferences($owner, $merchant->id, 'off');
        $third = $this->createPayment($merchant, ['idempotency_key' => 'p10-off-payment-001'])->assertOk()->json('reference');
        $this->receiveEvent($this->event($third))->assertOk();
        $this->assertCount(2, $this->notifications->sweep($owner, $merchant->id)['deliveries']);
        $this->notifications->preferences($owner, $merchant->id, 'individual');
        $this->assertCount(2, $this->notifications->sweep($owner, $merchant->id)['deliveries']);
        $this->get($base.'/notifications')->assertOk()->assertSee('Daily digest')->assertSee('TZS 0');
        $this->get($base.'/documents/payment/'.$confirmation)->assertOk()->assertHeader('cache-control', 'no-store, private');
        $this->get($base.'/documents/payment/'.Str::uuid())->assertNotFound();
        $paymentPdf = $this->reports->document($owner, $merchant->id, 'payment', $confirmation, $this->paymentAdmission->time);
        $this->assertSame($paymentPdf, $this->reports->document($owner, $merchant->id, 'payment', $confirmation, $this->paymentAdmission->time));
        file_put_contents(dirname(__DIR__, 3).'/.recovery/p10-payment.pdf', $paymentPdf['content']);
        foreach (["UPDATE p10_preferences SET mode='off'", 'DELETE FROM p10_documents', "UPDATE p10_batches SET payload='{}'"] as $sql) {
            try {
                $this->paymentPdo->exec($sql);
                $this->fail('Immutable history must reject edits');
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_ordinary_routes_fail_closed_without_explicit_services(): void
    {
        [$owner, $merchant] = $this->eligible();
        $this->assertFalse(app()->bound(MerchantFinancialReports::class));
        $this->assertFalse(app()->bound(MerchantNotificationService::class));
        $base = '/merchants/'.$merchant->id;
        foreach (['/reports', '/reports/export/csv', '/reports/export/pdf', '/reports/export/xlsx', '/notifications', '/documents/payment/'.Str::uuid(), '/documents/settlement/'.Str::uuid(), '/notifications/'.Str::uuid().'/document'] as $path) {
            $this->getJson($base.$path)->assertServiceUnavailable();
        }
        $this->postJson($base.'/notifications/preferences', ['_token' => session()->token(), 'mode' => 'off'])->assertServiceUnavailable();
        $this->assertSame(0, (int) $this->paymentPdo->query('SELECT count(*) FROM payment_intents')->fetchColumn());
    }

    public function test_report_only_analytics_never_attests_or_captures_without_evidence(): void
    {
        [$owner, $merchant] = $this->ready();
        $analytics = new MerchantAnalytics($this->ledger, null);
        $before = $this->paymentPdo->query('SELECT * FROM analytics_methods')->fetchAll();
        $this->denied(503, fn () => $analytics->attest($owner, $merchant->id, '{}', 'forged', $this->paymentAdmission->time));
        $this->denied(503, fn () => $analytics->capture($owner, $merchant->id, (string) Str::uuid(), [], $this->paymentAdmission->time));
        $this->assertSame($before, $this->paymentPdo->query('SELECT * FROM analytics_methods')->fetchAll());
        $this->assertSame(0, $analytics->report($owner, $merchant->id, [], $this->paymentAdmission->time)['count']);
        $this->assertSame([], $this->transport->calls);
        [$reference, $confirmation] = $this->confirm($owner, $merchant);
        $this->assertSame(1, $analytics->report($owner, $merchant->id, [], $this->paymentAdmission->time)['count']);
        $evidence = new AnalyticsEvidence(str_repeat('A', 32));
        $body = json_encode(['event_id' => (string) Str::uuid(), 'merchant_id' => $merchant->id, 'payment_reference' => $reference, 'confirmation_id' => $confirmation, 'amount_tzs' => 12500, 'currency' => 'TZS', 'method' => 'synthetic_mpesa', 'occurred_at' => $this->paymentAdmission->time], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $verifiedAnalytics = new MerchantAnalytics($this->ledger, $evidence);
        $verifiedAnalytics->attest($owner, $merchant->id, $body, $evidence->signature($body), $this->paymentAdmission->time);
        $this->denied(503, fn () => $analytics->report($owner, $merchant->id, [], $this->paymentAdmission->time));
        $this->assertSame(1, $verifiedAnalytics->report($owner, $merchant->id, [], $this->paymentAdmission->time)['count']);
    }

    public function test_every_document_and_preference_route_denies_another_tenant_without_durable_effects(): void
    {
        [$owner, $merchant] = $this->ready();
        [, $confirmation] = $this->confirm($owner, $merchant);
        $this->notifications->sweep($owner, $merchant->id);
        $before = [];
        foreach (['p10_preferences', 'p10_documents', 'p10_downloads', 'p10_events', 'p10_deliveries', 'ledger_postings'] as $table) {
            $before[$table] = $this->paymentPdo->query('SELECT * FROM '.$table)->fetchAll();
        }
        $this->signIn(User::factory()->create());
        $base = '/merchants/'.$merchant->id;
        foreach (['/reports', '/reports/export/csv', '/reports/export/pdf', '/reports/export/xlsx', '/notifications', '/documents/payment/'.$confirmation, '/documents/settlement/'.Str::uuid(), '/notifications/'.Str::uuid().'/document'] as $path) {
            $this->getJson($base.$path)->assertNotFound();
        }
        $this->postJson($base.'/notifications/preferences', ['_token' => session()->token(), 'mode' => 'off'])->assertNotFound();
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, $this->paymentPdo->query('SELECT * FROM '.$table)->fetchAll(), $table);
        }
        $this->assertSame([], $this->transport->calls);
    }

    public function test_preference_csrf_and_document_provenance_hold_on_ordinary_http_routes(): void
    {
        [$owner, $merchant] = $this->ready();
        $base = '/merchants/'.$merchant->id;
        $this->postJson($base.'/notifications/preferences', ['mode' => 'off'])->assertStatus(419);
        $this->assertSame('individual', $this->notifications->preferences($owner, $merchant->id)['mode']);
        $this->postJson($base.'/notifications/preferences', ['_token' => session()->token(), 'mode' => 'daily', 'merchant_id' => 'forged'])->assertUnprocessable();
        $pending = $this->createPayment($merchant)->assertOk()->json('reference');
        $this->getJson($base.'/documents/payment/'.$pending)->assertNotFound();
        $this->assertSame(0, (int) $this->paymentPdo->query('SELECT count(*) FROM p10_documents')->fetchColumn());
        $this->receiveEvent($this->event($pending))->assertOk();
        $confirmation = $this->paymentPdo->query('SELECT id FROM payment_confirmations')->fetchColumn();
        $first = $this->get($base.'/documents/payment/'.$confirmation)->assertOk()
            ->assertHeader('cache-control', 'no-store, private')->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('content-security-policy', "default-src 'none'; sandbox")->getContent();
        $this->assertSame($first, $this->get($base.'/documents/payment/'.$confirmation)->assertOk()->getContent());
        $this->getJson($base.'/documents/settlement/'.$confirmation)->assertNotFound();
        $this->assertSame(1, (int) $this->paymentPdo->query('SELECT count(*) FROM p10_documents')->fetchColumn());
        $this->assertSame(2, (int) $this->paymentPdo->query('SELECT count(*) FROM p10_downloads')->fetchColumn());
        $this->assertSame([], $this->transport->calls);
    }
}
