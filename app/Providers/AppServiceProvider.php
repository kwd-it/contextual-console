<?php

namespace App\Providers;

use App\Core\Services\WebsiteIntegrity\PageRenderer;
use App\Core\Services\WebsiteIntegrity\PlaywrightPageRenderer;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PageRenderer::class, PlaywrightPageRenderer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
