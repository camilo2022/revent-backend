<?php

namespace App\Providers;

use App\Services\NotificationRecorder;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(NotificationRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

    }
}
