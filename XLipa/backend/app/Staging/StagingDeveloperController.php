<?php

namespace App\Staging;

use App\Actions\Payments\MerchantDeveloperTools;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StagingDeveloperController
{
    public function show(Request $request): Response
    {
        $c = StagingDeveloperAuthority::current();
        $service = new StagingDeveloperServices;

        return $service->run(function (StagingDeveloperServices $s) use ($request, $c): Response {
            $chief = $c['action'] === 'r26.chief.read';
            $data = $chief ? $s->tools->redacted($s->store, $c['merchant']) : $s->tools->overview($request->user(), $c['merchant']);

            return response()->view('merchants.staging-developers', [...$data, 'merchantId' => $c['merchant'], 'fundsOversightMerchant' => $c['merchant'], 'tab' => $chief ? 'governance' : $request->route('tab'), 'chiefView' => $chief, 'oneTime' => null]);
        });
    }

    public function mutate(Request $request): Response
    {
        $c = StagingDeveloperAuthority::current();
        abort_unless(strlen($request->getContent()) <= 4096, 422);
        $service = new StagingDeveloperServices;

        return $service->run(function (StagingDeveloperServices $s) use ($request, $c): Response {
            $actor = $request->user();
            $merchant = $c['merchant'];
            switch ($c['action']) {
                case 'r26.credentials.issue':
                    $this->claims($request, ['scopes', 'expires_at', 'rotate']);
                    $scopes = $request->input('scopes');
                    abort_unless(is_array($scopes) && array_is_list($scopes) && count($scopes) <= count(MerchantDeveloperTools::SCOPES) && count(array_filter($scopes, 'is_string')) === count($scopes), 422);
                    $expires = $request->input('expires_at');
                    abort_unless(is_int($expires) || (is_string($expires) && preg_match('/^[1-9][0-9]{0,14}$/D', $expires)), 422);
                    $rotate = $request->input('rotate');
                    abort_unless($rotate === null || (is_string($rotate) && preg_match('/^[a-f0-9-]{36}$/D', $rotate)), 422);
                    $result = $s->tools->issue($actor, $merchant, $scopes, (int) $expires, $rotate);
                    break;
                case 'r26.credentials.revoke':
                    $this->claims($request, []);
                    $s->tools->revoke($actor, $merchant, $request->route('id'));
                    $result = ['status' => 'revoked'];
                    break;
                case 'r26.webhooks.register':
                    $this->claims($request, ['url']);
                    abort_unless(is_string($request->input('url')), 422);
                    $result = $s->webhooks->register($actor, $merchant, $request->input('url'));
                    break;
                case 'r26.webhooks.disable':
                    $this->claims($request, []);
                    $s->webhooks->disable($actor, $merchant, $request->route('id'));
                    $result = ['status' => 'disabled'];
                    break;
                default:
                    abort(403);
            }
            if ($request->expectsJson()) {
                return response()->json($result);
            }

            return response()->view('merchants.staging-developers', ['credentials' => [], 'widgets' => [], 'endpoints' => [], 'deliveries' => [], 'merchantId' => $merchant, 'tab' => 'result', 'chiefView' => false, 'oneTime' => $result]);
        });
    }

    public function api(Request $request): Response
    {
        $c = StagingDeveloperAuthority::current();
        $previousDriver = config('session.driver');
        $previousUser = auth()->user();
        config(['session.driver' => 'array']);
        app('session')->forgetDrivers();
        $temporary = app('session')->driver();
        $temporary->start();
        $request->setLaravelSession($temporary);
        auth()->forgetUser();
        try {
            $service = new StagingDeveloperServices;

            return $service->run(function (StagingDeveloperServices $s) use ($request, $c): Response {
                $scope = match ($c['action']) {
                    'r26.api.links.read' => 'links:read',
                    'r26.api.links.create' => 'links:write',
                    'r26.api.payments.read' => 'payments:read',
                    default => abort(403),
                };
                $authorization = $request->header('Authorization', '');
                abort_unless(str_starts_with($authorization, 'Bearer '), 401);
                $data = $s->tools->api(substr($authorization, 7), $c['merchant'], $scope, function ($actor) use ($s, $c, $request): array {
                    return match ($c['action']) {
                        'r26.api.links.read' => $s->tools->history($actor, $c['merchant']),
                        'r26.api.payments.read' => $s->tools->payment($actor, $c['merchant'], $request->route('reference')),
                        'r26.api.links.create' => $this->createLink($request, $s, $actor, $c['merchant']),
                        default => abort(403),
                    };
                });

                return response()->json(['api_version' => 'v1', 'data' => $data]);
            });
        } finally {
            $temporary->flush();
            $previousUser === null ? auth()->forgetUser() : auth()->setUser($previousUser);
            app('session')->forgetDrivers();
            config(['session.driver' => $previousDriver]);
        }
    }

    private function createLink(Request $request, StagingDeveloperServices $service, User $actor, string $merchant): array
    {
        abort_unless($request->isJson() && strlen($request->getContent()) <= 4096, 415);
        try {
            $input = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(422);
        }
        abort_unless(is_array($input) && ! array_is_list($input), 422);

        return $service->tools->createLink($actor, $merchant, $input, $request->header('Idempotency-Key', ''));
    }

    private function claims(Request $request, array $allowed): void
    {
        abort_unless($request->query() === [] && array_diff(array_keys($request->except('_token')), $allowed) === [], 422);
    }
}
