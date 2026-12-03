<?php

namespace App\Staging;

use App\Http\Middleware\EnsureActiveAuthentication;
use App\Http\Middleware\EnsureAuthenticationReady;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class StagingFundsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        StagingIdentity::check((app('staging.context')['funds_program'] ?? null) === StagingFundsAuthority::VERSION);
        $this->app->make('router')->pushMiddlewareToGroup('web', StagingFundsMiddleware::class);
        $this->app->booted(function (): void {
            $middleware = ['web', 'auth', EnsureAuthenticationReady::class, EnsureActiveAuthentication::class, 'verified', 'throttle:60,1'];
            Route::middleware([...$middleware, ResolveMerchantContext::class])->prefix('/merchants/{merchant}/finances')->whereUlid('merchant')->group(function (): void {
                Route::get('/wallet', [StagingFundsController::class, 'handle'])->name('r25.wallet');
                Route::get('/transactions', [StagingFundsController::class, 'handle'])->name('r25.transactions');
                Route::get('/transactions/{record}', [StagingFundsController::class, 'handle'])->name('r25.transaction');
                Route::post('/settlements', [StagingFundsController::class, 'handle']);
                Route::post('/withdrawals', [StagingFundsController::class, 'handle'])->name('r25.withdrawals');
                foreach (['dispatch', 'event', 'reconcile'] as $operation) {
                    Route::post('/withdrawals/{withdrawal}/'.$operation, [StagingFundsController::class, 'handle'])->whereUuid('withdrawal');
                }
            });
            Route::middleware($middleware)->get('/admin/finances/{merchant}', [StagingFundsController::class, 'handle'])->whereUlid('merchant')->name('r25.chief');
            $routes = $this->app->make('router')->getRoutes();
            $routes->refreshNameLookups();
            $routes->refreshActionLookups();
        });
    }
}
