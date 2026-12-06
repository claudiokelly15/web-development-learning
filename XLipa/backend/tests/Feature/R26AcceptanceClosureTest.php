<?php

namespace Tests\Feature;

use App\Actions\Merchants\SubmissionTransaction;
use App\Actions\Payments\FictionalWebhookTransport;
use App\Actions\Payments\MerchantDeveloperTools;
use App\Actions\Payments\MerchantWebhooks;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\PaymentEngine;
use App\Actions\Payments\PaymentLinkService;
use App\Actions\Payments\PaymentStore;
use App\Models\Merchant;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\DeveloperStoreFixture;
use Tests\Support\FakeLedgerAdmission;
use Tests\Support\FakePaymentLinkAdmission;
use Tests\Support\LedgerStoreFixture;
use Tests\Support\MockPaymentJourney;
use Tests\Support\PaymentHttpHarness;
use Tests\Support\PaymentLinkStoreFixture;
use Tests\Support\PaymentStoreFixture;
use Tests\TestCase;

class R26AcceptanceClosureTest extends TestCase
{
    use MockPaymentJourney;

    private MerchantDeveloperTools $tools;

    private MerchantWebhooks $webhooks;

    private FictionalWebhookTransport $transport;

    private PaymentStore $store;

    private function toolsFor(PaymentStore $store): MerchantDeveloperTools
    {
        $engine = new PaymentEngine($store, $this->provider, $this->paymentAdmission);
        $ledger = new FakeLedgerAdmission;
        $ledger->actor = $this->paymentAdmission->actor;
        $ledger->merchant = $this->paymentAdmission->merchant;
        $ledger->allow = true;
        $links = new FakePaymentLinkAdmission;
        $links->actor = $this->paymentAdmission->actor;
        $links->merchant = $this->paymentAdmission->merchant;
        $links->allow = $links->customers = true;

        return new MerchantDeveloperTools($engine, $store, new PaymentLinkService($engine, $store, new MockPaymentLedger($engine, $ledger), $links), fn (): int => $this->paymentAdmission->time);
    }

    private function ready(bool $shared = false): array
    {
        [$owner, $merchant] = $this->eligible();
        $uri = null;
        if ($shared) {
            $uri = 'sqlite:file:r26-'.bin2hex(random_bytes(8)).'?mode=memory&cache=shared';
            $this->paymentPdo = new PDO($uri);
            PaymentStoreFixture::install($this->paymentPdo);
        }
        LedgerStoreFixture::install($this->paymentPdo);
        PaymentLinkStoreFixture::install($this->paymentPdo);
        DeveloperStoreFixture::install($this->paymentPdo);
        $this->paymentAdmission->allow = true;
        $this->store = new class($this->paymentPdo) extends PaymentStore
        {
            public ?Closure $afterTransaction = null;

            public function transaction(Closure $operation): mixed
            {
                $result = parent::transaction($operation);
                if ($this->afterTransaction !== null) {
                    ($this->afterTransaction)($result);
                }

                return $result;
            }
        };
        $this->payments = new PaymentHttpHarness(new PaymentStore($this->paymentPdo), $this->provider, $this->paymentAdmission);
        $this->payments->register();
        $this->tools = $this->toolsFor($this->store);
        $this->transport = new FictionalWebhookTransport;
        $this->webhooks = new MerchantWebhooks($this->tools, $this->store, fn (): array => ['93.184.216.34'], str_repeat('W', 32), $this->transport);

        return [$owner->fresh(), $merchant->fresh(), $uri];
    }

    private function denial(int $status, Closure $work): void
    {
        try {
            $work();
            $this->fail('Required security denial did not occur.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    private function link(User $owner, string $merchant): array
    {
        return $this->tools->createLink($owner, $merchant, ['amount_tzs' => 12500, 'currency' => 'TZS', 'description' => 'Acceptance closure'], 'r26-closure-fixed-order');
    }

    public function test_rotation_insert_fault_rolls_back_revocation_and_preserves_hash_only_predecessor(): void
    {
        [$owner, $merchant] = $this->ready();
        $credential = $this->tools->issue($owner, $merchant->id, ['links:read'], $this->tools->now() + 60000);
        $before = $this->store->rows('SELECT * FROM api_credentials');
        $this->paymentPdo->exec("CREATE TEMP TRIGGER r26_rotation_fault BEFORE INSERT ON api_credentials BEGIN SELECT RAISE(ABORT,'Synthetic rotation insert fault'); END");
        try {
            $this->tools->issue($owner, $merchant->id, ['links:read'], $this->tools->now() + 60000, $credential['id']);
            $this->fail('Injected insertion failure must propagate.');
        } catch (\PDOException $error) {
            $this->assertStringNotContainsString($credential['token'], $error->getMessage());
        }
        $this->assertSame($before, $this->store->rows('SELECT * FROM api_credentials'));
        $this->paymentPdo->exec('DROP TRIGGER r26_rotation_fault');
        $this->assertSame(['valid'], $this->tools->api($credential['token'], $merchant->id, 'links:read', fn (): array => ['valid']));
        $this->assertSame(hash('sha256', $credential['token']), $before[0]['token_hash']);
        $this->assertStringNotContainsString($credential['token'], json_encode($before, JSON_THROW_ON_ERROR));
    }

    public static function apiOutcomes(): array
    {
        return array_map(fn (string $name): array => [$name], ['success', 'scope', 'invalid-token', 'expired', 'quota', 'validation', 'missing-payment', 'callback-exception']);
    }

    #[DataProvider('apiOutcomes')]
    public function test_complete_prior_authentication_and_session_are_restored_on_each_outcome(string $outcome): void
    {
        [$owner, $merchant] = $this->ready();
        $credential = $this->tools->issue($owner, $merchant->id, ['links:read', 'links:write'], $this->tools->now() + 60000);
        $prior = User::factory()->create()->fresh();
        $this->signIn($prior);
        session(['r26.marker' => ['nested' => 'preserve'], 'unrelated' => 17]);
        $before = session()->all();
        $token = $outcome === 'invalid-token' ? 'invalid' : $credential['token'];
        if ($outcome === 'expired') {
            $this->paymentAdmission->time += 60000;
        }
        if ($outcome === 'quota') {
            $this->store->transaction(fn (): int => $this->store->write('INSERT INTO api_rate_windows VALUES(?,?,120)', [$credential['id'], intdiv($this->tools->now(), 60000)]));
        }
        $expected = ['scope' => 403, 'invalid-token' => 401, 'expired' => 401, 'quota' => 429, 'validation' => 422, 'missing-payment' => 404];
        try {
            $result = $this->tools->api($token, $merchant->id, $outcome === 'scope' ? 'payments:read' : 'links:read', function (User $actor) use ($outcome, $merchant): array {
                $this->assertSame($actor->id, auth()->id());

                return match ($outcome) {
                    'validation' => $this->tools->createLink($actor, $merchant->id, ['amount_tzs' => 1.5, 'currency' => 'TZS', 'description' => 'Fractional'], 'r26-invalid-fractional'),
                    'missing-payment' => $this->tools->payment($actor, $merchant->id, '00000000-0000-4000-8000-000000000000'),
                    'callback-exception' => throw new \RuntimeException('Synthetic callback fault'),
                    default => ['ok'],
                };
            });
            $this->assertSame('success', $outcome);
            $this->assertSame(['ok'], $result);
        } catch (HttpExceptionInterface $error) {
            $this->assertArrayHasKey($outcome, $expected);
            $this->assertSame($expected[$outcome], $error->getStatusCode());
        } catch (\RuntimeException $error) {
            $this->assertSame('callback-exception', $outcome);
            $this->assertSame('Synthetic callback fault', $error->getMessage());
        }
        $this->assertSame($prior->id, auth()->id());
        $this->assertSame($before, session()->all());
        $this->assertStringNotContainsString($credential['token'], json_encode(session()->all(), JSON_THROW_ON_ERROR));
        $this->assertSame(0, $this->provider->creates);
    }

    public static function invalidations(): array
    {
        return [['auth-version'], ['email-unverified'], ['membership'], ['merchant-suspended']];
    }

    #[DataProvider('invalidations')]
    public function test_current_authority_invalidation_denies_bearer_before_business_work(string $change): void
    {
        [$owner, $merchant] = $this->ready();
        $credential = $this->tools->issue($owner, $merchant->id, ['links:read'], $this->tools->now() + 60000);
        if ($change === 'auth-version') {
            // The accepted lifecycle hold forbids changing a user's auth version.
            // Represent a mismatched stored snapshot in the separate P9 fixture instead.
            $row = $this->store->rows('SELECT * FROM api_credentials')[0];
            $authority = json_decode($row['authority'], true, flags: JSON_THROW_ON_ERROR);
            $authority['auth_version']++;
            $id = (string) Str::uuid();
            $token = 'xl_test_'.$id.'.'.bin2hex(random_bytes(32));
            $this->store->transaction(fn (): int => $this->store->write('INSERT INTO api_credentials VALUES(?,?,?,?,?,?,?,?,?,NULL)', [$id, $merchant->id, json_encode($authority, JSON_THROW_ON_ERROR), hash('sha256', $token), $row['scopes'], $row['created_at'], $row['expires_at'], substr($token, -4), null]));
            $credential['token'] = $token;
        }
        match ($change) {
            'auth-version' => null,
            'email-unverified' => DB::table('users')->where('id', $owner->id)->update(['email_verified_at' => null, 'email_binding_version' => $owner->email_binding_version + 1]),
            'membership' => DB::table('merchant_memberships')->where('merchant_id', $merchant->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'authority_version' => 2]),
            'merchant-suspended' => DB::table('merchants')->where('id', $merchant->id)->update(['operational_status' => 'suspended']),
        };
        $before = session()->all();
        try {
            $this->tools->api($credential['token'], $merchant->id, 'links:read', fn (): array => $this->fail('Stale authority reached business work.'));
            $this->fail('Stale authority admitted.');
        } catch (HttpExceptionInterface $error) {
            $this->assertContains($error->getStatusCode(), [401, 403, 409]);
        }
        $this->assertSame($owner->id, auth()->id());
        $this->assertSame($before, session()->all());
        $this->assertSame([], $this->store->rows('SELECT * FROM api_rate_windows'));
    }

    public static function reservedChanges(): array
    {
        return [['expiry'], ['revocation']];
    }

    #[DataProvider('reservedChanges')]
    public function test_reserved_mutation_revalidates_expiry_or_revocation_and_posts_nothing(string $change): void
    {
        [$owner, $merchant] = $this->ready();
        $credential = $this->tools->issue($owner, $merchant->id, ['links:write'], $this->tools->now() + 1000);
        $before = session()->all();
        $this->denial(401, fn () => $this->tools->api($credential['token'], $merchant->id, 'links:write', function (User $actor) use ($merchant, $credential, $change): array {
            if ($change === 'expiry') {
                $this->paymentAdmission->time = $credential['expires_at'];
            } else {
                $statement = $this->paymentPdo->prepare('UPDATE api_credentials SET revoked_at=? WHERE id=?');
                $statement->execute([$this->tools->now(), $credential['id']]);
            }

            return $this->link($actor, $merchant->id);
        }));
        $this->assertSame([], $this->store->rows('SELECT * FROM payment_links'));
        $this->assertSame([], $this->store->rows('SELECT * FROM ledger_journals'));
        $this->assertSame($owner->id, auth()->id());
        $this->assertSame($before, session()->all());
    }

    private function delivery(User $owner, string $merchant): array
    {
        $endpoint = $this->webhooks->register($owner, $merchant, 'https://receiver.example.test/events');
        $reference = $this->createPayment(Merchant::findOrFail($merchant))->assertOk()->json('reference');
        $this->receiveEvent($this->event($reference))->assertOk();

        return [$endpoint, $this->webhooks->enqueue($owner, $merchant)[0]['id']];
    }

    public function test_independent_connections_cannot_duplicate_a_reserved_delivery_claim(): void
    {
        [$owner, $merchant, $uri] = $this->ready(true);
        [, $id] = $this->delivery($owner, $merchant->id);
        $secondPdo = new PDO($uri);
        $secondPdo->exec('PRAGMA busy_timeout=50');
        $secondStore = new PaymentStore($secondPdo);
        $secondTransport = new FictionalWebhookTransport;
        $secondWebhooks = new MerchantWebhooks($this->toolsFor($secondStore), $secondStore, fn (): array => ['93.184.216.34'], str_repeat('W', 32), $secondTransport);
        $this->paymentPdo->exec('BEGIN IMMEDIATE');
        try {
            $secondWebhooks->deliver($owner, $merchant->id, $id);
            $this->fail('Independent reservation ignored the existing writer.');
        } catch (\PDOException $error) {
            $this->assertStringContainsString('locked', $error->getMessage());
        } finally {
            $this->paymentPdo->exec('ROLLBACK');
        }
        $this->assertCount(0, $secondTransport->requests);
        $this->assertSame([], $this->store->rows('SELECT * FROM merchant_webhook_attempts'));
        $interleaved = false;
        $transaction = new class extends SubmissionTransaction
        {
            public ?Closure $afterCommit = null;

            public function run(Closure $operation): mixed
            {
                $result = parent::run($operation);
                if ($this->afterCommit !== null) {
                    ($this->afterCommit)($result);
                }

                return $result;
            }
        };
        app()->instance(SubmissionTransaction::class, $transaction);
        $transaction->afterCommit = function (mixed $result) use (&$interleaved, $secondWebhooks, $owner, $merchant, $id): void {
            if (! $interleaved && is_array($result) && isset($result['claim'], $result['address'])) {
                $interleaved = true;
                $competing = $secondWebhooks->deliver($owner, $merchant->id, $id);
                $this->assertSame('sending', $competing['status']);
                $this->assertSame(1, $competing['attempts']);
            }
        };
        $this->assertSame('delivered', $this->webhooks->deliver($owner, $merchant->id, $id)['status']);
        $this->assertTrue($interleaved);
        $this->assertCount(1, $this->transport->requests);
        $this->assertCount(0, $secondTransport->requests);
        $this->assertCount(1, $this->store->rows('SELECT * FROM merchant_webhook_attempts'));
        $this->assertSame('delivered', $secondWebhooks->deliver($owner, $merchant->id, $id)['status']);
        $this->assertCount(0, $secondTransport->requests);
    }

    public function test_interruption_before_recorder_preserves_unacknowledged_lease_and_recovers(): void
    {
        [$owner, $merchant] = $this->ready();
        [, $id] = $this->delivery($owner, $merchant->id);
        $this->store->afterTransaction = function (mixed $result): void {
            if (is_array($result) && isset($result['claim'], $result['address'])) {
                throw new \RuntimeException('Synthetic interruption before recorder');
            }
        };
        try {
            $this->webhooks->deliver($owner, $merchant->id, $id);
            $this->fail('Expected interrupted dispatch.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Synthetic interruption before recorder', $error->getMessage());
        }
        $this->store->afterTransaction = null;
        $this->assertCount(0, $this->transport->requests);
        $this->assertNull($this->store->rows('SELECT * FROM merchant_webhook_attempts')[0]['http_status']);
        $this->assertSame('sending', $this->webhooks->deliver($owner, $merchant->id, $id)['status']);
        $this->paymentAdmission->time += 60000;
        $this->assertSame('delivered', $this->webhooks->deliver($owner, $merchant->id, $id)['status']);
        $this->assertCount(1, $this->transport->requests);
        $this->assertCount(2, $this->store->rows('SELECT * FROM merchant_webhook_attempts'));
        $this->assertSame([], $this->store->rows('SELECT * FROM ledger_journals'));
    }

    public function test_signed_future_and_stale_timestamps_reject_and_receiver_work_rolls_back_with_receipt(): void
    {
        [$owner, $merchant] = $this->ready();
        [$endpoint, $id] = $this->delivery($owner, $merchant->id);
        $this->webhooks->deliver($owner, $merchant->id, $id);
        $request = $this->transport->requests[0];
        foreach ([-301, 301] as $offset) {
            $headers = $request['headers'];
            $headers['X-XLipa-Timestamp'] = (string) (intdiv($this->tools->now(), 1000) + $offset);
            $headers['X-XLipa-Signature'] = 'v1='.hash_hmac('sha256', $headers['X-XLipa-Timestamp'].'.'.$request['body'], $endpoint['secret']);
            $this->denial(401, fn () => $this->webhooks->accept($request['body'], $headers, $endpoint['secret'], fn () => $this->fail('Invalid timestamp reached receiver work.')));
        }
        $this->paymentPdo->exec('CREATE TABLE r26_receiver_effects(event_id TEXT PRIMARY KEY)');
        try {
            $this->webhooks->accept($request['body'], $request['headers'], $endpoint['secret'], function (PaymentStore $store, array $event): void {
                $store->write('INSERT INTO r26_receiver_effects VALUES(?)', [$event['id']]);
                throw new \RuntimeException('Synthetic receiver business fault');
            });
            $this->fail('Expected receiver business failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Synthetic receiver business fault', $error->getMessage());
        }
        $this->assertSame([], $this->store->rows('SELECT * FROM merchant_webhook_receipts'));
        $this->assertSame([], $this->store->rows('SELECT * FROM r26_receiver_effects'));
        $work = fn (PaymentStore $store, array $event): int => $store->write('INSERT INTO r26_receiver_effects VALUES(?)', [$event['id']]);
        $this->assertTrue($this->webhooks->accept($request['body'], $request['headers'], $endpoint['secret'], $work));
        $this->assertFalse($this->webhooks->accept($request['body'], $request['headers'], $endpoint['secret'], $work));
        $this->assertCount(1, $this->store->rows('SELECT * FROM r26_receiver_effects'));
    }
}
