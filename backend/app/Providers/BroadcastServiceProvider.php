<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /** @return void */
    public function boot()
    {
        Broadcast::routes(['middleware' => [
            'web', 'auth:web', \App\Http\Middleware\VerifyDashboardSession::class, \App\Http\Middleware\RequireAdminMfa::class,
        ]]);

        require base_path('routes/channels.php');
    }
}
