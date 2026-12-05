<?php

namespace App\Staging;

use App\Http\Middleware\EnsureActiveAuthentication;
use App\Http\Middleware\EnsureAuthenticationReady;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class StagingDeveloperServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        StagingIdentity::check(StagingDeveloperAuthority::enabled(app('staging.context')));
        RateLimiter::for('r26-management', function (Request $request): Limit {
            $merchant = $request->route('merchant');

            return Limit::perMinute(10)->by($request->user()->id.'|'.(is_string($merchant) ? $merchant : $merchant->id));
        });
        $this->app->booted(function (): void {
            Route::middleware([StagingDeveloperMiddleware::class])->prefix('/fictional-api/v1/merchants/{merchant}')->whereUlid('merchant')->group(function (): void {
                Route::get('/links', [StagingDeveloperController::class, 'api'])->name('r26.api.links');
                Route::post('/links', [StagingDeveloperController::class, 'api']);
                Route::get('/payments/{reference}', [StagingDeveloperController::class, 'api'])->whereUuid('reference');
            });
            Route::middleware(['web', 'auth', EnsureAuthenticationReady::class, EnsureActiveAuthentication::class, 'verified', ResolveMerchantContext::class, StagingDeveloperMiddleware::class])
                ->prefix('/merchants/{merchant}/developer-products')->whereUlid('merchant')->group(function (): void {
                    foreach (['api', 'credentials', 'qr', 'buttons', 'webhooks', 'docs'] as $tab) {
                        Route::get('/'.$tab, [StagingDeveloperController::class, 'show'])->defaults('tab', $tab)->name('isolated.developers.'.$tab);
                    }
                    Route::get('/{tab}', [StagingDeveloperController::class, 'show'])->whereIn('tab', ['api', 'credentials', 'qr', 'buttons', 'webhooks', 'docs'])->name('r26.products');
                    Route::post('/credentials', [StagingDeveloperController::class, 'mutate'])->middleware('throttle:r26-management')->name('r26.credentials.issue');
                    Route::post('/credentials/{id}/revoke', [StagingDeveloperController::class, 'mutate'])->whereUuid('id')->middleware('throttle:r26-management')->name('r26.credentials.revoke');
                    Route::post('/webhooks', [StagingDeveloperController::class, 'mutate'])->middleware('throttle:r26-management')->name('r26.webhooks.register');
                    Route::post('/webhooks/{id}/disable', [StagingDeveloperController::class, 'mutate'])->whereUuid('id')->middleware('throttle:r26-management')->name('r26.webhooks.disable');
                });
            Route::middleware(['web', 'auth', EnsureAuthenticationReady::class, EnsureActiveAuthentication::class, 'verified', StagingDeveloperMiddleware::class])
                ->get('/admin/developer-products/{merchant}', [StagingDeveloperController::class, 'show'])->whereUlid('merchant')->name('isolated.admin.api-governance');
            app('router')->getRoutes()->refreshNameLookups();
        });
    }
}
