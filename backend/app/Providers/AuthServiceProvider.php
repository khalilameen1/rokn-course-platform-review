<?php

namespace App\Providers;

use App\Auth\ApiTokenPolicy;
use App\Auth\TwoFactorAuthenticationProvider;
use App\Models\ApiToken;
use Illuminate\Auth\RequestGuard;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\Sanctum;

class AuthServiceProvider extends ServiceProvider
{
    public function register()
    {
        parent::register();

        $this->app->bind(
            \Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider::class,
            TwoFactorAuthenticationProvider::class
        );
    }

    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        // 'App\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        Sanctum::usePersonalAccessTokenModel(ApiToken::class);
        Sanctum::authenticateAccessTokensUsing(new ApiTokenPolicy);

        Auth::extend('rokn-tokens', function ($app, $name, array $config) {
            $guard = new RequestGuard(
                new Guard($app['auth'], null, $config['provider'] ?? 'users', false),
                $app['request'],
                $app['auth']->createUserProvider($config['provider'] ?? 'users')
            );
            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }
}
