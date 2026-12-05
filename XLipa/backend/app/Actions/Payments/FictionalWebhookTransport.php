<?php

namespace App\Actions\Payments;

use App\Staging\StagingDeveloperAuthority;

/** Records fictional deliveries only. No sockets, HTTP client, redirects or provider calls. */
final class FictionalWebhookTransport
{
    public function __construct(private readonly ?\Closure $recorder = null) {}

    public array $requests = [];

    public int $status = 204;

    public function send(string $url, string $address, string $body, array $headers): int
    {
        $isolated = PHP_SAPI === 'cli' && getenv('XLIPA_SYNTHETIC_ONLY') === '1' && app()->environment('testing');
        abort_unless($isolated || StagingDeveloperAuthority::allows(['r26.webhooks.attempt']), 503);
        if (! $isolated) {
            abort_unless($this->recorder !== null, 503);

            return ($this->recorder)($url, $address, $body, $headers);
        }
        $this->requests[] = compact('url', 'address', 'body', 'headers');

        return $this->status;
    }
}
