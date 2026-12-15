<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with default Administrator settings and demo operator/passenger data.
     */
    public function run(): void
    {
        User::updateOrCreate(
            ['username' => User::SPECIAL_ADMIN_USERNAME],
            [
                'name' => 'Administrator',
                'email' => User::SPECIAL_ADMIN_EMAIL,
                'password' => Hash::make('password'),
                'role' => User::ROLE_ADMIN,
                'contact' => '+639175550100',
                'title' => 'Port Operations & Maritime System Administrator',
                'department' => 'SURSEA Maritime Development Office',
                'office' => 'Surigao City Port Authority Terminal, Surigao del Norte',
                'approved' => true,
                'application_status' => 'Approved',
            ]
        );

        $defaultSettings = [
            'workspace_name' => 'SURSEA Administration',
            'service_area' => 'Surigao City',
            'timezone' => 'Philippine Standard Time (PHT)',
            'support_contact' => 'support@sursea.example',
            'require_operator_approval' => 'enabled',
            'require_route_approval' => 'enabled',
        ];

        foreach ($defaultSettings as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        if (! app()->runningUnitTests()) {
            $this->call([
                OperatorSeeder::class,
                PassengerSeeder::class,
                PassengerTransactionsSeeder::class,
            ]);
        }
    }
}
