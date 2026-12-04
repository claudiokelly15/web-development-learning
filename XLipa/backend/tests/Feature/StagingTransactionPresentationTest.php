<?php

namespace Tests\Feature;

use App\Actions\Payments\FictionalFundsEvidence;
use App\Actions\Payments\LedgerLifecycle;
use App\Actions\Payments\MerchantWallet;
use App\Actions\Payments\MockPaymentLedger;
use App\Models\User;
use App\Staging\StagingTransactionPresentation;
use App\ViewModels\MerchantFinancialPresentation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\FakeFundsAdmission;
use Tests\Support\FakeLedgerAdmission;
use Tests\Support\LedgerStoreFixture;
use Tests\Support\LifecycleStoreFixture;
use Tests\Support\MockPaymentJourney;
use Tests\Support\PaymentLinkStoreFixture;
use Tests\TestCase;

class StagingTransactionPresentationTest extends TestCase
{
    use MockPaymentJourney;

    private MerchantWallet $wallet;

    private LedgerLifecycle $funds;

    private MockPaymentLedger $ledger;

    private FakeFundsAdmission $fundsAdmission;

    private FictionalFundsEvidence $evidence;

    private function ready(): array
    {
        [$owner, $merchant] = $this->eligible();
        $this->paymentAdmission->allow = true;
        LedgerStoreFixture::install($this->paymentPdo);
        PaymentLinkStoreFixture::install($this->paymentPdo);
        LifecycleStoreFixture::install($this->paymentPdo);
        $grant = new FakeLedgerAdmission;
        $grant->actor = $owner->id;
        $grant->merchant = $merchant->id;
        $grant->allow = true;
        $this->ledger = new MockPaymentLedger($this->payments->engine, $grant);
        $this->wallet = new MerchantWallet($this->ledger);
        $this->fundsAdmission = new FakeFundsAdmission;
        $this->fundsAdmission->actor = $owner->id;
        $this->fundsAdmission->merchant = $merchant->id;
        $this->fundsAdmission->allow = true;
        $this->evidence = new FictionalFundsEvidence(str_repeat('S', 32), str_repeat('P', 32));
        $this->funds = new LedgerLifecycle($this->ledger, $this->fundsAdmission, $this->evidence);

        return [$owner->fresh(), $merchant->fresh()];
    }

    private function confirm(User $owner, string $merchant, string $reference, bool $post = true): void
    {
        $this->receiveEvent($this->event($reference))->assertOk();
        if ($post) {
            $query = $this->paymentPdo->prepare('SELECT id FROM payment_confirmations WHERE payment_reference=?');
            $query->execute([$reference]);
            $this->ledger->post($owner, $merchant, $query->fetchColumn(), $reference, 12500, 'TZS');
        }
    }

    private function settle(User $owner, string $merchant, string $reference): array
    {
        $query = $this->paymentPdo->prepare('SELECT confirmation_id FROM ledger_journals WHERE payment_reference=?');
        $query->execute([$reference]);
        $body = $this->evidence->body(['event_id' => (string) Str::uuid(), 'merchant_id' => $merchant, 'payment_reference' => $reference, 'confirmation_id' => $query->fetchColumn(), 'amount_tzs' => 12500, 'currency' => 'TZS', 'provider_transaction' => 'fictional_settlement_presentation', 'occurred_at' => $this->fundsAdmission->time]);

        return $this->funds->settle($owner, $merchant, $body, $this->evidence->signature('settlement', $body));
    }

    public function test_settlement_is_matched_to_its_source_not_another_payment_or_wallet_balance(): void
    {
        [$owner, $merchant] = $this->ready();
        $first = $this->createPayment($merchant)->assertOk()->json('reference');
        $this->confirm($owner, $merchant->id, $first);
        $second = $this->createPayment($merchant, ['idempotency_key' => 'fictional-order-0002', 'order_reference' => 'ORDER_002'])->assertOk()->json('reference');
        $this->confirm($owner, $merchant->id, $second);
        $settled = $this->settle($owner, $merchant->id, $first);
        $position = $this->funds->overview($owner, $merchant->id)['position'];
        $before = $this->paymentPdo->query('SELECT * FROM ledger_lifecycle_journals')->fetchAll();
        $adapter = new StagingTransactionPresentation($this->funds);
        $one = $adapter->present($owner, $merchant->id, $this->wallet->detail($owner, $merchant->id, 'payment_'.$first))['transaction'];
        $two = $adapter->present($owner, $merchant->id, $this->wallet->detail($owner, $merchant->id, 'payment_'.$second))['transaction'];
        $this->assertSame('settled_simulated', $one['settlement_status']);
        $this->assertSame($settled['journal_id'], $one['settlement_journal_id']);
        $this->assertSame(12500, $one['settled_tzs']);
        $this->assertSame($this->fundsAdmission->time, $one['settled_at']);
        $this->assertSame('unsettled', $two['settlement_status']);
        $this->assertNull($two['settled_tzs']);
        $this->assertNull($two['settled_at']);
        $this->assertNull($one['withdrawable_tzs']);
        $this->assertNull($two['withdrawable_tzs']);
        $this->assertSame(12500, $position['simulated_available_tzs']);
        $this->assertSame($before, $this->paymentPdo->query('SELECT * FROM ledger_lifecycle_journals')->fetchAll());
        $history = $adapter->present($owner, $merchant->id, $this->wallet->history($owner, $merchant->id, []));
        $rows = array_column($history['transactions'], null, 'payment_reference');
        $this->assertSame($one, $rows[$first]);
        $this->assertSame($two, $rows[$second]);
        $this->assertSame('unproven', $this->wallet->detail($owner, $merchant->id, 'payment_'.$first)['transaction']['settlement_status'], 'Original domain presentation contract is unchanged');
    }

    public static function paymentStates(): array
    {
        return [['pending', 'pending'], ['confirmed', 'awaiting_accounting'], ['posted', 'unsettled'], ['failed', 'not_applicable'], ['unknown', 'unresolved']];
    }

    #[DataProvider('paymentStates')]
    public function test_unsettled_states_do_not_invent_settlement_or_transaction_availability(string $state, string $expected): void
    {
        [$owner, $merchant] = $this->ready();
        $reference = $this->createPayment($merchant)->assertOk()->json('reference');
        if (in_array($state, ['confirmed', 'posted'], true)) {
            $this->confirm($owner, $merchant->id, $reference, $state === 'posted');
        } elseif ($state !== 'pending') {
            $this->receiveEvent($this->event($reference, $state === 'failed' ? 'declined' : 'uncertain'))->assertOk();
        }
        $row = (new StagingTransactionPresentation($this->funds))->present($owner, $merchant->id, $this->wallet->detail($owner, $merchant->id, 'payment_'.$reference))['transaction'];
        $this->assertSame($expected, $row['settlement_status']);
        $this->assertNull($row['settled_at']);
        $this->assertNull($row['settlement_journal_id']);
        $this->assertNull($row['withdrawable_tzs']);
    }

    public function test_read_admission_remains_required_for_the_adapter(): void
    {
        [$owner, $merchant] = $this->ready();
        $reference = $this->createPayment($merchant)->assertOk()->json('reference');
        $data = $this->wallet->detail($owner, $merchant->id, 'payment_'.$reference);
        $this->fundsAdmission->allow = false;
        try {
            (new StagingTransactionPresentation($this->funds))->present($owner, $merchant->id, $data);
            $this->fail('Revoked read admission accepted');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(503, $error->getStatusCode());
        }
    }

    public function test_detail_and_history_render_business_labels_eat_times_exact_audit_values_and_accessible_tables(): void
    {
        [$owner, $merchant] = $this->ready();
        $reference = $this->createPayment($merchant)->assertOk()->json('reference');
        $this->confirm($owner, $merchant->id, $reference);
        $this->settle($owner, $merchant->id, $reference);
        $adapter = new StagingTransactionPresentation($this->funds);
        $data = $adapter->present($owner, $merchant->id, $this->wallet->detail($owner, $merchant->id, 'payment_'.$reference));
        foreach (['wallet', 'transactions', 'transaction', 'withdrawals'] as $name) {
            Route::get('/__r25/'.$name.'/{merchant}/{record?}', fn () => '')->name('r25.'.$name);
        }
        Route::get('/__r25/detail', fn () => view('merchants.staging-funds', ['data' => $data, 'merchantId' => $merchant->id, 'chief' => false]));
        Route::getRoutes()->refreshNameLookups();
        $this->get('/__r25/detail')->assertOk()->assertSee('Settled — fictional funds')->assertSee('Transaction-specific availability')->assertSee('Unavailable — reservations')->assertSee('TZS 12,500')->assertSee(MerchantFinancialPresentation::time($data['transaction']['settled_at']))->assertSee((string) $data['transaction']['settled_at'])->assertDontSee('unproven');
        $history = $adapter->present($owner, $merchant->id, $this->wallet->history($owner, $merchant->id, []));
        Route::get('/__r25/history', fn () => view('merchants.staging-funds', ['data' => $history, 'merchantId' => $merchant->id, 'chief' => false]));
        $this->get('/__r25/history')->assertOk()->assertSee('Amount (TZS)')->assertSee('Settlement')->assertSee('scope="col"', false)->assertSee('tabindex="0"', false)->assertSee('Settled — fictional funds');
    }
}
