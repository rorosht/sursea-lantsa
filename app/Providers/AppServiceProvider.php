<?php

namespace App\Providers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use PDO;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('database.default') === 'mysql') {
            try {
                $host = config('database.connections.mysql.host', '127.0.0.1');
                $port = config('database.connections.mysql.port', '3306');
                $database = config('database.connections.mysql.database', 'sursea');
                $username = config('database.connections.mysql.username', 'root');
                $password = config('database.connections.mysql.password', '');

                $pdoConnection = new PDO("mysql:host={$host};port={$port}", $username, $password);
                $pdoConnection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $safeDatabaseName = str_replace('`', '``', $database);
                $pdoConnection->exec("CREATE DATABASE IF NOT EXISTS `{$safeDatabaseName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

                if (! $this->app->runningInConsole() && ! Schema::hasTable('users')) {
                    Artisan::call('migrate', ['--seed' => true, '--force' => true]);
                }
            } catch (\Throwable $exception) {
                // Ignore connection errors during bootstrap so normal error reporting can handle them.
            }
        }
    }
}
