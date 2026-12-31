<?php

namespace App\Providers;

use App\Support\PgConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Connection::resolverFor('pgsql', fn (...$a) => new PgConnection(...$a));
    }

    public function boot(): void
    {
        if ($u = config('auxoraship.public_url')) {
            URL::forceRootUrl($u);
            URL::forceScheme(parse_url($u, PHP_URL_SCHEME) ?: 'https');
        }
        Gate::define('viewHorizon', fn ($user = null) => (bool) $user?->is_platform_admin);
    }
}
