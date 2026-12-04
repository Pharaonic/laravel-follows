<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Follows\Support\Transactions;

final class FollowsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/follows.php', 'pharaonic.follows');

        $this->app->singleton(Transactions::class);
    }

    public function boot(): void
    {
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            Transactions::instance()->began($event);
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            Transactions::instance()->committed($event);
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            Transactions::instance()->rolledBack($event);
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'follows');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/follows.php' => $this->app->configPath('pharaonic/follows.php'),
            ], ['pharaonic', 'laravel-follows', 'pharaonic-config', 'follows-config']);

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], ['pharaonic', 'laravel-follows', 'pharaonic-migrations', 'follows-migrations']);

            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->resourcePath('lang/vendor/follows'),
            ], ['pharaonic', 'laravel-follows', 'pharaonic-translations', 'follows-translations']);
        }
    }
}
