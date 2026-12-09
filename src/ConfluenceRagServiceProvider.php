<?php

namespace Elsan\ConfluenceRag;

use Illuminate\Support\ServiceProvider;

class ConfluenceRagServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/confluencerag.php', 'confluencerag');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/confluencerag.php' => config_path('confluencerag.php'),
            ], 'confluencerag-config');

            $migrations = [
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ];

            // publishesMigrations() (Laravel 11+) re-dates the files on publish;
            // Laravel 10 falls back to a plain publish.
            if (method_exists($this, 'publishesMigrations')) {
                $this->publishesMigrations($migrations, 'confluencerag-migrations');
            } else {
                $this->publishes($migrations, 'confluencerag-migrations');
            }
        }
    }
}
