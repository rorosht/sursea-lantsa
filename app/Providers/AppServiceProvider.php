<?php

namespace App\Providers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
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

        $this->registerViewComposers();
    }

    private function registerViewComposers(): void
    {
        View::composer('layouts.panel', function ($view): void {
            $user = session('user');
            $isAdmin = ($user['role'] ?? '') === 'admin';
            $notifs = $isAdmin ? Controller::adminNotifications() : Controller::operatorNotifications();

            $view->with([
                'user' => $user,
                'isAdmin' => $isAdmin,
                'menu' => Controller::menu($user['role'] ?? 'operator'),
                'homeUrl' => url($isAdmin ? 'admin/dashboard' : 'operator/dashboard'),
                'notifs' => $notifs,
                'unreadCount' => collect($notifs)->where('status', 'Unread')->count(),
            ]);
        });

        View::composer('layouts.passenger', function ($view): void {
            $user = session('user');
            $isPassenger = $user && ($user['role'] ?? '') === 'passenger';
            $notifications = $isPassenger ? Controller::passengerNotifications() : [];

            $view->with([
                'user' => $user,
                'isPassenger' => $isPassenger,
                'notifications' => $notifications,
                'unreadCount' => collect($notifications)->where('status', 'Unread')->count(),
            ]);
        });

        View::composer('panel.notifications', function ($view): void {
            $user = session('user');
            $isAdmin = ($user['role'] ?? '') === 'admin';
            $notifications = $isAdmin ? Controller::adminNotifications() : Controller::operatorNotifications();
            $unreadCount = collect($notifications)->where('status', 'Unread')->count();

            $view->with([
                'user' => $user,
                'isAdmin' => $isAdmin,
                'notifications' => $notifications,
                'unreadCount' => $unreadCount,
                'readCount' => count($notifications) - $unreadCount,
                'markAllRoute' => $isAdmin ? route('admin.notifications.readAll') : route('operator.notifications.readAll'),
            ]);
        });

        View::composer('partials.qr-scanner-box', function ($view): void {
            $scannerUser = session('user', []);
            $isOperator = ($scannerUser['role'] ?? '') === 'operator';
            $vessel = $isOperator ? trim((string) ($scannerUser['lantsa'] ?? '')) : null;

            if ($isOperator && $vessel === '') {
                $manifests = $cargos = $trips = [];
                $defaultRoute = 'Surigao City → Dinagat';
                $defaultVessel = 'Assigned Vessel';
            } else {
                $manifests = Controller::manifestRecords($vessel);
                $cargos = Controller::cargoRecords($vessel);
                $trips = Controller::tripScheduleRecords($vessel);
                $defaultRoute = $trips[0]['route'] ?? (Controller::operatorRoutes()[0]['route'] ?? 'Surigao City → Dinagat');
                $defaultVessel = $vessel ?: ($trips[0]['lantsa'] ?? 'MV Isla Norte');
            }

            $firstPassenger = collect($manifests)->first(fn ($m) => ($m['status'] ?? '') !== 'Waiting');
            $firstCargo = $cargos[0] ?? null;

            $view->with([
                'firstPassenger' => $firstPassenger,
                'simPassengerRef' => $firstPassenger['ref'] ?? '0000-00003',
                'simPassengerName' => $firstPassenger['name'] ?? 'Juan Reyes',
                'simPassengerPax' => $firstPassenger['passengers'] ?? 3,
                'simPassengerCargo' => $firstPassenger['cargo_qty'] ?? 2,
                'simPassengerRoute' => $firstPassenger['route'] ?? $defaultRoute,
                'simPassengerVessel' => $firstPassenger['lantsa'] ?? $defaultVessel,
                'simCargoRef' => $firstCargo['ref'] ?? '0000-00111',
            ]);
        });
    }
}
