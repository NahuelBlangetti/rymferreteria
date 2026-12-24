<?php

namespace App\Providers;

use App\Http\Middleware\LogSlowRequests;
use App\Models\Product;
use App\Observers\ProductObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Misma instancia en handle() y terminate(): ahí guarda lo que midió.
        $this->app->singleton(LogSlowRequests::class);
    }

    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // La app es 100% en español: forzamos locale aunque el .env
        // o un config:cache viejo traigan "en" (evita notificaciones
        // de Filament como "Deleted" en lugar de "Borrado").
        app()->setLocale('es');
        \Carbon\Carbon::setLocale('es');

        Product::observe(ProductObserver::class);
    }
}
