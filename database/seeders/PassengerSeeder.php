<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PassengerSeeder extends Seeder
{
    /**
     * Seed passenger user accounts idempotently.
     */
    public function run(): void
    {
        self::seedAccounts();
    }

    /**
     * Seed demo passenger accounts and return the named commuter list used by transaction seeders.
     *
     * @return array<int, User>
     */
    public static function seedAccounts(): array
    {
        $quickAccounts = [
            [
                'username' => 'passenger1',
                'name' => 'Passenger One',
                'email' => 'passenger1@sursea.example',
                'contact' => '09171000101',
                'address' => 'Brgy. Taft, Surigao City',
                'emergency_contact' => '09179000101',
            ],
            [
                'username' => 'passenger2',
                'name' => 'Passenger Two',
                'email' => 'passenger2@sursea.example',
                'contact' => '09171000102',
                'address' => 'Brgy. Washington, Surigao City',
                'emergency_contact' => '09179000102',
            ],
            [
                'username' => 'passenger3',
                'name' => 'Passenger Three',
                'email' => 'passenger3@sursea.example',
                'contact' => '09171000103',
                'address' => 'Brgy. Luna, Surigao City',
                'emergency_contact' => '09179000103',
            ],
        ];

        foreach ($quickAccounts as $data) {
            self::upsertPassenger($data);
        }

        $commuters = [
            ['username' => 'maria.santos', 'name' => 'Maria Santos', 'email' => 'maria.santos@example.com', 'contact' => '09171001001'],
            ['username' => 'juan.delacruz', 'name' => 'Juan Dela Cruz', 'email' => 'juan.delacruz@example.com', 'contact' => '09171001002'],
            ['username' => 'elena.reyes', 'name' => 'Elena Reyes', 'email' => 'elena.reyes@example.com', 'contact' => '09171001003'],
            ['username' => 'carlo.mendoza', 'name' => 'Carlo Mendoza', 'email' => 'carlo.mendoza@example.com', 'contact' => '09171001004'],
            ['username' => 'grace.villanueva', 'name' => 'Grace Villanueva', 'email' => 'grace.villanueva@example.com', 'contact' => '09171001005'],
            ['username' => 'mark.bautista', 'name' => 'Mark Bautista', 'email' => 'mark.bautista@example.com', 'contact' => '09171001006'],
            ['username' => 'angelica.ramos', 'name' => 'Angelica Ramos', 'email' => 'angelica.ramos@example.com', 'contact' => '09171001007'],
            ['username' => 'paolo.navarro', 'name' => 'Paolo Navarro', 'email' => 'paolo.navarro@example.com', 'contact' => '09171001008'],
            ['username' => 'sofia.garcia', 'name' => 'Sofia Garcia', 'email' => 'sofia.garcia@example.com', 'contact' => '09171001009'],
            ['username' => 'miguel.torres', 'name' => 'Miguel Torres', 'email' => 'miguel.torres@example.com', 'contact' => '09171001010'],
            ['username' => 'camille.flores', 'name' => 'Camille Flores', 'email' => 'camille.flores@example.com', 'contact' => '09171001011'],
            ['username' => 'daniel.aquino', 'name' => 'Daniel Aquino', 'email' => 'daniel.aquino@example.com', 'contact' => '09171001012'],
        ];

        $users = [];
        foreach ($commuters as $data) {
            $users[] = self::upsertPassenger($data);
        }

        return $users;
    }

    /**
     * @param  array<string, string>  $data
     */
    private static function upsertPassenger(array $data): User
    {
        $existing = User::whereRaw('LOWER(username) = ?', [strtolower($data['username'])])
            ->orWhereRaw('LOWER(email) = ?', [strtolower($data['email'])])
            ->first();

        if ($existing) {
            return $existing;
        }

        $canonical = User::canonicalizeContact($data['contact']);
        if ($canonical !== '') {
            foreach (User::whereNotNull('contact')->get(['id', 'contact']) as $candidate) {
                if (User::canonicalizeContact($candidate->contact) === $canonical) {
                    $matched = User::find($candidate->id);
                    if ($matched) {
                        return $matched;
                    }
                }
            }
        }

        return User::create([
            'username' => $data['username'],
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make('password'),
            'role' => User::ROLE_PASSENGER,
            'contact' => $data['contact'],
            'address' => $data['address'] ?? 'Surigao City, Surigao del Norte',
            'emergency_contact' => $data['emergency_contact'] ?? null,
            'approved' => true,
            'application_status' => 'Approved',
        ]);
    }
}
