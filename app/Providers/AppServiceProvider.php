<?php

namespace App\Providers;

use App\Auth\BearerTokenGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Auth::extend('api_token', function (Application $app, string $name, array $config): BearerTokenGuard {
            $guard = new BearerTokenGuard(
                Auth::createUserProvider($config['provider'] ?? 'users'),
                $app->make('request'),
            );

            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }
}
