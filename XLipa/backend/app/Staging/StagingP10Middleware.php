<?php

namespace App\Staging;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StagingP10Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! StagingP10Authority::covers($request->getPathInfo())) {
            return $next($request);
        }
        try {
            $context = StagingP10Authority::runtime();
            StagingIdentity::check($request->user() !== null);
            $input = StagingP10Authority::requestInput($request);
            if ($request->isMethod('GET')) {
                $request->query->replace($input);
            }
            $action = StagingP10Authority::action($request->getPathInfo(), $request->method(), $input);
            StagingIdentity::check($action !== null);
            if ($request->isMethod('POST')) {
                StagingIdentity::check($request->header('Origin') === StagingIdentity::ORIGIN && is_string($request->input('_token')) && hash_equals($request->session()->token(), $request->input('_token')));
            }
            $grants = StagingIdentity::read($context['root'].'/r27-capabilities.json');
            $actor = $request->user()->fresh();
            $merchant = StagingP10Authority::chief($action) ? ($grants['chief-scopes'][(string) $actor->id] ?? '') : explode('/', $request->path())[1];
            $key = StagingP10Authority::key($actor->id, $merchant, $action, $request->getPathInfo());
            $envelope = $grants['grants'][$key] ?? null;
            StagingIdentity::check(is_array($envelope));
            $c = StagingP10Authority::binding($envelope, $context, $actor->id, $merchant, $action, $request->getPathInfo(), $request->method(), $input, $request->session()->get('auth_version', 0));
            StagingIngressAuthority::checkpoint($context, $c, false);
            (new StagingCapability($context))->authorize($envelope, $actor->id, $merchant, $action, $c['resource'], $c['version'], $c['command']);
            $request->attributes->set('staging.p10.command', $envelope);
            StagingP10Authority::current();
        } catch (\Throwable) {
            $request->attributes->remove('staging.p10.command');
            abort(403, 'Independent fictional P10 admission is unavailable, invalid or consumed.');
        }
        $begun = false;
        try {
            if (StagingP10Authority::mutating($action)) {
                StagingCommandState::begin($c);
                $begun = true;
                StagingIngressAuthority::checkpoint($context, $c);
            }
            $services = new StagingP10Services;
            $response = $services->run(fn (): Response => $next($request));
            if ($begun) {
                StagingCommandState::finish($c, $response->getStatusCode() < 400 ? 'completed' : ($response->getStatusCode() < 500 ? 'rejected' : 'unresolved'));
                $begun = false;
            }
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            return $response;
        } finally {
            $request->attributes->remove('staging.p10.command');
            if ($begun) {
                StagingCommandState::finish($c, 'unresolved');
            }
        }
    }
}
