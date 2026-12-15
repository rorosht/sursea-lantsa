<?php

namespace Database\Seeders;

use App\Models\Lantsa;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripLifecycleService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class OperatorSeeder extends Seeder
{
    /**
     * Seed demo operator accounts, active lantsa vessels/routes, pending route requests, and open trip schedules.
     */
    public function run(): void
    {
        $operatorsByVessel = $this->seedOperators();
        $this->seedLantsas();
        $this->seedRouteRequests($operatorsByVessel);
        $this->seedTrips();
    }

    /**
     * @return array<string, User>
     */
    private function seedOperators(): array
    {
        $definitions = [
            [
                'username' => 'islanorte',
                'name' => 'Isla Norte Operator',
                'email' => 'islanorte@sursea.example',
                'contact' => '09172000101',
                'business' => 'Isla Norte Maritime Transport',
                'lantsa' => 'MV Isla Norte',
                'service' => 'Passenger & Cargo',
                'seats' => 40,
                'route' => 'Surigao City → Dinagat',
                'app_id' => 'OP-2026-101',
                'approved' => true,
                'application_status' => 'Approved',
            ],
            [
                'username' => 'dinagat.express',
                'name' => 'Dinagat Express Operator',
                'email' => 'dinagat@sursea.example',
                'contact' => '09172000102',
                'business' => 'Dinagat Express Lines',
                'lantsa' => 'MV Dinagat Express',
                'service' => 'Passenger Only',
                'seats' => 50,
                'route' => 'Surigao City → San Jose',
                'app_id' => 'OP-2026-102',
                'approved' => true,
                'application_status' => 'Approved',
            ],
            [
                'username' => 'siargao.cargo',
                'name' => 'Siargao Freight Operator',
                'email' => 'siargao.cargo@sursea.example',
                'contact' => '09172000103',
                'business' => 'Siargao Island Freight',
                'lantsa' => 'MV Siargao Freight',
                'service' => 'Cargo Only',
                'seats' => 0,
                'route' => 'Surigao City → Del Carmen',
                'app_id' => 'OP-2026-103',
                'approved' => true,
                'application_status' => 'Approved',
            ],
            [
                'username' => 'nonoc.marine',
                'name' => 'Nonoc Marine Operator',
                'email' => 'nonoc@sursea.example',
                'contact' => '09172000104',
                'business' => 'Nonoc Island Marine Co.',
                'lantsa' => 'MV Nonoc Star',
                'service' => 'Passenger & Cargo',
                'seats' => 36,
                'route' => 'Pending route assignment',
                'app_id' => 'OP-2026-104',
                'approved' => false,
                'application_status' => 'Pending',
            ],
        ];

        $operatorsByVessel = [];

        foreach ($definitions as $data) {
            $existing = $this->findExistingUser($data['username'], $data['email'], $data['contact']);
            if ($existing) {
                $operatorsByVessel[$data['lantsa']] = $existing;
                continue;
            }

            $user = User::create([
                'username' => $data['username'],
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make('password'),
                'role' => User::ROLE_OPERATOR,
                'contact' => $data['contact'],
                'address' => 'Surigao City, Surigao del Norte',
                'business' => $data['business'],
                'lantsa' => $data['lantsa'],
                'service' => $data['service'],
                'seats' => $data['seats'],
                'route' => $data['route'],
                'app_id' => $data['app_id'],
                'approved' => $data['approved'],
                'application_status' => $data['application_status'],
            ]);

            $operatorsByVessel[$data['lantsa']] = $user;
        }

        return $operatorsByVessel;
    }

    private function seedLantsas(): void
    {
        $definitions = [
            [
                'code' => 'LR-101',
                'lantsa' => 'MV Isla Norte',
                'operator' => 'Isla Norte Maritime Transport',
                'type' => 'Passenger & Cargo',
                'route' => 'Surigao City → Dinagat',
                'port' => 'Dinagat Port',
                'seats' => 40,
                'cargo_limit' => '60 items',
                'fare' => 150,
                'cargo_fee' => 25,
                'status' => 'Active',
            ],
            [
                'code' => 'LR-102',
                'lantsa' => 'MV Isla Norte',
                'operator' => 'Isla Norte Maritime Transport',
                'type' => 'Passenger & Cargo',
                'route' => 'Surigao City → Basilisa',
                'port' => 'Basilisa Port',
                'seats' => 40,
                'cargo_limit' => '50 items',
                'fare' => 180,
                'cargo_fee' => 30,
                'status' => 'Active',
            ],
            [
                'code' => 'LR-103',
                'lantsa' => 'MV Dinagat Express',
                'operator' => 'Dinagat Express Lines',
                'type' => 'Passenger Only',
                'route' => 'Surigao City → San Jose',
                'port' => 'San Jose Port',
                'seats' => 50,
                'cargo_limit' => '0 items',
                'fare' => 160,
                'cargo_fee' => 0,
                'status' => 'Active',
            ],
            [
                'code' => 'LR-104',
                'lantsa' => 'MV Siargao Freight',
                'operator' => 'Siargao Island Freight',
                'type' => 'Cargo Only',
                'route' => 'Surigao City → Del Carmen',
                'port' => 'Del Carmen Port',
                'seats' => 0,
                'cargo_limit' => '120 items',
                'fare' => 0,
                'cargo_fee' => 35,
                'status' => 'Active',
            ],
        ];

        foreach ($definitions as $data) {
            Lantsa::firstOrCreate(
                ['code' => $data['code']],
                $data
            );
        }
    }

    /**
     * @param  array<string, User>  $operatorsByVessel
     */
    private function seedRouteRequests(array $operatorsByVessel): void
    {
        $definitions = [
            [
                'code' => 'RR-2026-101',
                'user_id' => $operatorsByVessel['MV Isla Norte']->id ?? null,
                'business' => 'Isla Norte Maritime Transport',
                'operator' => 'Isla Norte Operator',
                'lantsa' => 'MV Isla Norte',
                'route' => 'Surigao City → Libjo',
                'port' => 'Libjo Port',
                'fare' => '₱200',
                'cargo_fee' => '₱30 / item',
                'type' => 'Passenger & Cargo',
                'seats' => 40,
                'cargo_capacity' => 50,
                'notes' => 'Morning and afternoon island crossing expansion.',
                'status' => 'Pending',
                'operator_status' => 'Active',
            ],
            [
                'code' => 'RR-2026-102',
                'user_id' => $operatorsByVessel['MV Dinagat Express']->id ?? null,
                'business' => 'Dinagat Express Lines',
                'operator' => 'Dinagat Express Operator',
                'lantsa' => 'MV Dinagat Express',
                'route' => 'Surigao City → Cagdianao',
                'port' => 'Cagdianao Port',
                'fare' => '₱190',
                'cargo_fee' => 'N/A',
                'type' => 'Passenger Only',
                'seats' => 50,
                'cargo_capacity' => 0,
                'notes' => 'Express passenger commuter service.',
                'status' => 'Pending',
                'operator_status' => 'Active',
            ],
        ];

        foreach ($definitions as $data) {
            RouteRequest::firstOrCreate(
                ['code' => $data['code']],
                $data
            );
        }
    }

    private function seedTrips(): void
    {
        $today = date('M d, Y');
        $tomorrow = date('M d, Y', strtotime('+1 day'));

        $definitions = [
            [
                'code' => 'TS-101',
                'departure' => '08:00 AM',
                'arrival' => '09:30 AM',
                'date' => $today,
                'route' => 'Surigao City → Dinagat',
                'port' => 'Dinagat Port',
                'lantsa' => 'MV Isla Norte',
                'operator' => 'Isla Norte Maritime Transport',
                'capacity' => 40,
                'cargo_capacity' => 60,
                'status' => 'Available',
                'op_status' => 'Available',
            ],
            [
                'code' => 'TS-102',
                'departure' => '01:30 PM',
                'arrival' => '03:00 PM',
                'date' => $today,
                'route' => 'Surigao City → Basilisa',
                'port' => 'Basilisa Port',
                'lantsa' => 'MV Isla Norte',
                'operator' => 'Isla Norte Maritime Transport',
                'capacity' => 40,
                'cargo_capacity' => 50,
                'status' => 'Available',
                'op_status' => 'Available',
            ],
            [
                'code' => 'TS-103',
                'departure' => '09:00 AM',
                'arrival' => '10:30 AM',
                'date' => $today,
                'route' => 'Surigao City → San Jose',
                'port' => 'San Jose Port',
                'lantsa' => 'MV Dinagat Express',
                'operator' => 'Dinagat Express Lines',
                'capacity' => 50,
                'cargo_capacity' => 0,
                'status' => 'Available',
                'op_status' => 'Available',
            ],
            [
                'code' => 'TS-104',
                'departure' => '02:30 PM',
                'arrival' => '04:00 PM',
                'date' => $tomorrow,
                'route' => 'Surigao City → San Jose',
                'port' => 'San Jose Port',
                'lantsa' => 'MV Dinagat Express',
                'operator' => 'Dinagat Express Lines',
                'capacity' => 50,
                'cargo_capacity' => 0,
                'status' => 'Available',
                'op_status' => 'Available',
            ],
            [
                'code' => 'TS-105',
                'departure' => '07:30 AM',
                'arrival' => '09:30 AM',
                'date' => $today,
                'route' => 'Surigao City → Del Carmen',
                'port' => 'Del Carmen Port',
                'lantsa' => 'MV Siargao Freight',
                'operator' => 'Siargao Island Freight',
                'capacity' => 0,
                'cargo_capacity' => 120,
                'status' => 'Cargo Only',
                'op_status' => 'Cargo Only',
            ],
            [
                'code' => 'TS-106',
                'departure' => '03:00 PM',
                'arrival' => '05:00 PM',
                'date' => $tomorrow,
                'route' => 'Surigao City → Del Carmen',
                'port' => 'Del Carmen Port',
                'lantsa' => 'MV Siargao Freight',
                'operator' => 'Siargao Island Freight',
                'capacity' => 0,
                'cargo_capacity' => 120,
                'status' => 'Cargo Only',
                'op_status' => 'Cargo Only',
            ],
        ];

        foreach ($definitions as $data) {
            if (Trip::where('code', $data['code'])->exists()) {
                continue;
            }

            $dims = Trip::dimensionsForCapacity($data['capacity']);

            Trip::create(array_merge($data, [
                'left_rows' => $dims['left_rows'],
                'left_cols' => $dims['left_cols'],
                'right_rows' => $dims['right_rows'],
                'right_cols' => $dims['right_cols'],
                'reserved' => 0,
                'seats_left' => TripLifecycleService::resolveSeatsLeftLabel($data['capacity'], 0, $data['status']),
                'cargo_count' => 0,
            ]));
        }
    }

    private function findExistingUser(string $username, string $email, string $contact): ?User
    {
        $byUsernameOrEmail = User::whereRaw('LOWER(username) = ?', [strtolower($username)])
            ->orWhereRaw('LOWER(email) = ?', [strtolower($email)])
            ->first();

        if ($byUsernameOrEmail) {
            return $byUsernameOrEmail;
        }

        $canonical = User::canonicalizeContact($contact);
        if ($canonical === '') {
            return null;
        }

        foreach (User::whereNotNull('contact')->get(['id', 'contact']) as $candidate) {
            if (User::canonicalizeContact($candidate->contact) === $canonical) {
                return User::find($candidate->id);
            }
        }

        return null;
    }
}
