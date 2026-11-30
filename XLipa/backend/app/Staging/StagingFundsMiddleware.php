<?php

namespace App\Staging;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StagingFundsMiddleware
{
    public static function action(string $path, string $method): ?string
    {
        if ($method === 'GET' && preg_match('~^admin/finances/[A-Za-z0-9]{26}$~D', $path)) {
            return 'r25.chief.read';
        }
        if (! preg_match('~^merchants/[A-Za-z0-9]{26}/finances/(.*)$~D', $path, $match)) {
            return null;
        }

        return match (true) {
            $method === 'GET' && $match[1] === 'wallet' => 'r25.wallet.read',
            $method === 'GET' && $match[1] === 'transactions' => 'r25.transactions.read',
            $method === 'GET' && (bool) preg_match('~^transactions/(payment|checkout)_[a-f0-9-]{36}$~D', $match[1]) => 'r25.transaction.read',
            $method === 'POST' && $match[1] === 'settlements' => 'r25.settlement.apply',
            $method === 'POST' && $match[1] === 'withdrawals' => 'r25.withdrawal.request',
            $method === 'POST' && (bool) preg_match('~^withdrawals/[a-f0-9-]{36}/dispatch$~D', $match[1]) => 'r25.withdrawal.dispatch',
            $method === 'POST' && (bool) preg_match('~^withdrawals/[a-f0-9-]{36}/event$~D', $match[1]) => 'r25.payout.event',
            $method === 'POST' && (bool) preg_match('~^withdrawals/[a-f0-9-]{36}/reconcile$~D', $match[1]) => 'r25.withdrawal.reconcile',
            default => null,
        };
    }

    public function handle(Request $request, Closure $next): Response
    {
        $action = self::action($request->path(), $request->method());
        if ($action === null) {
            return $next($request);
        }
        try {
            $context = StagingFundsAuthority::runtime();
            StagingIdentity::check($request->user() !== null);
            $merchant = explode('/', $request->path())[1];
            if ($action === 'r25.chief.read') {
                $merchant = explode('/', $request->path())[2];
            }
            $grants = StagingIdentity::read($context['root'].'/capabilities.json');
            $envelope = $grants[$request->user()->id.'|'.$action.'|'.$merchant] ?? null;
            StagingIdentity::check(is_array($envelope));
            $c = StagingIdentity::verified($envelope, $context['public']);
            (new StagingCapability($context))->authorize($envelope, $request->user()->id, $merchant, $action, $request->getPathInfo(), $request->user()->auth_version, $c['command']);
            $request->attributes->set('staging.funds.command', $envelope);
            StagingFundsAuthority::current();
            if ($request->isMethod('POST')) {
                StagingCommandState::begin($c);
            }
        } catch (\Throwable) {
            abort(403, 'Independent fictional funds admission is unavailable, invalid or consumed.');
        }
        $response = $next($request);
        if ($request->isMethod('POST')) {
            StagingCommandState::finish($c, $response->getStatusCode() === 202 ? 'unresolved' : ($response->getStatusCode() < 400 ? 'completed' : 'rejected'));
        }
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
