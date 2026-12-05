<?php

namespace App\Staging;

use App\Actions\Payments\FictionalWebhookTransport;
use App\Actions\Payments\LedgerAdmission;
use App\Actions\Payments\MerchantDeveloperTools;
use App\Actions\Payments\MerchantWebhooks;
use App\Actions\Payments\MockPaymentLedger;
use App\Actions\Payments\PaymentEngine;
use App\Actions\Payments\PaymentLinkService;
use App\Actions\Payments\PaymentStore;
use Closure;
use Illuminate\Encryption\Encrypter;
use PDO;

/** One request's explicit store; no operational or global payment binding. */
final class StagingDeveloperServices
{
    public readonly PaymentStore $store;

    public readonly PaymentEngine $payments;

    public readonly MerchantDeveloperTools $tools;

    public readonly MerchantWebhooks $webhooks;

    public function __construct()
    {
        StagingDeveloperAuthority::current();
        $context = StagingDeveloperAuthority::runtime();
        $pdo = new PDO('sqlite:'.StagingIdentity::path($context['root'].'/financial.sqlite'));
        $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON; PRAGMA busy_timeout=2000');
        FinancialSchema::assertReady($pdo, $context);
        $this->store = new PaymentStore($pdo);
        $this->payments = new PaymentEngine($this->store, new StagingDeveloperPaymentProvider, new StagingDeveloperPaymentAdmission);
        $links = new PaymentLinkService($this->payments, $this->store, new MockPaymentLedger($this->payments, new LedgerAdmission), new StagingDeveloperLinkAdmission);
        $this->tools = new MerchantDeveloperTools($this->payments, $this->store, $links, fn (): int => (int) floor(microtime(true) * 1000));
        $program = StagingIdentity::verified(StagingIdentity::read($context['root'].'/developer-program.json'), $context['public']);
        StagingIdentity::check(hash_equals($program['files']['r26-custody.json'], hash_file('sha256', StagingIdentity::path($context['root'].'/r26-custody.json'))));
        $key = base64_decode(StagingIdentity::read($context['root'].'/r26-custody.json')['key'], true);
        StagingIdentity::check(is_string($key) && strlen($key) === 32);
        $transport = new FictionalWebhookTransport(function (string $url, string $address, string $body, array $headers) use ($context, $key): int {
            $c = StagingDeveloperAuthority::current();
            StagingIdentity::check($c['action'] === 'r26.webhooks.attempt');
            $delivery = $this->store->rows('SELECT d.id,d.claim,d.event_id,e.encrypted_secret,e.url,v.body FROM merchant_webhook_deliveries d JOIN merchant_webhook_endpoints e ON e.id=d.endpoint_id JOIN merchant_webhook_events v ON v.id=d.event_id WHERE d.id=? AND d.merchant_id=? AND e.enabled=1', [$headers['X-XLipa-Delivery'], $c['merchant']])[0] ?? null;
            StagingIdentity::check($delivery !== null && $delivery['url'] === $url && $delivery['body'] === $body && $delivery['event_id'] === $headers['X-XLipa-Event']);
            $secret = (new Encrypter($key, 'AES-256-CBC'))->decryptString($delivery['encrypted_secret']);
            StagingIdentity::check(hash_equals('v1='.hash_hmac('sha256', $headers['X-XLipa-Timestamp'].'.'.$body, $secret), $headers['X-XLipa-Signature']));
            $record = ['fictional_only' => true, 'command' => $c['command'], 'delivery' => $delivery['id'], 'claim' => $delivery['claim'], 'body_hash' => hash('sha256', $body), 'pinned_address' => $address, 'signature_verified' => true, 'simulated_status' => $c['response']];
            $path = $context['root'].'/webhook-record-'.$c['command'].'.json';
            $handle = fopen($path, 'x');
            StagingIdentity::check($handle !== false);
            try {
                $bytes = StagingIdentity::encode($record);
                StagingIdentity::check(fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle));
            } finally {
                fclose($handle);
            }
            if ($c['interrupt'] ?? false) {
                throw new \LogicException('Fictional acknowledgment interrupted. Inspect lease before retry.');
            }

            return $c['response'];
        });
        $this->webhooks = new MerchantWebhooks($this->tools, $this->store, function (string $host) use ($context): array {
            $c = StagingDeveloperAuthority::current();
            $map = StagingIdentity::read($context['root'].'/r26-dns.json');
            if (($c['dns_case'] ?? 'public') === 'private') {
                return ['127.0.0.1'];
            }

            return $map[$host] ?? [];
        }, $key, $transport);
    }

    public function run(Closure $work): mixed
    {
        $c = StagingDeveloperAuthority::current();
        $operation = fn (): mixed => $this->tools->developerCall(fn (): mixed => $work($this));
        if (str_starts_with($c['action'], 'r26.api.')) {
            return $operation();
        }

        return $this->payments->withCapabilityGuard(fn (): array => StagingDeveloperAuthority::current(), $operation);
    }
}
