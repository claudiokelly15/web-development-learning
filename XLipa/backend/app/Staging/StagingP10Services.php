<?php

namespace App\Staging;

use App\Actions\Payments\FictionalFundsEvidence;
use App\Actions\Payments\LedgerLifecycle;
use App\Actions\Payments\MerchantAnalytics;
use App\Actions\Payments\MerchantFinancialReports;
use App\Actions\Payments\MerchantNotificationService;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\PaymentEngine;
use App\Actions\Payments\PaymentStore;
use App\Models\Merchant;
use App\Models\User;
use Closure;
use PDO;

/** Only this request's verified fictional store; no provider execution or global binding. */
final class StagingP10Services
{
    public readonly PaymentStore $store;

    public readonly LedgerLifecycle $funds;

    public readonly MerchantFinancialReports $reports;

    public readonly MerchantNotificationService $notifications;

    private readonly PaymentEngine $payments;

    public function __construct()
    {
        StagingP10Authority::current();
        $context = StagingP10Authority::runtime();
        $registry = StagingIdentity::read($context['root'].'/r27-recipients.json');
        $command = StagingP10Authority::current();
        $owner = User::query()->findOrFail(Merchant::query()->findOrFail($command['merchant'])->created_by_user_id);
        $fixture = $registry[$command['merchant']] ?? null;
        StagingIdentity::check(is_array($fixture) && $fixture['fictional'] === true && $fixture['owner'] === $owner->id && $fixture['email'] === $owner->email && str_ends_with($owner->email, '@example.test'));
        $pdo = new PDO('sqlite:'.StagingIdentity::path($context['root'].'/financial.sqlite'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON; PRAGMA busy_timeout=2000');
        FinancialSchema::assertReady($pdo, $context);
        $this->store = new PaymentStore($pdo);
        $this->payments = new PaymentEngine($this->store, new StagingFundsPaymentProvider, new StagingP10PaymentAdmission);
        $ledger = new MockPaymentLedger($this->payments, new StagingP10LedgerAdmission);
        $keys = StagingIdentity::read($context['root'].'/r25-keys.json');
        $evidence = new FictionalFundsEvidence(base64_decode($keys['settlement'], true), base64_decode($keys['payout'], true));
        $this->funds = new LedgerLifecycle($ledger, new StagingP10FundsAdmission, $evidence);
        $program = StagingIdentity::verified(StagingIdentity::read($context['root'].'/r27-program.json'), $context['public']);
        $methodVerifier = isset($program['method']) && in_array($command['action'], ['r27.reports.read', 'r27.reports.export'], true) ? new StagingP10MethodVerifier : null;
        $this->reports = new MerchantFinancialReports($ledger, $this->funds, new MerchantAnalytics($ledger, $methodVerifier));
        $custody = StagingIdentity::read($context['root'].'/r27-custody.json');
        $key = base64_decode($custody['key'], true);
        StagingIdentity::check(is_string($key) && strlen($key) === 32);
        $this->notifications = new MerchantNotificationService($ledger, $this->funds, fn (): int => (new StagingP10PaymentAdmission)->milliseconds(), $key, new StagingP10NotificationTransport,
            function (string $merchant, int $owner): ?string {
                $c = StagingP10Authority::current();
                StagingIdentity::check($c['merchant'] === $merchant && $c['actor'] === $owner && ! StagingP10Authority::chief($c['action']));

                return StagingP10NotificationTransport::recipient($merchant, 'sms');
            });
    }

    /** Restore both pre-existing instances and unresolved bindings, including exceptional exits. */
    public function run(Closure $work): mixed
    {
        $c = StagingP10Authority::current();
        $values = [MerchantFinancialReports::class => $this->reports, MerchantNotificationService::class => $this->notifications, LedgerLifecycle::class => $this->funds,
            'p10.clock' => fn (): int => (new StagingP10PaymentAdmission)->milliseconds(),
            'p10.chief-context' => ['merchant' => $c['merchant'], 'store' => $this->store, 'admission' => new StagingP10FundsAdmission]];

        return $this->payments->withCapabilityGuard(fn (): array => StagingP10Authority::current(), fn (): mixed => self::scoped($values, $work));
    }

    private static function scoped(array $values, Closure $work): mixed
    {
        $previous = [];
        try {
            foreach ($values as $abstract => $value) {
                $preserveInstance = app()->bound($abstract) && app()->isShared($abstract) && app()->resolved($abstract);
                $previous[$abstract] = ['binding' => app()->getBindings()[$abstract] ?? null, 'preserve_instance' => $preserveInstance, 'instance' => $preserveInstance ? app($abstract) : null];
                app()->instance($abstract, $value);
            }

            return $work();
        } finally {
            foreach ($previous as $abstract => $state) {
                app()->offsetUnset($abstract);
                if ($state['binding'] !== null) {
                    app()->bind($abstract, $state['binding']['concrete'], $state['binding']['shared']);
                }
                if ($state['preserve_instance']) {
                    app()->instance($abstract, $state['instance']);
                }
            }
        }
    }
}
