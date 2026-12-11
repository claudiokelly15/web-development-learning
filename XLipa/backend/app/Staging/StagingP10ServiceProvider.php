<?php

namespace App\Staging;

use Illuminate\Support\ServiceProvider;

final class StagingP10ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        StagingP10Authority::runtime();
        $this->app->make('router')->pushMiddlewareToGroup('web', StagingP10Middleware::class);
    }
}
