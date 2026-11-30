<?php

namespace App\Staging;

use App\Actions\Payments\FictionalFundsEvidence;
use App\Actions\Payments\LedgerLifecycle;
use App\Actions\Payments\MerchantWallet;
use App\Actions\Payments\MerchantWithdrawals;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\PaymentEngine;
use App\Actions\Payments\PaymentStore;
use PDO;

final class StagingFundsServices
{
    public readonly PaymentStore $store;

    public readonly LedgerLifecycle $funds;

    public readonly MerchantWallet $wallet;

    public readonly MerchantWithdrawals $withdrawals;

    public function __construct()
    {
        StagingFundsAuthority::current();
        $context = StagingFundsAuthority::runtime();
        $pdo = new PDO('sqlite:'.StagingIdentity::path($context['root'].'/financial.sqlite'));
        $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON; PRAGMA busy_timeout=2000');
        FinancialSchema::assertReady($pdo, $context);
        $this->store = new PaymentStore($pdo);
        $payments = new PaymentEngine($this->store, new StagingFundsPaymentProvider, new StagingFundsPaymentAdmission);
        $ledger = new MockPaymentLedger($payments, new StagingFundsLedgerAdmission);
        $admission = new StagingFundsAdmission;
        $evidence = self::evidence();
        $this->funds = new LedgerLifecycle($ledger, $admission, $evidence);
        $this->wallet = new MerchantWallet($ledger);
        $this->withdrawals = new MerchantWithdrawals($this->funds, $admission, $evidence, new StagingFundsProviderRegistry($context));
    }

    public static function evidence(): FictionalFundsEvidence
    {
        StagingIdentity::check(StagingFundsAuthority::evidenceAllowed());
        $keys = StagingIdentity::read(StagingFundsAuthority::runtime()['root'].'/r25-keys.json');

        return new FictionalFundsEvidence(base64_decode($keys['settlement'], true), base64_decode($keys['payout'], true));
    }
}
