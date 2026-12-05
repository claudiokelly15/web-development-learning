<?php

namespace App\Staging;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StagingDeveloperMiddleware
{
    public static function action(string $path, string $method): ?string
    {
        if (preg_match('~^fictional-api/v1/merchants/[A-Za-z0-9]{26}/(links|payments/[a-f0-9-]{36})$~D', $path, $m)) {
            return match (true) {
                $m[1] === 'links' && $method === 'GET' => 'r26.api.links.read',
                $m[1] === 'links' && $method === 'POST' => 'r26.api.links.create',
                str_starts_with($m[1], 'payments/') && $method === 'GET' => 'r26.api.payments.read',
                default => null,
            };
        }
        if ($method === 'GET' && preg_match('~^admin/developer-products/[A-Za-z0-9]{26}$~D', $path)) {
            return 'r26.chief.read';
        }
        if (! preg_match('~^merchants/[A-Za-z0-9]{26}/developer-products/(.*)$~D', $path, $m)) {
            return null;
        }

        return match (true) {
            $method === 'GET' && in_array($m[1], ['api', 'credentials', 'qr', 'buttons', 'webhooks', 'docs'], true) => 'r26.products.read',
            $method === 'POST' && $m[1] === 'credentials' => 'r26.credentials.issue',
            $method === 'POST' && preg_match('~^credentials/[a-f0-9-]{36}/revoke$~D', $m[1]) => 'r26.credentials.revoke',
            $method === 'POST' && $m[1] === 'webhooks' => 'r26.webhooks.register',
            $method === 'POST' && preg_match('~^webhooks/[a-f0-9-]{36}/disable$~D', $m[1]) => 'r26.webhooks.disable',
            default => null,
        };
    }

    public function handle(Request $request, Closure $next): Response
    {
        $action = self::action($request->path(), $request->method());
        abort_unless($action !== null, 403);
        $api = str_starts_with($action, 'r26.api.');
        $command = null;
        try {
            $context = StagingDeveloperAuthority::runtime();
            $merchant = $request->route('merchant');
            $merchant = is_string($merchant) ? $merchant : $merchant->id;
            if ($api) {
                abort_unless($request->header('Origin') === null && $request->query() === [], 422);
                $encoded = $request->header('X-XLipa-Staging', '');
                abort_unless(strlen($encoded) <= 8192, 403);
                $envelope = json_decode(base64_decode($encoded, true) ?: '', true, 32, JSON_THROW_ON_ERROR);
            } else {
                abort_unless($request->user(), 403);
                $grants = StagingIdentity::read($context['root'].'/capabilities.json');
                $envelope = $grants[StagingDeveloperAuthority::key($request->user()->id, $action, $merchant, $request->getPathInfo())] ?? null;
            }
            StagingIdentity::check(is_array($envelope));
            $c = StagingIdentity::verified($envelope, $context['public']);
            StagingIdentity::check($c['action'] === $action && $c['merchant'] === $merchant);
            $request->attributes->set('staging.developer.command', $envelope);
            (new StagingCapability($context))->authorize($envelope, $api ? $c['actor'] : $request->user()->id, $merchant, $action, $request->getPathInfo(), $c['version'], $c['command']);
            StagingDeveloperAuthority::current();
            if ($request->isMethod('POST')) {
                StagingIdentity::check(is_string($c['command']));
                StagingCommandState::begin($c);
                $command = $c;
            }
            $response = $next($request);
            if ($command !== null) {
                StagingCommandState::finish($command, $response->getStatusCode() < 400 ? 'completed' : ($response->getStatusCode() >= 500 ? 'unresolved' : 'rejected'));
            }
        } catch (HttpExceptionInterface $error) {
            if ($command !== null) {
                StagingCommandState::finish($command, $error->getStatusCode() >= 500 ? 'unresolved' : 'rejected');
            }
            $response = response()->json(['error' => 'request_denied'], $error->getStatusCode());
        } catch (\Throwable) {
            if ($command !== null) {
                StagingCommandState::finish($command, 'unresolved');
            }
            $response = response()->json(['error' => $command === null ? 'admission_denied' : 'unavailable_check_status_before_retry'], $command === null ? 403 : 503);
        }

        return $response->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'DENY')->header('Content-Security-Policy', "default-src 'self'; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
    }
}
